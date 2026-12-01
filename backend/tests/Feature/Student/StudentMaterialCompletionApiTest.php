<?php

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\User;
use App\Services\Courses\EnrollmentProgressCalculator;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P2-3 – POST /api/student/courses/{course}/materials/{document}/completion (MaterialCompletionService).
 * Chỉ SQLite in-memory: không có hai kết nối song song thật – nhánh request đồng thời được mô phỏng (xem test tương ứng).
 */
class StudentMaterialCompletionApiTest extends TestCase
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

    private function link(?Course $course = null, array $attributes = []): CourseDocument
    {
        return CourseDocument::factory()->for($course ?? $this->course)->create($attributes);
    }

    private function retiredLink(string $offsetFromEnrollment): CourseDocument
    {
        return CourseDocument::factory()->for($this->course)
            ->retired(at: $this->enrolledAt->copy()->modify($offsetFromEnrollment))->create();
    }

    private function enroll(?User $user = null, ?Course $course = null, array $attributes = []): Enrollment
    {
        return Enrollment::factory()->for($user ?? $this->student)->for($course ?? $this->course)
            ->create(['enrolled_at' => $this->enrolledAt, ...$attributes]);
    }

    private function url(int|string $documentId, ?Course $course = null): string
    {
        return '/api/student/courses/'.($course ?? $this->course)->id."/materials/{$documentId}/completion";
    }

    private function complete(CourseDocument $link, ?User $user = null): TestResponse
    {
        return $this->as($user ?? $this->student)->postJson($this->url($link->document_id, $link->course));
    }

    private function rows(?Enrollment $enrollment = null): int
    {
        return EnrollmentDocumentProgress::query()
            ->when($enrollment, fn ($q) => $q->where('enrollment_id', $enrollment->id))->count();
    }

    private function progressOf(Enrollment $enrollment): array
    {
        return app(EnrollmentProgressCalculator::class)->forEnrollment($enrollment->fresh());
    }

    private function assertNotFound(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertSame(0, $this->rows());
    }

    // ---------- Ghi nhận và idempotency ----------

    public function test_first_confirmation_returns_201_and_stores_the_completion(): void
    {
        $first = $this->link();
        $this->link();
        $enrollment = $this->enroll();
        Carbon::setTestNow('2026-11-20 09:30:00');

        $response = $this->complete($first)->assertCreated()
            ->assertExactJson([
                'data' => [
                    'document_id' => $first->document_id,
                    'is_completed' => true,
                    'completed_at' => Carbon::parse('2026-11-20 09:30:00')->toIso8601String(),
                    'completion_method' => 'student_confirmation',
                    'counts_toward_progress' => true,
                ],
                'progress' => ['completed_count' => 1, 'total_count' => 2, 'percent' => 50],
            ]);

        $row = EnrollmentDocumentProgress::query()->sole();
        $this->assertSame([$enrollment->id, $first->document_id, true, 'student_confirmation', '2026-11-20 09:30:00'],
            [$row->enrollment_id, $row->document_id, $row->is_completed, $row->completion_method, $row->completed_at->format('Y-m-d H:i:s')]);
        $this->assertSame($this->progressOf($enrollment), $response->json('progress'));
        $this->assertSame('in_progress', $enrollment->fresh()->status->value, 'không đổi trạng thái enrollment');
        Carbon::setTestNow();
    }

    public function test_repeat_confirmation_returns_200_without_new_row_or_new_timestamp(): void
    {
        $link = $this->link();
        $this->enroll();
        Carbon::setTestNow('2026-11-20 09:30:00');
        $firstAt = $this->complete($link)->assertCreated()->json('data.completed_at');

        Carbon::setTestNow('2026-11-21 10:00:00');
        $this->complete($link)->assertOk()
            ->assertJsonPath('data.completed_at', $firstAt)
            ->assertJsonPath('data.is_completed', true)
            ->assertJsonPath('progress', ['completed_count' => 1, 'total_count' => 1, 'percent' => 100]);

        $this->assertSame(1, $this->rows());
        $this->assertSame('2026-11-20 09:30:00', EnrollmentDocumentProgress::query()->sole()->completed_at->format('Y-m-d H:i:s'));
        Carbon::setTestNow();
    }

    public function test_existing_incomplete_row_is_marked_completed(): void
    {
        $link = $this->link();
        $enrollment = $this->enroll();
        (new EnrollmentDocumentProgress)->forceFill([
            'enrollment_id' => $enrollment->id, 'document_id' => $link->document_id, 'progress_percent' => 40,
        ])->save();

        $this->complete($link)->assertCreated()->assertJsonPath('data.is_completed', true)
            ->assertJsonPath('progress.percent', 100);

        $row = EnrollmentDocumentProgress::query()->sole();
        $this->assertTrue($row->is_completed);
        $this->assertSame('student_confirmation', $row->completion_method);
        $this->assertNotNull($row->completed_at);
        $this->assertSame(40, $row->progress_percent, 'không đụng cột khác');
    }

    public function test_unique_constraint_blocks_a_second_row_for_the_same_enrollment_and_document(): void
    {
        $link = $this->link();
        $enrollment = $this->enroll();
        $this->complete($link)->assertCreated();

        $this->expectException(UniqueConstraintViolationException::class);
        (new EnrollmentDocumentProgress)->forceFill(['enrollment_id' => $enrollment->id, 'document_id' => $link->document_id])->save();
    }

    public function test_concurrent_request_that_committed_first_is_returned_idempotently(): void
    {
        // Mô phỏng (SQLite không có hai kết nối song song): request này đọc thấy "chưa có dòng", nhưng khi INSERT thì
        // một request khác cùng (enrollment, document) đã commit trước → UNIQUE vi phạm → transaction rollback → dòng của
        // request kia vẫn còn. Service phải đọc lại và trả 200, không tạo dòng thứ hai.
        $link = $this->link();
        $enrollment = $this->enroll();
        $competitorAt = '2026-11-19 08:00:00';
        $inserted = false;
        EnrollmentDocumentProgress::creating(function () {
            throw new UniqueConstraintViolationException('sqlite', 'insert into "enrollment_document_progress"', [],
                new PDOException('UNIQUE constraint failed: enrollment_document_progress.enrollment_id, enrollment_document_progress.document_id'));
        });
        Event::listen(TransactionRolledBack::class, function () use (&$inserted, $enrollment, $link, $competitorAt) {
            if (! $inserted) {
                $inserted = true;
                DB::table('enrollment_document_progress')->insert([
                    'enrollment_id' => $enrollment->id, 'document_id' => $link->document_id, 'is_completed' => true,
                    'completion_method' => 'student_confirmation', 'completed_at' => $competitorAt,
                    'watched_seconds' => 0, 'progress_percent' => 0, 'created_at' => $competitorAt, 'updated_at' => $competitorAt,
                ]);
            }
        });

        $this->complete($link)->assertOk()
            ->assertJsonPath('data.completed_at', Carbon::parse($competitorAt)->toIso8601String())
            ->assertJsonPath('progress', ['completed_count' => 1, 'total_count' => 1, 'percent' => 100]);

        $this->assertTrue($inserted);
        $this->assertSame(1, $this->rows());
    }

    // ---------- Quyền truy cập → 404 (giống API đọc học liệu) ----------

    public function test_other_student_and_student_without_enrollment_get_404(): void
    {
        $link = $this->link();
        $this->enroll();
        $classmate = User::factory()->create();
        $this->enroll($classmate, Course::factory()->published()->create()); // có enrollment ở khóa học khác

        $this->assertNotFound($this->complete($link, $classmate));
        $this->assertNotFound($this->complete($link, User::factory()->create()));
    }

    public function test_document_not_matching_the_course_gets_404(): void
    {
        $this->link();
        $this->enroll();
        $otherCourse = Course::factory()->published()->create();
        $foreign = $this->link($otherCourse);
        $this->enroll(course: $otherCourse); // đăng ký cả khóa học kia
        $personal = Document::factory()->for($this->student)->create();

        // document của khóa học khác gửi dưới khóa học này
        $this->assertNotFound($this->as($this->student)->postJson($this->url($foreign->document_id)));
        foreach ([$personal->id, 999999, '99999999999999999999', 'abc'] as $id) {
            $this->assertNotFound($this->as($this->student)->postJson($this->url($id)));
        }
        // khóa học không tồn tại
        $this->as($this->student)->postJson('/api/student/courses/999999/materials/'.$foreign->document_id.'/completion')->assertNotFound();
        $this->assertSame(0, $this->rows());
    }

    public function test_document_of_a_course_the_student_did_not_enroll_in_gets_404(): void
    {
        $this->link();
        $this->enroll();
        $otherCourse = Course::factory()->published()->create();
        $foreign = $this->link($otherCourse);

        $this->assertNotFound($this->complete($foreign));
    }

    public function test_soft_deleted_document_gets_404(): void
    {
        $this->link();
        $deleted = $this->link();
        $this->enroll();
        Document::query()->whereKey($deleted->document_id)->first()->delete();

        $this->assertNotFound($this->complete($deleted));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hiddenRetirementCases(): array
    {
        return [
            'ngừng sử dụng trước khi đăng ký' => ['-1 second'],
            'ngừng sử dụng đúng thời điểm đăng ký' => ['+0 seconds'],
        ];
    }

    #[DataProvider('hiddenRetirementCases')]
    public function test_material_retired_before_or_at_enrollment_gets_404(string $offset): void
    {
        $this->link();
        $retired = $this->retiredLink($offset);
        $this->enroll();

        $this->assertNotFound($this->complete($retired));
    }

    public function test_material_retired_after_enrollment_can_be_completed_and_counts(): void
    {
        $this->link();
        $retired = $this->retiredLink('+1 second');
        $enrollment = $this->enroll();
        $this->assertSame(['completed_count' => 0, 'total_count' => 1, 'percent' => 0], $this->progressOf($enrollment));

        $response = $this->complete($retired)->assertCreated()
            ->assertJsonPath('data.counts_toward_progress', true)
            ->assertJsonPath('progress', ['completed_count' => 1, 'total_count' => 2, 'percent' => 50]);

        $this->assertSame($this->progressOf($enrollment), $response->json('progress'));
    }

    // ---------- Mốc phạm vi (P3-D6) ----------

    public function test_material_added_after_enrollment_is_recorded_but_does_not_count(): void
    {
        $this->link();
        $enrollment = $this->enroll();
        $after = $this->link();
        $before = $this->progressOf($enrollment);

        $response = $this->complete($after)->assertCreated()
            ->assertJsonPath('data.is_completed', true)
            ->assertJsonPath('data.counts_toward_progress', false);

        $this->assertSame($before, $response->json('progress'), 'tiến độ không đổi');
        $this->assertSame(['completed_count' => 0, 'total_count' => 1, 'percent' => 0], $response->json('progress'));
        $this->assertSame(1, $this->rows($enrollment));
    }

    public function test_counts_toward_progress_matches_the_calculator(): void
    {
        $inScope = $this->link();
        $retiredAfter = $this->retiredLink('+1 day');
        $enrollment = $this->enroll();
        $outOfScope = $this->link();

        foreach ([$inScope, $retiredAfter, $outOfScope] as $link) {
            $before = $this->progressOf($enrollment)['completed_count'];
            $response = $this->complete($link)->assertCreated();
            $increased = $response->json('progress.completed_count') === $before + 1;
            $this->assertSame($increased, $response->json('data.counts_toward_progress'), "liên kết {$link->id}");
            $this->assertSame($this->progressOf($enrollment), $response->json('progress'));
        }

        $this->as($this->student)->getJson('/api/student/my-courses')->assertOk()
            ->assertJsonPath('data.0.progress', ['completed_count' => 2, 'total_count' => 2, 'percent' => 100]);
    }

    // ---------- Lỗi nghiệp vụ ----------

    public function test_video_material_returns_422(): void
    {
        $video = $this->link();
        $this->enroll();
        Document::query()->whereKey($video->document_id)->update(['material_type' => 'video']);

        $this->complete($video)->assertUnprocessable()
            ->assertExactJson(['message' => 'Học liệu video được ghi nhận hoàn thành theo thời gian xem, không thể tự xác nhận.',
                'code' => 'material_completion_not_supported']);
        $this->assertSame(0, $this->rows());
    }

    public function test_completed_enrollment_returns_409_without_writing(): void
    {
        $link = $this->link();
        Enrollment::factory()->completed()->for($this->student)->for($this->course)->create(['enrolled_at' => $this->enrolledAt]);

        $this->complete($link)->assertConflict()->assertJsonPath('code', 'enrollment_completed');
        $this->assertSame(0, $this->rows());
    }

    // ---------- Xác thực và vai trò ----------

    public function test_admin_gets_403_and_guest_gets_401(): void
    {
        $link = $this->link();
        $this->enroll();

        $this->as(User::factory()->admin()->create())->postJson($this->url($link->document_id))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->postJson($this->url($link->document_id))->assertUnauthorized();
        $this->assertSame(0, $this->rows());
    }
}
