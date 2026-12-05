<?php

namespace App\Services\Ai;

use App\Exceptions\AiChatException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Gọi endpoint tương thích OpenAI Chat Completions (đã kiểm chứng: Google Gemini qua OPENAI_BASE_URL) cho trợ lý hỏi
 * đáp (CHATBOT-MVP). Tách riêng khỏi OpenAiQuizGenerator – không ảnh hưởng luồng tạo quiz.
 *
 * - Cấu hình lấy từ config/services.php (OPENAI_API_KEY, OPENAI_MODEL, OPENAI_BASE_URL, OPENAI_TIMEOUT); không hardcode.
 * - Gọi đúng MỘT lần, KHÔNG thử lại (tránh tăng chi phí); timeout hữu hạn (tối đa MAX_TIMEOUT_SECONDS).
 * - Không ghi log header Authorization, prompt hay nội dung trả về; lỗi chỉ mang mã HTTP của provider.
 */
class OpenAiChatClient
{
    /** Trần timeout của một câu hỏi (giây) – frontend chờ lâu hơn một chút */
    public const MAX_TIMEOUT_SECONDS = 60;

    /** Giới hạn ký tự câu trả lời được lưu */
    public const MAX_ANSWER_CHARS = 12000;

    /**
     * @param  list<array{role: 'system'|'user'|'assistant', content: string}>  $messages
     * @return array{content: string, model: string}
     */
    public function complete(array $messages): array
    {
        $apiKey = (string) config('services.openai.api_key');
        $model = (string) config('services.openai.model');
        $baseUrl = trim((string) config('services.openai.base_url'));
        if (trim($apiKey) === '' || trim($model) === '' || $baseUrl === '') {
            throw AiChatException::notConfigured();
        }

        $timeout = min(self::MAX_TIMEOUT_SECONDS, max(10, (int) config('services.openai.timeout', 60)));
        // Chỉ NỚI giới hạn thời gian đang có (web: thường 30 giây); không đặt giới hạn mới khi tiến trình đang không giới
        // hạn (CLI/queue: max_execution_time = 0) – set_time_limit áp dụng cho cả phần còn lại của tiến trình.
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
                    'messages' => $messages,
                    'temperature' => 0.2,
                ]);
        } catch (ConnectionException) {
            throw AiChatException::timeout();
        }

        if ($response->status() === 429) {
            throw AiChatException::providerBusy();
        }
        if (! $response->successful()) {
            throw AiChatException::providerError($response->status());
        }

        $message = $response->json('choices.0.message');
        if (! is_array($message) || ! empty($message['refusal'])) {
            throw AiChatException::invalidOutput(['missing_or_refused_message']);
        }
        $content = $message['content'] ?? null;
        if (! is_string($content) || trim($content) === '') {
            throw AiChatException::invalidOutput(['missing_content']);
        }

        $content = trim($content);
        if (mb_strlen($content) > self::MAX_ANSWER_CHARS) {
            $content = rtrim(mb_substr($content, 0, self::MAX_ANSWER_CHARS)).'…';
        }

        return ['content' => $content, 'model' => (string) ($response->json('model') ?: $model)];
    }
}
