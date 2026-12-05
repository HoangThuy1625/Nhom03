<?php

namespace App\Http\Requests\Student\Courses;

use App\Models\VideoWatchHeartbeat;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST …/materials/{document}/watch-sessions/{token}/close (P0.5c V-3B-3) – body tùy chọn.
 *
 * Body rỗng → chỉ đóng phiên. Gửi đoạn cuối → bắt buộc đủ sequence_no và player_state; from_seconds/to_seconds theo
 * cùng quy tắc nhịp báo (VideoHeartbeatRequest). Trường do máy chủ tính bị từ chối.
 */
class CloseVideoWatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sequence_no' => [
                'required_with:player_state,from_seconds,to_seconds', 'integer:strict',
                'between:1,'.VideoHeartbeatRequest::MAX_SEQUENCE_NO,
            ],
            'player_state' => [
                'required_with:sequence_no', 'string', 'in:'.implode(',', VideoWatchHeartbeat::PLAYER_STATES),
            ],
            ...VideoHeartbeatRequest::positionRules(),
            ...VideoHeartbeatRequest::serverOnlyRules(),
        ];
    }

    public function messages(): array
    {
        return VideoHeartbeatRequest::sharedMessages();
    }

    public function sequenceNo(): ?int
    {
        return $this->validated('sequence_no');
    }

    public function playerState(): ?string
    {
        return $this->validated('player_state');
    }

    public function position(string $key): int|float|null
    {
        return VideoHeartbeatRequest::toNumber($this->validated($key));
    }
}
