<?php

namespace App\Http\Requests\Student\Courses;

use App\Models\VideoWatchHeartbeat;
use App\Services\Courses\VideoSegments;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST …/materials/{document}/watch-sessions/{token}/heartbeats (P0.5c V-3B-3) – CHỈ kiểm tra định dạng.
 *
 * Client chỉ khai sequence_no, player_state và đoạn vừa phát [from_seconds, to_seconds] (cùng có hoặc cùng null =
 * nhịp giữ phiên). Thời gian trôi qua, số giây được cộng, tiến độ, trạng thái hoàn thành và mốc thời gian đều do máy
 * chủ tính: các trường đó bị từ chối rõ ràng (prohibited); trường lạ khác không nằm trong validated() nên không bao giờ
 * được dùng. Khoảng 0–14.400 và tối đa 3 chữ số thập phân khớp CHECK `reported_range` và cột DECIMAL(10,3).
 */
class VideoHeartbeatRequest extends FormRequest
{
    public const MAX_SEQUENCE_NO = 1000000;

    /** Trường do máy chủ tính – client gửi lên → 422 */
    public const SERVER_ONLY_FIELDS = [
        'elapsed_ms', 'server_elapsed_ms', 'credited_seconds', 'rejected_seconds', 'watched_seconds', 'watched_segments',
        'progress_percent', 'is_completed', 'completed_at', 'completion_method', 'result', 'started_at',
        'last_heartbeat_at', 'received_at', 'ended_at', 'status',
    ];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sequence_no' => ['required', 'integer:strict', 'between:1,'.self::MAX_SEQUENCE_NO],
            'player_state' => ['required', 'string', 'in:'.implode(',', VideoWatchHeartbeat::PLAYER_STATES)],
            ...self::positionRules(),
            ...self::serverOnlyRules(),
        ];
    }

    public function messages(): array
    {
        return self::sharedMessages();
    }

    /**
     * Vị trí đã kiểm tra (int|float) hoặc null.
     */
    public function position(string $key): int|float|null
    {
        return self::toNumber($this->validated($key));
    }

    /**
     * @return array<string, list<string>>
     */
    public static function positionRules(): array
    {
        $range = 'between:0,'.VideoSegments::MAX_DURATION_SECONDS;

        return [
            'from_seconds' => ['nullable', 'required_with:to_seconds', 'numeric', 'decimal:0,3', $range],
            'to_seconds' => ['nullable', 'required_with:from_seconds', 'numeric', 'decimal:0,3', $range],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function serverOnlyRules(): array
    {
        return array_fill_keys(self::SERVER_ONLY_FIELDS, ['prohibited']);
    }

    /**
     * @return array<string, string>
     */
    public static function sharedMessages(): array
    {
        $max = VideoSegments::MAX_DURATION_SECONDS;
        $messages = [
            'sequence_no.required' => 'Thiếu số thứ tự nhịp báo.',
            'sequence_no.required_with' => 'Đoạn cuối phải kèm số thứ tự nhịp báo.',
            'sequence_no.integer' => 'Số thứ tự nhịp báo phải là số nguyên.',
            'sequence_no.between' => 'Số thứ tự nhịp báo phải từ 1 đến '.self::MAX_SEQUENCE_NO.'.',
            'player_state.required' => 'Thiếu trạng thái trình phát.',
            'player_state.required_with' => 'Đoạn cuối phải kèm trạng thái trình phát.',
            'player_state.string' => 'Trạng thái trình phát không hợp lệ.',
            'player_state.in' => 'Trạng thái trình phát không hợp lệ.',
        ];
        foreach (['from_seconds' => 'bắt đầu', 'to_seconds' => 'kết thúc'] as $field => $label) {
            $messages += [
                "{$field}.required_with" => 'Vị trí bắt đầu và kết thúc phải cùng có hoặc cùng để trống.',
                "{$field}.numeric" => "Vị trí {$label} phải là số giây.",
                "{$field}.decimal" => "Vị trí {$label} có tối đa 3 chữ số thập phân.",
                "{$field}.between" => "Vị trí {$label} phải từ 0 đến {$max} giây.",
            ];
        }
        foreach (self::SERVER_ONLY_FIELDS as $field) {
            $messages["{$field}.prohibited"] = 'Trường này do máy chủ tính, không được gửi lên.';
        }

        return $messages;
    }

    public static function toNumber(mixed $value): int|float|null
    {
        return $value === null ? null : $value + 0;
    }
}
