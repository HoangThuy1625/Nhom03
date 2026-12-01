<?php

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\User;
use App\Services\Courses\EnrollmentProgressCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P2-3 giai đoạn 2C – trạng thái hoàn thành trong API đọc học liệu (GET …/materials, GET …/materials/{document}) để
 * giao diện hiển thị đúng sau khi tải lại trang. Chỉ SQLite in-memory.
 */
class StudentCourseMaterialCompletionStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private Carbon $enrolledAt;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/courses']);
        $this->student = User::factory()->create();
        $this->course = Course::factory()->published()->create();
        $this->enrolledAt = Carbon::parse('2026-11-10 12:00:00');
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function link(array $attributes = []): CourseDocument
    {
        return CourseDocument::factory()->for($this->course)->create($attributes);
    }

    private function retiredLink(string $offsetFromEnrollment): CourseDocument
    {
        return CourseDocument::factory()->for($this->course)
            ->retired(at: $this->enrolledAt->copy()->modify($offsetFromEnrollment))->create();
    }

    private function enroll(?User $user = null): Enrollment
    {
        return Enrollment::factory()->for($user ?? $this->student)->for($this->course)->create(['enrolled_at' => $this->enrolledAt]);
    }

    private function markCompleted(Enrollment $enrollment, CourseDocument $link, bool $completed = true, string $at = '2026-11-15 08:00:00'): void
    {
        (new EnrollmentDocumentProgress)->forceFill([
            'enrollment_id' => $enrollment->id,
            'document_id' => $link->document_id,
            'is_completed' => $completed,
            'completion_method' => $completed ? 'student_confirmation' : null,
            'completed_at' => $completed ? $at : null,
        ])->save();
    }

    /**
     * @return array<int, array{is_completed: bool, completed_at: ?string, counts_toward_progress: bool}> theo document id
     */
    private function listed(?User $user = null): array
    {
        $data = $this->as($user ?? $this->student)->getJson("/api/student/courses/{$this->course->id}/materials")->assertOk()->json('data');

        return collect($data)->mapWithKeys(fn (array $item) => [$item['id'] => [
            'is_completed' => $item['is_completed'],
            'completed_at' => $item['completed_at'],
            'counts_toward_progress' => $item['counts_toward_progress'],
        ]])->all();
    }

    private function expected(bool $completed, bool $counts, ?string $at = null): array
    {
        return ['is_completed' => $completed, 'completed_at' => $at === null ? null : Carbon::parse($at)->toIso8601String(), 'counts_toward_progress' => $counts];
    }

    public function test_list_and_detail_show_the_callers_own_completion_status(): void
    {
        $done = $this->link();
        $pending = $this->link();
        $enrollment = $this->enroll();
        $this->markCompleted($enrollment, $done);

        $this->assertSame([
            $done->document_id => $this->expected(true, true, '2026-11-15 08:00:00'),
            $pending->document_id => $this->expected(false, true),
        ], $this->listed());

        $this->as($this->student)->getJson("/api/student/courses/{$this->course->id}/materials/{$done->document_id}")->assertOk()
            ->assertJsonPath('data.is_completed', true)
            ->assertJsonPath('data.completed_at', Carbon::parse('2026-11-15 08:00:00')->toIso8601String())
            ->assertJsonPath('data.counts_toward_progress', true);
        $this->as($this->student)->getJson("/api/student/courses/{$this->course->id}/materials/{$pending->document_id}")->assertOk()
            ->assertJsonPath('data.is_completed', false)
            ->assertJsonPath('data.completed_at', null);
    }

    public function test_another_students_completion_is_never_shown(): void
    {
        $link = $this->link();
        $this->enroll();
        $classmate = User::factory()->create();
        $classmateEnrollment = $this->enroll($classmate);
        $this->markCompleted($classmateEnrollment, $link);
        $this->markCompleted($this->enroll(User::factory()->create()), $link, completed: false);

        $this->assertSame([$link->document_id => $this->expected(false, true)], $this->listed());
        $this->assertSame([$link->document_id => $this->expected(true, true, '2026-11-15 08:00:00')], $this->listed($classmate));
    }

    public function test_incomplete_progress_row_is_not_shown_as_completed(): void
    {
        $link = $this->link();
        $enrollment = $this->enroll();
        $this->markCompleted($enrollment, $link, completed: false);

        $this->assertSame([$link->document_id => $this->expected(false, true)], $this->listed());
    }

    public function test_material_added_after_enrollment_shows_completed_but_does_not_count(): void
    {
        $this->link();
        $enrollment = $this->enroll();
        $after = $this->link();
        $this->markCompleted($enrollment, $after);

        $this->assertSame($this->expected(true, false, '2026-11-15 08:00:00'), $this->listed()[$after->document_id]);
    }

    public function test_material_retired_after_enrollment_follows_c1(): void
    {
        $this->link();
        $retiredDone = $this->retiredLink('+1 day');
        $retiredPending = $this->retiredLink('+2 days');
        $enrollment = $this->enroll();
        $this->markCompleted($enrollment, $retiredDone);

        $listed = $this->listed();
        $this->assertSame($this->expected(true, true, '2026-11-15 08:00:00'), $listed[$retiredDone->document_id], 'đã hoàn thành → vẫn tính');
        $this->assertSame($this->expected(false, false), $listed[$retiredPending->document_id], 'chưa hoàn thành → ra khỏi mẫu số');
    }

    public function test_listed_flags_add_up_to_the_calculator_progress(): void
    {
        // Đủ các loại liên kết: đang dùng (xong / chưa), ngừng sử dụng sau đăng ký (xong / chưa), ngoài mốc (xong / chưa),
        // ngừng sử dụng trước đăng ký (không được xem), tài liệu đã xóa mềm (không được xem).
        $activeDone = $this->link();
        $this->link();
        $retiredDone = $this->retiredLink('+1 day');
        $this->retiredLink('+2 days');
        $this->retiredLink('-1 day');
        $deleted = $this->link();
        $enrollment = $this->enroll();
        $afterDone = $this->link();
        $this->link();
        foreach ([$activeDone, $retiredDone, $afterDone, $deleted] as $link) {
            $this->markCompleted($enrollment, $link);
        }
        Document::query()->whereKey($deleted->document_id)->first()->delete();

        $listed = collect($this->listed());
        $progress = app(EnrollmentProgressCalculator::class)->forEnrollment($enrollment->fresh());

        $this->assertSame(['completed_count' => 2, 'total_count' => 3, 'percent' => 66], $progress);
        $this->assertSame($progress['total_count'], $listed->where('counts_toward_progress', true)->count());
        $this->assertSame($progress['completed_count'], $listed->where('counts_toward_progress', true)->where('is_completed', true)->count());
        $this->assertSame(3, $listed->where('is_completed', true)->count(), 'học liệu ngoài mốc vẫn hiển thị đã hoàn thành');
    }

    public function test_completion_via_api_is_visible_after_reload(): void
    {
        $link = $this->link();
        $this->enroll();
        Carbon::setTestNow('2026-11-20 09:30:00');
        $completedAt = $this->as($this->student)->postJson("/api/student/courses/{$this->course->id}/materials/{$link->document_id}/completion")
            ->assertCreated()->json('data.completed_at');
        Carbon::setTestNow();

        $this->assertSame([$link->document_id => ['is_completed' => true, 'completed_at' => $completedAt, 'counts_toward_progress' => true]], $this->listed());
    }

    public function test_material_list_loads_completion_with_one_query_regardless_of_size(): void
    {
        $enrollment = $this->enroll(); // factory tạo một liên kết
        $countQueries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->as($this->student)->getJson("/api/student/courses/{$this->course->id}/materials")->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $withOne = $countQueries();
        foreach (range(1, 5) as $ignored) {
            $this->markCompleted($enrollment, $this->link());
        }
        $withSix = $countQueries();

        $this->assertCount(6, $this->listed());
        $this->assertSame($withOne, $withSix, 'không N+1');
    }
}
