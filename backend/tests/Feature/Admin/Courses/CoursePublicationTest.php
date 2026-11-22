<?php

namespace Tests\Feature\Admin\Courses;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\CourseStatusHistory;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\BuildsPublishableCourse;
use Tests\TestCase;

/**
 * P0.2b-2 – công bố / gỡ công bố: đủ 9 điều kiện (ERD_DATABASE_STATUS.md mục 4.2), không có đường bỏ qua,
 * lịch sử trạng thái ghi cùng transaction.
 */
class CoursePublicationTest extends TestCase
{
    use BuildsPublishableCourse, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/admin']);
        $this->admin = User::factory()->admin()->create();
    }

    private function publish(Course $course): TestResponse
    {
        return $this->actingAs($this->admin, 'web')->postJson("/api/admin/courses/{$course->id}/publish");
    }

    public function test_publishable_course_is_published_with_history(): void
    {
        ['course' => $course] = $this->publishableCourse($this->admin);

        $this->publish($course)->assertOk()->assertJsonPath('data.status', 'published');

        $fresh = $course->fresh();
        $this->assertSame(CourseStatus::Published, $fresh->status);
        $this->assertNotNull($fresh->published_at);
        $history = CourseStatusHistory::sole();
        $this->assertSame(CourseStatus::Draft, $history->from_status);
        $this->assertSame(CourseStatus::Published, $history->to_status);
        $this->assertSame($this->admin->id, $history->performed_by);
        $this->assertNull($history->reason);

        $this->actingAs($this->admin, 'web')->getJson("/api/admin/courses/{$course->id}")
            ->assertJsonPath('data.publication.publishable', true)
            ->assertJsonPath('data.publication.failed_conditions', []);
    }

    public function test_empty_course_reports_every_missing_condition(): void
    {
        $course = Course::factory()->create();

        $response = $this->publish($course)->assertUnprocessable()->assertJsonPath('code', 'course_not_publishable');

        $this->assertSame(
            ['completion_requirements_missing', 'no_active_material', 'no_required_quiz'],
            array_column($response->json('failed_conditions'), 'code'),
        );
        $this->assertSame(CourseStatus::Draft, $course->fresh()->status);
        $this->assertSame(0, CourseStatusHistory::count());
    }

    /**
     * Mỗi ca làm hỏng một điều kiện của một khóa học vốn đủ điều kiện; danh sách mã lỗi mong đợi là CHÍNH XÁC
     * (đúng thứ tự kiểm tra, không thừa, không thiếu).
     *
     * @return array<string, array{Closure, list<string>}>
     */
    public static function brokenConditions(): array
    {
        return [
            'tiêu đề rỗng' => [fn (array $c) => $c['course']->forceFill(['title' => '   '])->save(), ['title_invalid']],
            'tiêu đề dài hơn 255 ký tự' => [fn (array $c) => $c['course']->forceFill(['title' => str_repeat('a', 256)])->save(), ['title_invalid']],
            'môn học rỗng' => [fn (array $c) => $c['course']->forceFill(['subject' => ''])->save(), ['subject_invalid']],
            'thiếu điều kiện hoàn thành' => [fn (array $c) => $c['course']->completionRequirement()->delete(), ['completion_requirements_missing']],
            'điều kiện hoàn thành sai miền' => [fn (array $c) => $c['course']->completionRequirement()->update(['video_watch_threshold_percent' => 0]), ['completion_requirements_invalid']],
            // Học liệu duy nhất cũng là nguồn của quiz bắt buộc → hỏng cả điều kiện 5 và 9
            'học liệu duy nhất đã ngừng sử dụng' => [fn (array $c) => self::retire($c['material'], $c['course']->created_by),
                ['no_active_material', 'required_quiz_source_not_in_course']],
            'học liệu duy nhất đã xóa mềm' => [fn (array $c) => $c['material']->document->delete(),
                ['no_active_material', 'required_quiz_source_not_in_course']],
            'không có quiz bắt buộc' => [fn (array $c) => $c['link']->forceFill(['is_required' => false])->save(), ['no_required_quiz']],
            'quiz bắt buộc đang chờ duyệt' => [fn (array $c) => $c['quiz']->forceFill(['review_status' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null])->save(), ['required_quiz_not_approved']],
            'quiz bắt buộc bị từ chối' => [fn (array $c) => $c['quiz']->forceFill(['review_status' => 'rejected', 'review_note' => 'Sai'])->save(), ['required_quiz_not_approved']],
            'quiz bắt buộc đã xóa mềm' => [fn (array $c) => $c['quiz']->delete(), ['required_quiz_not_approved']],
            'quiz bắt buộc là quiz cá nhân' => [fn (array $c) => $c['quiz']->forceFill(['scope' => 'personal', 'review_status' => null, 'reviewed_by' => null, 'reviewed_at' => null])->save(), ['required_quiz_not_approved']],
            'quiz bắt buộc không do AI tạo' => [fn (array $c) => $c['quiz']->forceFill(['generated_by_ai' => false])->save(), ['required_quiz_not_approved']],
            'question_count < 5' => [function (array $c) {
                $c['quiz']->forceFill(['question_count' => 4])->save();
                $c['quiz']->questions()->first()->delete();
            }, ['required_quiz_invalid_questions']],
            'question_count lớn hơn số câu thực tế' => [fn (array $c) => $c['quiz']->forceFill(['question_count' => 6])->save(), ['required_quiz_invalid_questions']],
            'số câu thực tế lớn hơn question_count' => [fn (array $c) => Question::factory()->for($c['quiz'])->create(), ['required_quiz_invalid_questions']],
            'câu hỏi thiếu lựa chọn' => [fn (array $c) => self::updateFirstQuestion($c, ['choices_json' => json_encode([['key' => 'A', 'text' => 'x'], ['key' => 'B', 'text' => 'y']])]), ['required_quiz_invalid_questions']],
            'đáp án ngoài A–D' => [fn (array $c) => self::updateFirstQuestion($c, ['correct_answer' => 'E']), ['required_quiz_invalid_questions']],
            'thiếu giải thích' => [fn (array $c) => self::updateFirstQuestion($c, ['explanation' => '  ']), ['required_quiz_invalid_questions']],
            'nguồn quiz thuộc khóa học khác' => [function (array $c) {
                $foreign = CourseDocument::factory()->create();
                $c['quiz']->forceFill(['document_id' => $foreign->document_id])->save();
            }, ['required_quiz_source_not_in_course']],
            // Khóa học vẫn còn học liệu khác đang dùng → chỉ hỏng điều kiện 9
            'nguồn quiz đã ngừng sử dụng, còn học liệu khác' => [function (array $c) {
                CourseDocument::factory()->for($c['course'])->create();
                self::retire($c['material'], $c['course']->created_by);
            }, ['required_quiz_source_not_in_course']],
            'nguồn quiz đã xóa mềm, còn học liệu khác' => [function (array $c) {
                CourseDocument::factory()->for($c['course'])->create();
                $c['material']->document->delete();
            }, ['required_quiz_source_not_in_course']],
        ];
    }

    #[DataProvider('brokenConditions')]
    public function test_each_unmet_condition_blocks_publication(Closure $break, array $expectedCodes): void
    {
        $context = $this->publishableCourse($this->admin);
        $break($context);

        $this->assertRejectedWith($context, $expectedCodes);
    }

    /**
     * Mỗi biến thể làm hỏng MỘT câu trong quiz 6 câu: 5 câu còn lại hợp lệ nhưng quiz vẫn không đạt
     * (mọi câu phải hợp lệ – không chỉ "≥ 5 câu hợp lệ").
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidQuestionVariants(): array
    {
        $choices = fn (array $pairs) => json_encode(array_map(fn ($key, $text) => ['key' => $key, 'text' => $text], array_keys($pairs), $pairs));

        return [
            'nội dung câu hỏi rỗng' => [['content' => "  \n\t "]],
            'thiếu lựa chọn (3)' => [['choices_json' => $choices(['A' => 'a1', 'B' => 'b1', 'C' => 'c1'])]],
            'thừa lựa chọn (5)' => [['choices_json' => $choices(['A' => 'a1', 'B' => 'b1', 'C' => 'c1', 'D' => 'd1', 'E' => 'e1'])]],
            'key sai thứ tự' => [['choices_json' => $choices(['B' => 'b1', 'A' => 'a1', 'C' => 'c1', 'D' => 'd1'])]],
            'key viết thường' => [['choices_json' => $choices(['a' => 'a1', 'b' => 'b1', 'c' => 'c1', 'd' => 'd1'])]],
            'key ngoài A–D' => [['choices_json' => $choices(['A' => 'a1', 'B' => 'b1', 'C' => 'c1', 'E' => 'e1'])]],
            'choices_json là object thay vì mảng' => [['choices_json' => json_encode(['A' => 'a1', 'B' => 'b1', 'C' => 'c1', 'D' => 'd1'])]],
            'một lựa chọn rỗng' => [['choices_json' => $choices(['A' => 'a1', 'B' => "  \t", 'C' => 'c1', 'D' => 'd1'])]],
            'hai lựa chọn trùng sau chuẩn hóa' => [['choices_json' => $choices(['A' => 'Thủ  đô Hà Nội', 'B' => ' thủ đô HÀ   nội ', 'C' => 'c1', 'D' => 'd1'])]],
            'correct_answer viết thường' => [['correct_answer' => 'a']],
            'correct_answer ngoài A–D' => [['correct_answer' => 'E']],
            'correct_answer rỗng' => [['correct_answer' => '']],
            'explanation rỗng' => [['explanation' => '   ']],
        ];
    }

    #[DataProvider('invalidQuestionVariants')]
    public function test_one_invalid_question_rejects_the_whole_quiz(array $invalidColumns): void
    {
        $context = $this->publishableCourse($this->admin, 6);
        self::updateFirstQuestion($context, $invalidColumns);

        $this->assertRejectedWith($context, ['required_quiz_invalid_questions']);
    }

    public function test_six_question_quiz_with_only_five_valid_is_rejected(): void
    {
        $context = $this->publishableCourse($this->admin, 6);
        self::updateFirstQuestion($context, ['correct_answer' => 'E']);

        $this->assertSame(6, $context['quiz']->questions()->count());
        $this->assertRejectedWith($context, ['required_quiz_invalid_questions']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function publishableQuestionCounts(): array
    {
        return ['5 câu (biên dưới)' => [5], '6 câu đều hợp lệ' => [6], '20 câu (biên trên)' => [20]];
    }

    #[DataProvider('publishableQuestionCounts')]
    public function test_quiz_with_5_to_20_valid_questions_is_published(int $questionCount): void
    {
        ['course' => $course, 'quiz' => $quiz] = $this->publishableCourse($this->admin, $questionCount);

        $this->assertSame($questionCount, $quiz->questions()->count());
        $this->publish($course)->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertSame(CourseStatus::Published, $course->fresh()->status);
    }

    public function test_quiz_with_21_structurally_valid_questions_is_rejected(): void
    {
        // question_count = 21 và đủ 21 câu hợp lệ: chỉ vi phạm cận trên 20. Trên MySQL CHECK còn chặn ghi giá trị 21;
        // ở đây (SQLite, không có CHECK) chứng minh backend TỰ từ chối, không phụ thuộc database.
        $context = $this->publishableCourse($this->admin, 21);

        $this->assertSame(21, $context['quiz']->fresh()->question_count);
        $this->assertSame(21, $context['quiz']->questions()->count());
        $this->assertRejectedWith($context, ['required_quiz_invalid_questions']);
    }

    /**
     * Công bố bị từ chối với ĐÚNG danh sách mã lỗi; lỗi về quiz kèm quiz_id, lỗi khác không có quiz_id;
     * khóa học giữ nguyên draft, không có lịch sử.
     *
     * @param  array{course: Course, quiz: Quiz}  $context
     * @param  list<string>  $expectedCodes
     */
    private function assertRejectedWith(array $context, array $expectedCodes): void
    {
        $response = $this->publish($context['course'])->assertUnprocessable()->assertJsonPath('code', 'course_not_publishable');

        $failed = $response->json('failed_conditions');
        $this->assertSame($expectedCodes, array_column($failed, 'code'));
        foreach ($failed as $failure) {
            if (str_starts_with($failure['code'], 'required_quiz_')) {
                $this->assertSame($context['quiz']->id, $failure['quiz_id'] ?? null, "{$failure['code']} phải kèm quiz_id");
            } else {
                $this->assertArrayNotHasKey('quiz_id', $failure, $failure['code']);
            }
            $this->assertNotSame('', $failure['message']);
        }

        $fresh = $context['course']->fresh();
        $this->assertSame(CourseStatus::Draft, $fresh->status);
        $this->assertNull($fresh->published_at);
        $this->assertSame(0, CourseStatusHistory::count(), 'Không ghi lịch sử khi không công bố được');
    }

    /**
     * Ghi trực tiếp giá trị sai vào câu hỏi đầu tiên (bỏ qua cast để mô phỏng dữ liệu hỏng).
     *
     * @param  array{quiz: Quiz}  $context
     * @param  array<string, mixed>  $columns
     */
    private static function updateFirstQuestion(array $context, array $columns): void
    {
        Question::query()->whereKey($context['quiz']->questions()->orderBy('id')->value('id'))->update($columns);
    }

    private static function retire(CourseDocument $material, int $by): void
    {
        $material->forceFill(['retired_at' => now(), 'retired_by' => $by, 'retired_reason' => 'Lỗi'])->save();
    }

    public function test_optional_unapproved_quiz_does_not_block_and_every_required_quiz_is_checked(): void
    {
        ['course' => $course] = $this->publishableCourse($this->admin);
        // Quiz tùy chọn chưa duyệt không ảnh hưởng điều kiện
        CourseQuiz::factory()->for($course)->for(Quiz::factory()->forCourse())->create();
        // Quiz bắt buộc thứ hai không hợp lệ → chặn
        $second = CourseQuiz::factory()->for($course)->for(Quiz::factory()->forCourse())->required()->create();

        $response = $this->publish($course)->assertUnprocessable();

        $failing = collect($response->json('failed_conditions'))->where('code', 'required_quiz_not_approved');
        $this->assertSame([$second->quiz_id], $failing->pluck('quiz_id')->all());
    }

    public function test_publishing_published_course_returns_409(): void
    {
        $course = Course::factory()->published()->create();

        $this->publish($course)->assertStatus(409)
            ->assertExactJson(['message' => 'Khóa học đã được công bố.', 'code' => 'course_already_published']);
        $this->assertSame(0, CourseStatusHistory::count());
    }

    public function test_unpublish_requires_reason_records_history_and_keeps_enrollments(): void
    {
        ['course' => $course] = $this->publishableCourse($this->admin);
        $this->publish($course)->assertOk();
        $enrollment = Enrollment::factory()->for($course)->create();
        $publishedAt = $course->fresh()->published_at;
        $as = $this->actingAs($this->admin, 'web');

        $as->postJson("/api/admin/courses/{$course->id}/unpublish", [])->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'Vui lòng nhập lý do gỡ công bố.']);
        $as->postJson("/api/admin/courses/{$course->id}/unpublish", ['reason' => '   '])->assertUnprocessable();
        $as->postJson("/api/admin/courses/{$course->id}/unpublish", ['reason' => str_repeat('x', 1001)])->assertUnprocessable();
        $this->assertSame(CourseStatus::Published, $course->fresh()->status);

        // Vẫn được gỡ công bố dù đã có enrollment
        $as->postJson("/api/admin/courses/{$course->id}/unpublish", ['reason' => 'Cập nhật học liệu'])
            ->assertOk()->assertJsonPath('data.status', 'draft');

        $fresh = $course->fresh();
        $this->assertSame(CourseStatus::Draft, $fresh->status);
        $this->assertEquals($publishedAt, $fresh->published_at, 'published_at giữ lần công bố gần nhất');
        $this->assertModelExists($enrollment);
        $last = CourseStatusHistory::query()->latest('id')->first();
        $this->assertSame(CourseStatus::Published, $last->from_status);
        $this->assertSame(CourseStatus::Draft, $last->to_status);
        $this->assertSame('Cập nhật học liệu', $last->reason);
    }

    public function test_unpublishing_draft_returns_409(): void
    {
        $course = Course::factory()->create();

        $this->actingAs($this->admin, 'web')->postJson("/api/admin/courses/{$course->id}/unpublish", ['reason' => 'x'])
            ->assertStatus(409)->assertExactJson(['message' => 'Khóa học chưa được công bố.', 'code' => 'course_not_published']);
        $this->assertSame(0, CourseStatusHistory::count());
    }

    public function test_status_histories_are_listed_in_order(): void
    {
        $this->actingAs($this->admin, 'web')->postJson('/api/admin/courses', ['title' => 'K', 'subject' => 'T'])->assertCreated();
        $course = Course::sole();
        CourseStatusHistory::factory()->for($course)->create(['performed_by' => $this->admin->id, 'from_status' => 'draft', 'to_status' => 'published', 'performed_at' => now()->addMinute()]);
        CourseStatusHistory::factory()->for($course)->create(['performed_by' => $this->admin->id, 'from_status' => 'published', 'to_status' => 'draft', 'reason' => 'Sửa', 'performed_at' => now()->addMinutes(2)]);
        CourseStatusHistory::factory()->create(); // khóa học khác

        $response = $this->actingAs($this->admin, 'web')->getJson("/api/admin/courses/{$course->id}/status-histories")->assertOk();

        $this->assertSame([null, 'draft', 'published'], array_column($response->json('data'), 'from_status'));
        $this->assertSame(['draft', 'published', 'draft'], array_column($response->json('data'), 'to_status'));
        $response->assertJsonPath('data.2.reason', 'Sửa')->assertJsonPath('data.0.performed_by.id', $this->admin->id);
    }

    // ---------- Transaction thất bại: không có lịch sử giả ----------

    public function test_failed_history_write_rolls_back_publication(): void
    {
        ['course' => $course] = $this->publishableCourse($this->admin);
        CourseStatusHistory::creating(function (): void {
            throw new RuntimeException('Giả lập lỗi khi ghi lịch sử');
        });

        $this->publish($course)->assertServerError();

        $fresh = $course->fresh();
        $this->assertSame(CourseStatus::Draft, $fresh->status, 'Cập nhật trạng thái bị hoàn tác cùng lịch sử');
        $this->assertNull($fresh->published_at);
        $this->assertSame(0, CourseStatusHistory::count());
    }

    public function test_failed_status_update_writes_no_history(): void
    {
        $course = Course::factory()->published()->create();
        Course::updating(function (): void {
            throw new RuntimeException('Giả lập lỗi khi cập nhật khóa học');
        });

        $this->actingAs($this->admin, 'web')->postJson("/api/admin/courses/{$course->id}/unpublish", ['reason' => 'x'])->assertServerError();

        $this->assertSame(CourseStatus::Published, $course->fresh()->status);
        $this->assertSame(0, CourseStatusHistory::count());
    }

    public function test_failed_history_write_rolls_back_course_creation(): void
    {
        CourseStatusHistory::creating(function (): void {
            throw new RuntimeException('Giả lập lỗi khi ghi lịch sử');
        });

        $this->actingAs($this->admin, 'web')->postJson('/api/admin/courses', ['title' => 'K', 'subject' => 'T'])->assertServerError();

        $this->assertSame(0, Course::withTrashed()->count(), 'Không có khóa học thiếu lịch sử tạo mới');
        $this->assertSame(0, CourseStatusHistory::count());
    }
}
