<?php

namespace App\Http\Resources\Student;

use App\Services\Courses\VideoWatchOutcome;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Phản hồi API theo dõi xem video của CHÍNH sinh viên (P0.5c V-3B-3) – liệt kê tường minh từng trường.
 *
 * Không bao giờ trả video_url (D11), active_key, id phiên, enrollment_id, user_id hay dữ liệu nhịp báo thô. Token
 * phiên chỉ có trong phản hồi mở phiên.
 *
 *  - open:      session_token, heartbeat_interval_seconds, expires_after_seconds, max_playback_rate, video, progress
 *  - heartbeat: result, credited_seconds, completed_now, progress
 *  - close:     status, credited_seconds, progress
 *
 * @property VideoWatchOutcome $resource
 */
class VideoWatchResource extends JsonResource
{
    public const OPEN = 'open';

    public const HEARTBEAT = 'heartbeat';

    public const CLOSE = 'close';

    public function __construct(VideoWatchOutcome $outcome, private readonly string $mode)
    {
        parent::__construct($outcome);
    }

    public function toArray(Request $request): array
    {
        $outcome = $this->resource;

        return match ($this->mode) {
            self::OPEN => [
                ...array_intersect_key($outcome->sessionSummary(), array_flip([
                    'session_token', 'heartbeat_interval_seconds', 'expires_after_seconds', 'max_playback_rate',
                ])),
                'video' => [
                    'video_id' => $outcome->videoId,
                    'duration_seconds' => $outcome->durationSeconds,
                ],
                'progress' => $outcome->progressSummary(),
            ],
            self::HEARTBEAT => [
                'result' => $outcome->result,
                'credited_seconds' => $outcome->creditedSeconds,
                'completed_now' => $outcome->completedNow,
                'progress' => $outcome->progressSummary(),
            ],
            self::CLOSE => [
                'status' => $outcome->session->status,
                'credited_seconds' => $outcome->creditedSeconds,
                'progress' => $outcome->progressSummary(),
            ],
        };
    }
}
