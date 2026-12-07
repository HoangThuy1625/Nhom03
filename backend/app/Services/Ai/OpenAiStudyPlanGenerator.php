<?php

namespace App\Services\Ai;

use App\Enums\StudyPlanTaskType;
use App\Exceptions\StudyPlanException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;

/**
 * Gọi endpoint tương thích OpenAI Chat Completions (Structured Outputs – json_schema strict) để AI đề xuất lộ trình học
 * (ROADMAP-B). Cấu hình lấy từ config/services.php (OPENAI_*), không hardcode.
 *
 * - Gọi đúng MỘT lần, KHÔNG thử lại (tránh tăng chi phí); timeout hữu hạn.
 * - Không ghi log header Authorization, prompt hay nội dung trả về.
 * - Chỉ trả dữ liệu thô đã decode – KHÔNG tin tưởng: StudyPlanValidator kiểm tra độc lập trước khi lưu.
 */
class OpenAiStudyPlanGenerator
{
    public const MAX_TIMEOUT_SECONDS = 90;

    /**
     * @return array{model: string, payload: mixed}
     */
    public function generate(string $systemPrompt, string $userPrompt): array
    {
        $apiKey = (string) config('services.openai.api_key');
        $model = (string) config('services.openai.model');
        $baseUrl = trim((string) config('services.openai.base_url'));
        if (trim($apiKey) === '' || trim($model) === '' || $baseUrl === '') {
            throw StudyPlanException::notConfigured();
        }

        $timeout = min(self::MAX_TIMEOUT_SECONDS, max(10, (int) config('services.openai.timeout', 90)));
        $currentLimit = (int) ini_get('max_execution_time');
        if ($currentLimit > 0 && $currentLimit < $timeout + 30 && function_exists('set_time_limit')) {
            @set_time_limit($timeout + 30);
        }

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout($timeout)
                ->connectTimeout(10)
                ->post(rtrim($baseUrl, '/').'/chat/completions', [
                    'model' => $model,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userPrompt],
                    ],
                    'temperature' => 0.4,
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => ['name' => 'study_plan', 'strict' => true, 'schema' => self::schema()],
                    ],
                ]);
        } catch (ConnectionException) {
            throw StudyPlanException::timeout();
        }

        // 429 = hết hạn mức, 503 = model tạm thời quá tải: đều là lỗi nhất thời, sinh viên nên thử lại sau.
        if (in_array($response->status(), [429, 503], true)) {
            throw StudyPlanException::providerBusy($response->status());
        }
        if (! $response->successful()) {
            throw StudyPlanException::providerError($response->status());
        }

        $message = $response->json('choices.0.message');
        if (! is_array($message) || ! empty($message['refusal'])) {
            throw StudyPlanException::invalidOutput(['missing_or_refused_message']);
        }
        if ($response->json('choices.0.finish_reason') === 'length') {
            throw StudyPlanException::invalidOutput(['truncated_output']);
        }
        if (! is_string($message['content'] ?? null)) {
            throw StudyPlanException::invalidOutput(['missing_content']);
        }

        try {
            $payload = json_decode(self::stripCodeFence($message['content']), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw StudyPlanException::invalidOutput(['invalid_json']);
        }

        return ['model' => (string) ($response->json('model') ?: $model), 'payload' => $payload];
    }

    /**
     * Một số provider tương thích bọc JSON trong ```json … ``` dù đã yêu cầu json_schema – bỏ lớp bọc nếu có.
     */
    private static function stripCodeFence(string $content): string
    {
        $content = trim($content);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $content, $matches) === 1) {
            return $matches[1];
        }

        return $content;
    }

    /**
     * JSON Schema cho Structured Outputs (strict: mọi trường bắt buộc, không thuộc tính lạ).
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $task = [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'type' => ['type' => 'string', 'enum' => StudyPlanTaskType::values()],
                'minutes' => ['type' => 'integer'],
                'ref' => ['type' => 'string'],
            ],
            'required' => ['title', 'description', 'type', 'minutes', 'ref'],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'properties' => [
                'overview' => ['type' => 'string'],
                'stages' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'week_start' => ['type' => 'integer'],
                            'week_end' => ['type' => 'integer'],
                            'objective' => ['type' => 'string'],
                            'tasks' => ['type' => 'array', 'items' => $task],
                        ],
                        'required' => ['title', 'week_start', 'week_end', 'objective', 'tasks'],
                        'additionalProperties' => false,
                    ],
                ],
                'tips' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['overview', 'stages', 'tips'],
            'additionalProperties' => false,
        ];
    }
}
