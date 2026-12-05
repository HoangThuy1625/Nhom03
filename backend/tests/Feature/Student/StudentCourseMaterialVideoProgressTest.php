<?php

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseCompletionRequirement;
use App\Models\CourseDocument;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\User;
use Carbon\Carbon;
use Database\Factories\VideoWatchSessionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P0.5c V-4B2 – khối `video_progress` (tiến độ xem của CHÍNH sinh viên) trong API đọc học liệu
 * (GET …/materials, GET …/materials/{document}). Chỉ SQLite in-memory.
 */
class StudentCourseMaterialVideoProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private CourseDocument $video;

    private CourseDocument $document;

    private Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-03 10:00:00'));
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/courses']);
        $this->student = User::factory()->create();
        $this->course = Course::factory()->published()->create();
        CourseCompletionRequirement::factory()->for($this->course)->create(['video_watch_threshold_percent' => 80]);
        $this->document = CourseDocument::factory()->for($this->course)->create();
        $this->video = VideoWatchSessionFactory::videoMaterialFor($this->course->id, 600);
        $this->enrollment = $this->enroll($this->student);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function enroll(User $user, ?Course $course = null): Enrollment
    {
        return Enrollment::factory()->for($user)->for($course ?? $this->course)->create();
    }

    private function watch(Enrollment $enrollment, CourseDocument $link, int $seconds, int $duration = 600, bool $completed = false): void
    {
        (new EnrollmentDocumentProgress)->forceFill([
            'enrollment_id' => $enrollment->id,
            'document_id' => $link->document_id,
            'last_position_seconds' => $seconds,
            'watched_seconds' => $seconds,
            'watched_segments' => [[0, $seconds]],
            'progress_percent' => intdiv($seconds * 100, $duration),
            'is_completed' => $completed,
            'completion_method' => $completed ? 'watch_time' : null,
            'completed_at' => $completed ? now() : null,
        ])->save();
    }

    /**
     * @return array<int, array<string, mixed>> theo document id
     */
    private function listed(?User $user = null): array
    {
        return collect($this->as($user ?? $this->student)
            ->getJson("/api/student/courses/{$this->course->id}/materials")->assertOk()->json('data'))
            ->keyBy('id')->all();
    }

    public function test_unwatched_video_has_default_progress_and_no_row_is_created(): void
    {
        $item = $this->listed()[$this->video->document_id];

        $this->assertSame([
            'watched_seconds' => 0,
            'progress_percent' => 0,
            'threshold_percent' => 80,
            'resume_position_seconds' => null,
        ], $item['video_progress']);
        $this->assertFalse($item['is_completed']);
        $this->assertTrue($item['counts_toward_progress']);
        $this->assertSame(0, EnrollmentDocumentProgress::query()->count(), 'Đọc danh sách không tạo dòng tiến độ');
    }

    public function test_documents_keep_previous_shape_without_video_progress(): void
    {
        $item = $this->listed()[$this->document->document_id];

        $this->assertArrayNotHasKey('video_progress', $item);
        $this->assertArrayNotHasKey('video', $item);
        $this->assertArrayHasKey('is_completed', $item);
    }

    public function test_in_progress_and_completed_video(): void
    {
        $this->watch($this->enrollment, $this->video, 150);
        $item = $this->listed()[$this->video->document_id];
        $this->assertSame(['watched_seconds' => 150, 'progress_percent' => 25, 'threshold_percent' => 80, 'resume_position_seconds' => 150], $item['video_progress']);
        $this->assertFalse($item['is_completed']);

        EnrollmentDocumentProgress::query()->update([
            'watched_seconds' => 500, 'progress_percent' => 83, 'last_position_seconds' => 500,
            'is_completed' => true, 'completion_method' => 'watch_time', 'completed_at' => now(),
        ]);
        $item = $this->listed()[$this->video->document_id];
        $this->assertSame(83, $item['video_progress']['progress_percent']);
        $this->assertTrue($item['is_completed']);
        $this->assertNotNull($item['completed_at']);
    }

    public function test_single_material_endpoint_returns_same_block(): void
    {
        $this->watch($this->enrollment, $this->video, 60);

        $this->as($this->student)
            ->getJson("/api/student/courses/{$this->course->id}/materials/{$this->video->document_id}")
            ->assertOk()
            ->assertJsonPath('data.video_progress.watched_seconds', 60)
            ->assertJsonPath('data.video_progress.progress_percent', 10)
            ->assertJsonPath('data.video_progress.threshold_percent', 80)
            ->assertJsonPath('data.video.video_id', fn ($id) => is_string($id) && strlen($id) === 11)
            ->assertJsonMissingPath('data.video.video_url');
    }

    public function test_only_own_enrollment_progress_is_returned(): void
    {
        $other = User::factory()->create();
        $otherEnrollment = $this->enroll($other);
        $this->watch($otherEnrollment, $this->video, 300);

        $this->assertSame(0, $this->listed()[$this->video->document_id]['video_progress']['watched_seconds']);
        $this->assertSame(300, $this->listed($other)[$this->video->document_id]['video_progress']['watched_seconds']);

        // Tiến độ của cùng sinh viên ở khóa học khác (cùng document không thể – document_id gắn một khóa học) không lẫn vào
        $otherCourse = Course::factory()->published()->create();
        $foreignVideo = VideoWatchSessionFactory::videoMaterialFor($otherCourse->id);
        $this->watch($this->enroll($this->student, $otherCourse), $foreignVideo, 120);
        $this->assertArrayNotHasKey($foreignVideo->document_id, $this->listed());
    }

    public function test_video_outside_progress_scope_is_reported_but_not_counted(): void
    {
        $late = VideoWatchSessionFactory::videoMaterialFor($this->course->id, 100);
        $this->watch($this->enrollment, $late, 90, 100, completed: true);

        $item = $this->listed()[$late->document_id];
        $this->assertTrue($item['is_completed']);
        $this->assertFalse($item['counts_toward_progress']);
        $this->assertSame(90, $item['video_progress']['progress_percent']);
    }

    public function test_threshold_is_null_without_completion_requirements(): void
    {
        CourseCompletionRequirement::query()->delete();

        $this->assertNull($this->listed()[$this->video->document_id]['video_progress']['threshold_percent']);
    }

    public function test_listing_runs_constant_number_of_queries(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->listed();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->watch($this->enrollment, $this->video, 30);
        $before = $count();
        foreach (range(1, 4) as $_) {
            $this->watch($this->enrollment, VideoWatchSessionFactory::videoMaterialFor($this->course->id), 30);
        }

        $this->assertSame($before, $count(), 'Số truy vấn không tăng theo số học liệu video');
    }
}
