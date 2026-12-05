<?php

namespace Database\Factories;

use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\VideoWatchSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Phiên xem video cho kiểm thử. Mặc định: phiên `active` của một enrollment `in_progress` với một học liệu video YouTube
 * được gắn vào CHÍNH khóa học của enrollment đó (học liệu thêm sau khi đăng ký – ngoài mốc tiến độ, đúng như video thêm
 * vào khóa học đã có người học). `active_key` khớp quy tắc của migration V2.
 *
 * Đổi trạng thái: dùng state ended() / expired() / superseded() hoặc withStatus($status) – các state này đặt đồng thời
 * `status`, `active_key` và `ended_at`. KHÔNG truyền riêng `['status' => 'ended']` (thiếu ended_at, còn active_key) –
 * model sẽ từ chối lưu (VideoWatchSession::assertConsistentState).
 *
 * @extends Factory<VideoWatchSession>
 */
class VideoWatchSessionFactory extends Factory
{
    protected $model = VideoWatchSession::class;

    public function definition(): array
    {
        return [
            'enrollment_id' => Enrollment::factory(),
            'document_id' => fn (array $attributes) => self::videoMaterialFor(
                (int) Enrollment::query()->whereKey($attributes['enrollment_id'])->value('course_id'),
            )->document_id,
            'session_token' => fn () => (string) Str::uuid(),
            'active_key' => fn (array $attributes) => VideoWatchSession::activeKeyFor(
                (int) $attributes['enrollment_id'], (int) $attributes['document_id'],
            ),
            'status' => VideoWatchSession::STATUS_ACTIVE,
            'started_at' => now(),
            'last_heartbeat_at' => null,
            'ended_at' => null,
            'last_sequence_no' => 0,
            'last_position_seconds' => null,
            'credited_seconds' => 0,
            'rejected_seconds' => 0,
        ];
    }

    public function ended(): static
    {
        return $this->finished(VideoWatchSession::STATUS_ENDED);
    }

    public function expired(): static
    {
        return $this->finished(VideoWatchSession::STATUS_EXPIRED);
    }

    public function superseded(): static
    {
        return $this->finished(VideoWatchSession::STATUS_SUPERSEDED);
    }

    /**
     * Trạng thái bất kỳ với các thuộc tính đi kèm nhất quán (active: active_key theo enrollment/học liệu, chưa có ended_at;
     * trạng thái khác: không có active_key, có ended_at).
     */
    public function withStatus(string $status): static
    {
        if ($status !== VideoWatchSession::STATUS_ACTIVE) {
            return $this->finished($status);
        }

        return $this->state(fn () => [
            'status' => VideoWatchSession::STATUS_ACTIVE,
            'active_key' => fn (array $attributes) => VideoWatchSession::activeKeyFor(
                (int) $attributes['enrollment_id'], (int) $attributes['document_id'],
            ),
            'ended_at' => null,
        ]);
    }

    /**
     * Học liệu video YouTube (scope course) gắn vào khóa học – dữ liệu khớp CHECK `chk_documents_material_shape` của V1.
     */
    public static function videoMaterialFor(int $courseId, int $durationSeconds = 600): CourseDocument
    {
        $document = Document::factory()->courseMaterial($courseId)->create([
            'material_type' => 'video',
            'file_path' => null,
            'original_name' => null,
            'mime_type' => null,
            'file_size' => null,
            'video_source' => 'youtube',
            'video_url' => 'https://www.youtube.com/watch?v='.Str::random(11),
            'duration_seconds' => $durationSeconds,
        ]);

        return CourseDocument::factory()->create(['course_id' => $courseId, 'document_id' => $document->id]);
    }

    private function finished(string $status): static
    {
        return $this->state(fn () => [
            'status' => $status,
            'active_key' => null,
            'ended_at' => now(),
        ]);
    }
}
