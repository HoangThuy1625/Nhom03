<?php

namespace App\Services\Courses;

use App\Models\EnrollmentDocumentProgress;
use App\Models\VideoWatchSession;

/**
 * Kết quả của một thao tác theo dõi xem video (VideoWatchService::open/heartbeat/close – P0.5c V-3B-2). Bất biến.
 *
 *  - session: phiên sau thao tác (đã lưu); progress: dòng tiến độ của enrollment–học liệu (null khi chưa có gì để ghi).
 *  - result: kết quả nhịp báo (accepted/clamped/rejected/keepalive theo VideoSegments, hoặc `duplicate` – sequence đã
 *    xử lý, không ghi gì); null khi mở phiên hoặc đóng phiên không kèm đoạn cuối.
 *  - completedNow: học liệu VỪA chuyển sang hoàn thành trong thao tác này (false → true đúng một lần).
 *  - countsTowardProgress: liên kết nằm trong mốc progress_scope_link_id (video thêm sau khi đăng ký vẫn được ghi tiến
 *    độ riêng nhưng không tính vào tiến độ tổng C1).
 * Không chứa video_url (D11) – chỉ ID video để nhúng player.
 */
final readonly class VideoWatchOutcome
{
    public const RESULT_DUPLICATE = 'duplicate';

    public function __construct(
        public VideoWatchSession $session,
        public ?EnrollmentDocumentProgress $progress,
        public ?string $result,
        public int $creditedSeconds,
        public bool $completedNow,
        public bool $countsTowardProgress,
        public string $videoId,
        public int $durationSeconds,
        public ?int $thresholdPercent,
    ) {}

    /**
     * Thông số phiên cho client (token chỉ trả khi phiên còn active).
     *
     * @return array{session_token: string|null, status: string, heartbeat_interval_seconds: int, expires_after_seconds: int, max_playback_rate: int}
     */
    public function sessionSummary(): array
    {
        return [
            'session_token' => $this->session->isActive() ? $this->session->session_token : null,
            'status' => $this->session->status,
            'heartbeat_interval_seconds' => VideoSegments::HEARTBEAT_INTERVAL_SECONDS,
            'expires_after_seconds' => VideoSegments::SESSION_EXPIRY_SECONDS,
            'max_playback_rate' => VideoSegments::MAX_PLAYBACK_RATE,
        ];
    }

    /**
     * @return array{provider: string, video_id: string, duration_seconds: int}
     */
    public function video(): array
    {
        return ['provider' => 'youtube', 'video_id' => $this->videoId, 'duration_seconds' => $this->durationSeconds];
    }

    /**
     * @return array{watched_seconds: int, progress_percent: int, threshold_percent: int|null, is_completed: bool, counts_toward_progress: bool, resume_position_seconds: int|null}
     */
    public function progressSummary(): array
    {
        return [
            'watched_seconds' => (int) ($this->progress?->watched_seconds ?? 0),
            'progress_percent' => (int) ($this->progress?->progress_percent ?? 0),
            'threshold_percent' => $this->thresholdPercent,
            'is_completed' => (bool) ($this->progress?->is_completed ?? false),
            'counts_toward_progress' => $this->countsTowardProgress,
            'resume_position_seconds' => $this->progress?->last_position_seconds,
        ];
    }
}
