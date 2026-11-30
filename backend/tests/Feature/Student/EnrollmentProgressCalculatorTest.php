<?php

namespace Tests\Feature\Student;

use App\Enums\DocumentScope;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P2-3 – tỷ lệ hoàn thành học liệu (ERD_DATABASE_STATUS.md mục 4.3.1–4.3.2, công thức C1, mốc P3-D6) và khối
 * `progress` trong các API sinh viên. Chỉ SQLite in-memory (tests/TestCase.php).
 */
class EnrollmentProgressCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private EnrollmentProgressCalculator $calculator;

    private User $student;

    private Course $course;

    private Carbon $enrolledAt;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/my-courses']);
        $this->calculator = app(EnrollmentProgressCalculator::class);
        $this->student = User::factory()->create();
        $this->course = Course::factory()->published()->create();
        $this->enrolledAt = Carbon::parse('2026-11-10 12:00:00');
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

    private function enroll(?User $user = null, ?Course $course = null): Enrollment
    {
        return Enrollment::factory()->for($user ?? $this->student)->for($course ?? $this->course)
            ->create(['enrolled_at' => $this->enrolledAt]);
    }

    private function complete(Enrollment $enrollment, CourseDocument $link, bool $completed = true): void
    {
        (new EnrollmentDocumentProgress)->forceFill([
            'enrollment_id' => $enrollment->id,
            'document_id' => $link->document_id,
            'is_completed' => $completed,
            'completion_method' => $completed ? 'student_confirmation' : null,
            'completed_at' => $completed ? now() : null,
        ])->save();
    }

    private function assertProgress(Enrollment $enrollment, int $completed, int $total, ?int $percent): void
    {
        $this->assertSame(
            ['completed_count' => $completed, 'total_count' => $total, 'percent' => $percent],
            $this->calculator->forEnrollment($enrollment->fresh()),
        );
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    // ---------- Công thức cơ bản ----------

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function ratioCases(): array
    {
        return [
            '0/1 → 0%' => [1, 0, 0],
            '1/2 → 50%' => [2, 1, 50],
            '1/3 → 33% (làm tròn xuống)' => [3, 1, 33],
            '2/3 → 66% (làm tròn xuống)' => [3, 2, 66],
            '2/2 → 100%' => [2, 2, 100],
        ];
    }

    #[DataProvider('ratioCases')]
    public function test_percent_is_floor_of_completed_over_total(int $total, int $completed, int $percent): void
    {
        $links = collect(range(1, $total))->map(fn () => $this->link());
        $enrollment = $this->enroll();
        $links->take($completed)->each(fn (CourseDocument $link) => $this->complete($enrollment, $link));

        $this->assertProgress($enrollment, $completed, $total, $percent);
    }

    public function test_percent_is_null_when_nothing_is_in_scope(): void
    {
        $enrollment = $this->enroll(); // factory tạo đúng một liên kết làm mốc
        Document::query()->whereKey($enrollment->progressScopeLink->document_id)->first()->delete();

        $this->assertProgress($enrollment, 0, 0, null);
    }

    public function test_incomplete_progress_rows_and_other_enrollments_do_not_count(): void
    {
        $first = $this->link();
        $second = $this->link();
        $enrollment = $this->enroll();
        $this->complete($enrollment, $first, completed: false); // ví dụ: video đang xem dở (P0.3-4)
        $classmate = $this->enroll(User::factory()->create());
        $this->complete($classmate, $first);
        $this->complete($classmate, $second);

        $this->assertProgress($enrollment, 0, 2, 0);
        $this->assertProgress($classmate, 2, 2, 100);
    }

    // ---------- Ngừng sử dụng (C1) ----------

    public function test_material_retired_after_enrollment_and_completed_stays_in_both_numerator_and_denominator(): void
    {
        $active = $this->link();
        $retired = $this->link();
        $enrollment = $this->enroll();
        $this->complete($enrollment, $retired);
        $this->assertProgress($enrollment, 1, 2, 50);

        $retired->forceFill(['retired_at' => $this->enrolledAt->copy()->addDay(), 'retired_by' => User::factory()->admin()->create()->id,
            'retired_reason' => 'Lỗi nội dung'])->save();

        $this->assertProgress($enrollment, 1, 2, 50); // không giảm
        $this->assertNotNull($active->id);
    }

    public function test_material_retired_after_enrollment_and_not_completed_leaves_the_denominator(): void
    {
        // ERD 4.3.2 (C1): học liệu ngừng sử dụng mà E CHƯA hoàn thành không thuộc D(E) – không bắt học học liệu lỗi.
        $done = $this->link();
        $pending = $this->link();
        $enrollment = $this->enroll();
        $this->complete($enrollment, $done);
        $this->assertProgress($enrollment, 1, 2, 50);

        $pending->forceFill(['retired_at' => $this->enrolledAt->copy()->addDay(), 'retired_by' => User::factory()->admin()->create()->id,
            'retired_reason' => 'Lỗi nội dung'])->save();

        $this->assertProgress($enrollment, 1, 1, 100); // tỷ lệ chỉ tăng, không giảm
    }

    /**
     * @return array<string, array{string}>
     */
    public static function retiredNotVisibleCases(): array
    {
        return [
            'ngừng sử dụng trước khi đăng ký' => ['-1 second'],
            'ngừng sử dụng đúng thời điểm đăng ký (bằng nhau → không được xem)' => ['+0 seconds'],
        ];
    }

    #[DataProvider('retiredNotVisibleCases')]
    public function test_material_retired_before_enrollment_is_never_counted(string $offset): void
    {
        $active = $this->link();
        $retired = $this->retiredLink($offset);
        $enrollment = $this->enroll();
        $this->assertSame($retired->id, $enrollment->progress_scope_link_id, 'liên kết nằm trong mốc nhưng không được xem');
        $this->complete($enrollment, $retired); // kể cả khi có dòng hoàn thành (dữ liệu bất thường)

        $this->assertProgress($enrollment, 0, 1, 0);
        $this->assertNotNull($active->id);
    }

    public function test_material_retired_one_second_after_enrollment_is_visible_and_follows_c1(): void
    {
        $active = $this->link();
        $retired = $this->retiredLink('+1 second');
        $enrollment = $this->enroll();

        $this->assertProgress($enrollment, 0, 1, 0); // chưa hoàn thành → ngoài mẫu số
        $this->complete($enrollment, $retired);
        $this->assertProgress($enrollment, 1, 2, 50); // đã hoàn thành → trong cả tử và mẫu
        $this->assertNotNull($active->id);
    }

    // ---------- Mốc phạm vi (P3-D6) ----------

    public function test_material_added_after_enrollment_is_not_counted_even_when_completed(): void
    {
        $before = $this->link();
        $enrollment = $this->enroll();
        $after = $this->link();
        $this->complete($enrollment, $before);
        $this->complete($enrollment, $after); // vẫn lưu được trạng thái hoàn thành, nhưng ngoài phạm vi

        $this->assertProgress($enrollment, 1, 1, 100);

        $later = $this->enroll(User::factory()->create()); // enrollment tạo sau tính học liệu mới bình thường
        $this->assertSame($after->id, $later->progress_scope_link_id);
        $this->assertProgress($later, 0, 2, 0);
    }

    // ---------- Tài liệu không hợp lệ ----------

    public function test_soft_deleted_and_non_course_scope_documents_are_not_counted(): void
    {
        $valid = $this->link();
        $deleted = $this->link();
        $personalDocument = Document::factory()->for($this->student)->create(); // scope personal
        $personal = $this->link(attributes: ['document_id' => $personalDocument->id]);
        $enrollment = $this->enroll();
        foreach ([$valid, $deleted, $personal] as $link) {
            $this->complete($enrollment, $link);
        }
        Document::query()->whereKey($deleted->document_id)->first()->delete();

        $this->assertSame(DocumentScope::Personal, $personalDocument->fresh()->scope);
        $this->assertProgress($enrollment, 1, 1, 100);
    }

    public function test_counted_links_match_the_student_material_list_rule(): void
    {
        // Chống lệch quy tắc: chưa hoàn thành gì → D(E) = đúng các liên kết đang dùng mà API học liệu liệt kê (trong mốc).
        $this->link();
        $this->retiredLink('-1 day');
        $this->retiredLink('+1 day');
        $deleted = $this->link();
        $personal = $this->link(attributes: ['document_id' => Document::factory()->for($this->student)->create()->id]);
        $enrollment = $this->enroll();
        $this->link(); // sau mốc
        Document::query()->whereKey($deleted->document_id)->first()->delete();

        $listed = collect($this->as($this->student)->getJson("/api/student/courses/{$this->course->id}/materials")->assertOk()->json('data'));
        $expected = CourseDocument::query()->where('course_id', $this->course->id)
            ->whereIn('document_id', $listed->pluck('id'))
            ->where('id', '<=', $enrollment->progress_scope_link_id)
            ->whereNull('retired_at')
            ->count();

        $this->assertSame(1, $expected);
        $this->assertNotContains($personal->document_id, $listed->pluck('id'));
        $this->assertProgress($enrollment, 0, $expected, 0);
    }

    // ---------- Theo lô ----------

    public function test_batch_matches_individual_results_with_a_single_query(): void
    {
        $otherCourse = Course::factory()->published()->create();
        $a1 = $this->link();
        $a2 = $this->link();
        $b1 = $this->link($otherCourse);
        $mine = $this->enroll();
        $mineOther = $this->enroll(course: $otherCourse);
        $classmate = $this->enroll(User::factory()->create());
        $this->link(); // sau mốc của cả ba
        $emptyCourse = Course::factory()->published()->create();
        $empty = $this->enroll(course: $emptyCourse);
        Document::query()->whereKey($empty->progressScopeLink->document_id)->first()->delete();
        $this->complete($mine, $a1);
        $this->complete($mineOther, $b1);
        $this->complete($classmate, $a1);
        $this->complete($classmate, $a2);

        $enrollments = Enrollment::query()->whereKey([$mine->id, $mineOther->id, $classmate->id, $empty->id])->get();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $batch = $this->calculator->forEnrollments($enrollments);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(1, $queries, 'một truy vấn cho cả lô');
        $this->assertSame([
            $mine->id => ['completed_count' => 1, 'total_count' => 2, 'percent' => 50],
            $mineOther->id => ['completed_count' => 1, 'total_count' => 1, 'percent' => 100],
            $classmate->id => ['completed_count' => 2, 'total_count' => 2, 'percent' => 100],
            $empty->id => ['completed_count' => 0, 'total_count' => 0, 'percent' => null],
        ], $batch);
        foreach ($enrollments as $enrollment) {
            $this->assertSame($batch[$enrollment->id], $this->calculator->forEnrollment($enrollment));
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame([], $this->calculator->forEnrollments(collect()));
        $this->assertSame(0, count(DB::getQueryLog()), 'lô rỗng không truy vấn');
        DB::disableQueryLog();
    }

    // ---------- API sinh viên ----------

    public function test_student_apis_return_the_same_progress_block(): void
    {
        $first = $this->link();
        $this->link();
        $enrollment = $this->enroll();
        $this->complete($enrollment, $first);
        $expected = ['completed_count' => 1, 'total_count' => 2, 'percent' => 50];

        $this->as($this->student)->getJson('/api/student/my-courses')->assertOk()
            ->assertJsonPath('data.0.progress', $expected)
            ->assertJsonPath('data.0.id', $enrollment->id);
        $this->as($this->student)->getJson("/api/student/courses/{$this->course->id}")->assertOk()
            ->assertJsonPath('data.enrollment.progress', $expected);
        $catalog = collect($this->as($this->student)->getJson('/api/student/courses')->assertOk()->json('data'));
        $this->assertSame($expected, $catalog->firstWhere('id', $this->course->id)['enrollment']['progress']);
        $this->as($this->student)->postJson("/api/student/courses/{$this->course->id}/enroll")->assertOk()
            ->assertJsonPath('data.progress', $expected);
    }

    public function test_new_enrollment_response_includes_progress(): void
    {
        $this->link();
        $this->link();

        $this->as($this->student)->postJson("/api/student/courses/{$this->course->id}/enroll")->assertCreated()
            ->assertJsonPath('data.progress', ['completed_count' => 0, 'total_count' => 2, 'percent' => 0]);
    }

    public function test_catalog_course_without_own_enrollment_has_no_progress(): void
    {
        $this->link();
        $this->enroll(User::factory()->create()); // người khác đăng ký – không lộ tiến độ

        $this->as($this->student)->getJson("/api/student/courses/{$this->course->id}")->assertOk()
            ->assertJsonPath('data.enrollment', null);
        $this->assertStringNotContainsString('progress', $this->as($this->student)->getJson('/api/student/courses')->getContent());
    }

    public function test_my_courses_query_count_does_not_grow_with_enrollments(): void
    {
        $countQueries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->as($this->student)->getJson('/api/student/my-courses')->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $this->enroll();
        $withOne = $countQueries();
        foreach (range(1, 4) as $ignored) {
            $course = Course::factory()->published()->create();
            $this->link($course);
            $this->enroll(course: $course);
        }
        $withFive = $countQueries();

        $this->assertCount(5, $this->as($this->student)->getJson('/api/student/my-courses')->json('data'));
        $this->assertSame($withOne, $withFive, 'không N+1');
    }
}
