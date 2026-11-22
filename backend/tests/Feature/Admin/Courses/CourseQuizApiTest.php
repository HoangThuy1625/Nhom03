<?php

namespace Tests\Feature\Admin\Courses;

use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;
use App\Services\Courses\CoursePublicationChecker;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\BuildsPublishableCourse;
use Tests\TestCase;

/**
 * P0.2b-4 – API quản lý quiz của khóa học (ERD_DATABASE_STATUS.md mục 4.2, 4.2.1, 4.4; F10, C2).
 * Kiểm tra database (liên kết, quiz, câu hỏi, tài liệu, file), không chỉ status code.
 */
class CourseQuizApiTest extends TestCase
{
    use BuildsPublishableCourse, RefreshDatabase;

    private User $admin;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/admin']);
        $this->admin = User::factory()->admin()->create();
        $this->course = Course::factory()->for($this->admin, 'creator')->create();
    }

    // ---------- Trợ giúp ----------

    private function url(Course $course, string $suffix = ''): string
    {
        return "/api/admin/courses/{$course->id}/quizzes{$suffix}";
    }

    private function material(?Course $course = null): CourseDocument
    {
        $link = CourseDocument::factory()->for($course ?? $this->course)->create();
        Storage::disk(Document::STORAGE_DISK)->put($link->document->file_path, 'Nội dung học liệu');

        return $link;
    }

    /**
     * Quiz khóa học do AI tạo, đã duyệt, $count câu hợp lệ, nguồn là $source (chưa gắn vào khóa học nào).
     */
    private function validQuiz(Document $source, int $count = 5): Quiz
    {
        $quiz = Quiz::factory()->approved(source: $source)->create(['question_count' => $count, 'created_by' => $this->admin->id]);
        Question::factory()->count($count)->for($quiz)->create();

        return $quiz;
    }

    /**
     * @return array{material: CourseDocument, quiz: Quiz}
     */
    private function context(int $count = 5): array
    {
        $material = $this->material();

        return ['material' => $material, 'quiz' => $this->validQuiz($material->document, $count)];
    }

    private function attach(Course $course, array $payload): TestResponse
    {
        return $this->actingAs($this->admin, 'web')->postJson($this->url($course), $payload);
    }

    private function patchLink(Course $course, int $quizId, array $payload): TestResponse
    {
        return $this->actingAs($this->admin, 'web')->patchJson($this->url($course, "/{$quizId}"), $payload);
    }

    private function detach(Course $course, int $quizId): TestResponse
    {
        return $this->actingAs($this->admin, 'web')->deleteJson($this->url($course, "/{$quizId}"));
    }

    private function link(Quiz $quiz, ?Course $course = null, bool $required = false, int $sortOrder = 0): CourseQuiz
    {
        return CourseQuiz::factory()->for($course ?? $this->course)->for($quiz)
            ->create(['is_required' => $required, 'sort_order' => $sortOrder]);
    }

    /**
     * Toàn bộ dữ liệu của quiz và câu hỏi – để chứng minh API không sửa nội dung quiz.
     *
     * @return array<string, mixed>
     */
    private function quizSnapshot(Quiz $quiz): array
    {
        $fresh = Quiz::withTrashed()->findOrFail($quiz->id);

        return [
            'quiz' => collect($fresh->getAttributes())->except('updated_at')->all(),
            'questions' => Question::query()->where('quiz_id', $quiz->id)->orderBy('id')->get()
                ->map(fn (Question $q) => collect($q->getAttributes())->except('updated_at')->all())->all(),
        ];
    }

    private function assertNoPrivateData(TestResponse $response): void
    {
        $body = $response->getContent();
        foreach (['correct_answer', 'explanation', 'choices_json', 'file_path', 'user_id', 'course-materials', 'Giải thích đáp án', 'Lựa chọn A'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    // ---------- A. Phân quyền và truy cập ----------

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function endpoints(): array
    {
        return [
            'danh sách' => ['getJson', '', []],
            'gắn quiz' => ['postJson', '', ['quiz_id' => 1]],
            'sửa liên kết' => ['patchJson', '/{quiz}', ['sort_order' => 3]],
            'gỡ liên kết' => ['deleteJson', '/{quiz}', []],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_guest_gets_401_and_student_gets_same_403_for_existing_and_missing_ids(string $method, string $suffix, array $payload): void
    {
        ['quiz' => $quiz] = $this->context();
        $link = $this->link($quiz);
        $student = Enrollment::factory()->for($this->course)->create()->user;
        $before = $link->fresh()->toArray();

        $this->{$method}($this->url($this->course, str_replace('{quiz}', (string) $quiz->id, $suffix)), $payload)->assertUnauthorized();
        foreach ([[$this->course->id, $quiz->id], [999999, 999999]] as [$courseId, $quizId]) {
            $this->actingAs($student, 'web')
                ->{$method}("/api/admin/courses/{$courseId}/quizzes".str_replace('{quiz}', (string) $quizId, $suffix), $payload)
                ->assertForbidden();
        }

        $this->assertSame($before, $link->fresh()->toArray());
        $this->assertSame(1, CourseQuiz::count());
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function quizEndpoints(): array
    {
        return ['sửa liên kết' => ['patchJson', ['sort_order' => 9]], 'gỡ liên kết' => ['deleteJson', []]];
    }

    #[DataProvider('quizEndpoints')]
    public function test_quiz_of_another_course_personal_quiz_or_unknown_id_returns_404(string $method, array $payload): void
    {
        $other = Course::factory()->create();
        $foreignMaterial = $this->material($other);
        $foreign = $this->link($this->validQuiz($foreignMaterial->document), $other);
        $personal = Quiz::factory()->create();
        $before = $foreign->fresh()->toArray();

        foreach ([$foreign->quiz_id, $personal->id, 99999999, '99999999999999999999'] as $quizId) {
            $this->actingAs($this->admin, 'web')->{$method}($this->url($this->course, "/{$quizId}"), $payload)
                ->assertNotFound()->assertJsonPath('message', 'Không tìm thấy quiz trong khóa học.');
        }
        $this->actingAs($this->admin, 'web')->{$method}($this->url($this->course, '/abc'), $payload)->assertNotFound();

        $this->assertSame($before, $foreign->fresh()->toArray(), 'Liên kết của khóa học khác không bị đụng tới');
    }

    public function test_soft_deleted_or_missing_course_returns_404(): void
    {
        $trashed = Course::factory()->create();
        $trashed->delete();

        foreach ([$trashed->id, 999999] as $id) {
            $this->actingAs($this->admin, 'web')->getJson("/api/admin/courses/{$id}/quizzes")
                ->assertNotFound()->assertJsonPath('message', 'Không tìm thấy khóa học.');
            $this->actingAs($this->admin, 'web')->postJson("/api/admin/courses/{$id}/quizzes", ['quiz_id' => 1])->assertNotFound();
        }
    }

    public function test_list_shows_only_this_course_quizzes_ordered_with_source_status_and_no_private_data(): void
    {
        $active = $this->material();
        $retired = $this->material();
        $retired->forceFill(['retired_at' => now(), 'retired_by' => $this->admin->id, 'retired_reason' => 'Lỗi'])->save();
        $foreignDoc = $this->material(Course::factory()->create())->document;
        $personalDoc = Document::factory()->create(['title' => 'Ghi chú riêng của sinh viên']);

        $second = $this->link($this->validQuiz($active->document), required: true, sortOrder: 2);
        $first = $this->link($this->validQuiz($retired->document, 6), sortOrder: 0);
        $notInCourse = $this->link($this->validQuiz($foreignDoc), sortOrder: 1);
        $personalSource = $this->link(Quiz::factory()->approved(source: $personalDoc)->create(), sortOrder: 3);
        $deletedQuiz = $this->validQuiz($active->document);
        $this->link($deletedQuiz, sortOrder: 4);
        $deletedQuiz->delete();
        $this->link($this->validQuiz($this->material(Course::factory()->create())->document), Course::factory()->create()); // khóa học khác

        $response = $this->actingAs($this->admin, 'web')->getJson($this->url($this->course))->assertOk();

        $this->assertSame(
            [$first->quiz_id, $notInCourse->quiz_id, $second->quiz_id, $personalSource->quiz_id, $deletedQuiz->id],
            array_column($response->json('data'), 'id'),
        );
        $response->assertJsonPath('data.0.source.status', 'retired')
            ->assertJsonPath('data.0.question_count', 6)
            ->assertJsonPath('data.0.actual_question_count', 6)
            ->assertJsonPath('data.0.review_status', 'approved')
            ->assertJsonPath('data.0.generated_by_ai', true)
            ->assertJsonPath('data.0.is_required', false)
            ->assertJsonPath('data.1.source.status', 'not_in_course')
            ->assertJsonPath('data.2.source.status', 'active')
            ->assertJsonPath('data.2.source.document_id', $active->document_id)
            ->assertJsonPath('data.2.is_required', true)
            ->assertJsonPath('data.3.source', ['document_id' => null, 'title' => null, 'status' => 'unavailable'])
            ->assertJsonPath('data.4.is_deleted', true);
        $this->assertStringNotContainsString('Ghi chú riêng của sinh viên', $response->getContent());
        $this->assertNoPrivateData($response);
    }

    // ---------- B. Gắn quiz ----------

    public function test_admin_attaches_valid_ai_quiz_creating_only_the_link(): void
    {
        ['quiz' => $quiz] = $this->context();
        $before = $this->quizSnapshot($quiz);
        $other = Course::factory()->create();

        $response = $this->attach($this->course, [
            'quiz_id' => $quiz->id,
            'sort_order' => 3,
            'course_id' => $other->id,
            'scope' => 'personal',
            'document_id' => 1,
            'review_status' => 'pending',
            'created_by' => User::factory()->create()->id,
            'title' => 'Đổi tên',
            'question_count' => 9,
        ])->assertCreated()
            ->assertJsonPath('data.id', $quiz->id)
            ->assertJsonPath('data.course_id', $this->course->id)
            ->assertJsonPath('data.is_required', false)
            ->assertJsonPath('data.sort_order', 3)
            ->assertJsonPath('data.source.status', 'active');
        $this->assertNoPrivateData($response);

        $link = CourseQuiz::sole();
        $this->assertSame([$this->course->id, $quiz->id, false, 3], [$link->course_id, $link->quiz_id, $link->is_required, $link->sort_order]);
        $this->assertSame(1, Quiz::withTrashed()->count(), 'Không tạo quiz mới');
        $this->assertSame($before, $this->quizSnapshot($quiz), 'Không sửa quiz/câu hỏi');
        $this->assertSame(0, $other->courseQuizzes()->count());
    }

    public function test_attach_defaults_to_optional_and_next_sort_order_and_allows_pending_quiz_before_enrollment(): void
    {
        $material = $this->material();
        $this->link($this->validQuiz($material->document), sortOrder: 4);
        $pending = Quiz::factory()->forCourse($material->document)->create();

        $this->attach($this->course, ['quiz_id' => $pending->id])->assertCreated()
            ->assertJsonPath('data.is_required', false)->assertJsonPath('data.sort_order', 5)
            ->assertJsonPath('data.review_status', 'pending');
    }

    public function test_attach_rejects_personal_non_ai_soft_deleted_or_unknown_quiz_with_same_message(): void
    {
        $material = $this->material();
        $personal = Quiz::factory()->create();
        $notAi = $this->validQuiz($material->document);
        $notAi->forceFill(['generated_by_ai' => false])->save();
        $trashed = $this->validQuiz($material->document);
        $trashed->delete();

        foreach ([$personal->id, $notAi->id, $trashed->id, 999999] as $id) {
            $this->attach($this->course, ['quiz_id' => $id])->assertUnprocessable()
                ->assertJsonValidationErrors(['quiz_id' => 'Không tìm thấy quiz khóa học có thể gắn.']);
        }
        foreach ([[], ['quiz_id' => 'abc'], ['quiz_id' => 0], ['quiz_id' => $notAi->id, 'is_required' => 'có'], ['quiz_id' => 1, 'sort_order' => -1]] as $payload) {
            $this->attach($this->course, $payload)->assertUnprocessable();
        }

        $this->assertSame(0, CourseQuiz::count());
    }

    public function test_attach_rejects_quiz_already_linked_to_this_or_another_course(): void
    {
        ['quiz' => $quiz] = $this->context();
        $link = $this->link($quiz);
        $elsewhereMaterial = $this->material(Course::factory()->create());
        $elsewhere = $this->link($this->validQuiz($elsewhereMaterial->document), $elsewhereMaterial->course);
        $before = [$link->fresh()->toArray(), $elsewhere->fresh()->toArray()];

        foreach ([$quiz->id, $elsewhere->quiz_id] as $id) {
            $this->attach($this->course, ['quiz_id' => $id])->assertStatus(409)->assertExactJson([
                'message' => 'Quiz đã được gắn vào một khóa học (mỗi quiz chỉ thuộc một khóa học).',
                'code' => 'course_quiz_already_linked',
            ]);
        }

        $this->assertSame($before, [$link->fresh()->toArray(), $elsewhere->fresh()->toArray()]);
        $this->assertSame(2, CourseQuiz::count());
    }

    public function test_unique_constraint_violation_is_reported_as_already_linked(): void
    {
        // Mô phỏng request song song đã chèn liên kết ngay trước lần ghi này: UNIQUE(quiz_id) chặn → 409, rollback
        ['quiz' => $quiz] = $this->context();
        $other = Course::factory()->create();
        CourseQuiz::creating(function (CourseQuiz $creating) use ($other): void {
            CourseQuiz::withoutEvents(fn () => CourseQuiz::factory()->create(['course_id' => $other->id, 'quiz_id' => $creating->quiz_id]));
        });

        $this->attach($this->course, ['quiz_id' => $quiz->id])->assertStatus(409)->assertJsonPath('code', 'course_quiz_already_linked');

        $this->assertSame(0, CourseQuiz::count(), 'Transaction rollback: không còn dòng nào');
    }

    /**
     * Nguồn học liệu không hợp lệ (mục 4.1 của P0.2b-4).
     *
     * @return array<string, array{Closure}>
     */
    public static function invalidSources(): array
    {
        return [
            'nguồn là tài liệu cá nhân' => [fn (array $c) => $c['quiz']->forceFill(['document_id' => Document::factory()->create()->id])->save()],
            'nguồn đã xóa mềm' => [fn (array $c) => $c['material']->document->delete()],
            'nguồn chưa liên kết với khóa học đích' => [fn (array $c) => $c['quiz']->forceFill(['document_id' => CourseDocument::factory()->create()->document_id])->save()],
            'liên kết nguồn đã ngừng sử dụng' => [fn (array $c) => $c['material']->forceFill(['retired_at' => now(), 'retired_by' => $c['quiz']->created_by, 'retired_reason' => 'Lỗi'])->save()],
            'liên kết nguồn đã bị gỡ' => [fn (array $c) => $c['material']->delete()],
        ];
    }

    public function test_quiz_source_document_cannot_disappear_because_of_foreign_key(): void
    {
        // "Nguồn không tồn tại" không thể xảy ra: quizzes.document_id NOT NULL + FK RESTRICT (SQLite và MySQL)
        ['material' => $material] = $this->context();
        CourseDocument::query()->where('document_id', $material->document_id)->delete();

        $this->expectException(QueryException::class);
        Document::withTrashed()->whereKey($material->document_id)->forceDelete();
    }

    #[DataProvider('invalidSources')]
    public function test_attach_rejects_quiz_with_invalid_source(Closure $break): void
    {
        $context = $this->context();
        $break($context);
        $before = $this->quizSnapshot($context['quiz']);

        foreach ([false, true] as $required) {
            $this->attach($this->course, ['quiz_id' => $context['quiz']->id, 'is_required' => $required])
                ->assertUnprocessable()->assertExactJson([
                    'message' => 'Tài liệu nguồn của quiz không phải học liệu đang sử dụng của khóa học này.',
                    'code' => 'course_quiz_source_invalid',
                ]);
        }

        $this->assertSame(0, CourseQuiz::count());
        $this->assertSame($before, $this->quizSnapshot($context['quiz']));
    }

    public function test_failed_attach_write_leaves_no_link(): void
    {
        ['quiz' => $quiz] = $this->context();
        CourseQuiz::created(function (): void {
            throw new RuntimeException('Giả lập lỗi sau khi ghi liên kết');
        });

        $this->attach($this->course, ['quiz_id' => $quiz->id])->assertServerError();

        $this->assertSame(0, CourseQuiz::count());
    }

    // ---------- C. Đặt quiz bắt buộc ----------

    /**
     * @return array<string, array{int}>
     */
    public static function eligibleQuestionCounts(): array
    {
        return ['5 câu' => [5], '20 câu' => [20]];
    }

    #[DataProvider('eligibleQuestionCounts')]
    public function test_valid_quiz_can_be_attached_as_required_or_switched_to_required(int $count): void
    {
        ['quiz' => $direct] = $this->context($count);
        $this->attach($this->course, ['quiz_id' => $direct->id, 'is_required' => true])->assertCreated()->assertJsonPath('data.is_required', true);

        ['quiz' => $later] = $this->context($count);
        $link = $this->link($later);
        $this->patchLink($this->course, $later->id, ['is_required' => true])->assertOk()->assertJsonPath('data.is_required', true);

        $this->assertTrue($link->fresh()->is_required);
        $this->assertSame(2, $this->course->courseQuizzes()->where('is_required', true)->count());
    }

    /**
     * Mỗi ca làm hỏng MỘT điều kiện quiz bắt buộc của một quiz vốn hợp lệ.
     * [cách làm hỏng, failed_conditions mong đợi khi PATCH false → true, kết quả mong đợi khi POST is_required = true]
     *
     * @return array<string, array{Closure, list<string>, string}>
     */
    public static function ineligibleForRequired(): array
    {
        $unreview = ['review_status' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null];

        return [
            'chưa duyệt (pending)' => [fn (array $c) => $c['quiz']->forceFill($unreview)->save(), ['required_quiz_not_approved'], 'course_quiz_not_eligible_required'],
            'bị từ chối' => [fn (array $c) => $c['quiz']->forceFill(['review_status' => 'rejected', 'review_note' => 'Sai'])->save(), ['required_quiz_not_approved'], 'course_quiz_not_eligible_required'],
            'không do AI tạo' => [fn (array $c) => $c['quiz']->forceFill(['generated_by_ai' => false])->save(), ['required_quiz_not_approved'], 'validation'],
            'quiz đã xóa mềm' => [fn (array $c) => $c['quiz']->delete(), ['required_quiz_not_approved'], 'validation'],
            'nguồn là tài liệu cá nhân' => [fn (array $c) => $c['quiz']->forceFill(['document_id' => Document::factory()->create()->id])->save(), ['required_quiz_source_not_in_course'], 'course_quiz_source_invalid'],
            'nguồn chưa liên kết với khóa học' => [fn (array $c) => $c['quiz']->forceFill(['document_id' => CourseDocument::factory()->create()->document_id])->save(), ['required_quiz_source_not_in_course'], 'course_quiz_source_invalid'],
            'nguồn đã ngừng sử dụng' => [fn (array $c) => $c['material']->forceFill(['retired_at' => now(), 'retired_by' => $c['quiz']->created_by, 'retired_reason' => 'x'])->save(), ['required_quiz_source_not_in_course'], 'course_quiz_source_invalid'],
            'nguồn đã xóa mềm' => [fn (array $c) => $c['material']->document->delete(), ['required_quiz_source_not_in_course'], 'course_quiz_source_invalid'],
            'dưới 5 câu' => [function (array $c) {
                $c['quiz']->forceFill(['question_count' => 4])->save();
                $c['quiz']->questions()->first()->delete();
            }, ['required_quiz_invalid_questions'], 'course_quiz_not_eligible_required'],
            'trên 20 câu (21 câu hợp lệ)' => [function (array $c) {
                Question::factory()->count(16)->for($c['quiz'])->create();
                $c['quiz']->forceFill(['question_count' => 21])->save();
            }, ['required_quiz_invalid_questions'], 'course_quiz_not_eligible_required'],
            'question_count lệch số câu thực tế' => [fn (array $c) => $c['quiz']->forceFill(['question_count' => 6])->save(), ['required_quiz_invalid_questions'], 'course_quiz_not_eligible_required'],
            'chỉ một câu không hợp lệ' => [fn (array $c) => Question::query()->whereKey($c['quiz']->questions()->orderBy('id')->value('id'))->update(['correct_answer' => 'a']), ['required_quiz_invalid_questions'], 'course_quiz_not_eligible_required'],
        ];
    }

    #[DataProvider('ineligibleForRequired')]
    public function test_switching_ineligible_quiz_to_required_is_rejected_without_changes(Closure $break, array $expectedFailures, string $attachOutcome): void
    {
        $context = $this->context();
        $link = $this->link($context['quiz'], sortOrder: 2);
        $break($context);
        $linkBefore = $link->fresh()->toArray();
        $quizBefore = $this->quizSnapshot($context['quiz']);

        $response = $this->patchLink($this->course, $context['quiz']->id, ['is_required' => true, 'sort_order' => 7])
            ->assertUnprocessable()->assertJsonPath('code', 'course_quiz_not_eligible_required');

        $this->assertSame($expectedFailures, array_column($response->json('failed_conditions'), 'code'));
        $this->assertSame([$context['quiz']->id], array_values(array_unique(array_column($response->json('failed_conditions'), 'quiz_id'))));
        $this->assertSame($linkBefore, $link->fresh()->toArray(), 'Không đổi is_required lẫn sort_order khi bị từ chối');
        $this->assertSame($quizBefore, $this->quizSnapshot($context['quiz']));
    }

    #[DataProvider('ineligibleForRequired')]
    public function test_attaching_ineligible_quiz_as_required_is_rejected_without_link(Closure $break, array $expectedFailures, string $attachOutcome): void
    {
        $context = $this->context();
        $break($context);

        $response = $this->attach($this->course, ['quiz_id' => $context['quiz']->id, 'is_required' => true])->assertUnprocessable();

        if ($attachOutcome === 'validation') {
            $response->assertJsonValidationErrors(['quiz_id']);
        } else {
            $response->assertJsonPath('code', $attachOutcome);
            if ($attachOutcome === 'course_quiz_not_eligible_required') {
                $this->assertSame($expectedFailures, array_column($response->json('failed_conditions'), 'code'));
            }
        }
        $this->assertSame(0, CourseQuiz::count());
    }

    // ---------- D. Cập nhật và gỡ liên kết ----------

    public function test_sort_order_update_changes_nothing_else_and_quiz_content_cannot_be_patched(): void
    {
        ['quiz' => $quiz] = $this->context();
        $link = $this->link($quiz, required: true, sortOrder: 1);
        $quizBefore = $this->quizSnapshot($quiz);
        $payload = ['title' => 'Mới', 'document_id' => 1, 'scope' => 'personal', 'review_status' => 'rejected', 'generated_by_ai' => false,
            'created_by' => 1, 'course_id' => 999, 'question_count' => 9, 'questions' => [['content' => 'x']]];

        $this->patchLink($this->course, $quiz->id, $payload)->assertUnprocessable()->assertJsonValidationErrors(['is_required', 'sort_order']);
        $this->patchLink($this->course, $quiz->id, $payload + ['sort_order' => 8])->assertOk()
            ->assertJsonPath('data.sort_order', 8)->assertJsonPath('data.is_required', true)->assertJsonPath('data.title', $quiz->title);

        $fresh = $link->fresh();
        $this->assertSame([$this->course->id, $quiz->id, true, 8], [$fresh->course_id, $fresh->quiz_id, $fresh->is_required, $fresh->sort_order]);
        $this->assertSame($quizBefore, $this->quizSnapshot($quiz));
    }

    public function test_required_can_be_unset_and_detached_in_draft_course_without_enrollment(): void
    {
        ['material' => $material, 'quiz' => $quiz] = $this->context();
        $link = $this->link($quiz, required: true);
        $quizBefore = $this->quizSnapshot($quiz);

        $this->patchLink($this->course, $quiz->id, ['is_required' => false])->assertOk()->assertJsonPath('data.is_required', false);
        $this->patchLink($this->course, $quiz->id, ['is_required' => true])->assertOk();
        $this->detach($this->course, $quiz->id)->assertOk()->assertExactJson(['message' => 'Đã gỡ quiz khỏi khóa học.']);

        $this->assertModelMissing($link);
        $this->assertNotSoftDeleted($quiz);
        $this->assertSame($quizBefore, $this->quizSnapshot($quiz), 'Quiz và câu hỏi giữ nguyên');
        $this->assertNotSoftDeleted($material->document);
        $this->assertModelExists($material);
        Storage::disk(Document::STORAGE_DISK)->assertExists($material->document->file_path);
    }

    public function test_published_course_keeps_at_least_one_required_quiz_and_stays_publishable(): void
    {
        ['course' => $course, 'quiz' => $quiz, 'link' => $link] = $this->publishableCourse($this->admin);
        $this->actingAs($this->admin, 'web')->postJson("/api/admin/courses/{$course->id}/publish")->assertOk();
        $checker = app(CoursePublicationChecker::class);

        foreach ([fn () => $this->patchLink($course, $quiz->id, ['is_required' => false]), fn () => $this->detach($course, $quiz->id)] as $call) {
            $call()->assertUnprocessable()->assertExactJson([
                'message' => 'Không thể bỏ quiz bắt buộc cuối cùng của khóa học đã công bố.',
                'code' => 'course_quiz_last_required',
            ]);
            $this->assertTrue($link->fresh()->is_required);
        }

        // Có quiz bắt buộc thứ hai hợp lệ → được bỏ quiz đầu; khóa học vẫn đủ điều kiện công bố
        $second = $this->validQuiz($course->courseDocuments()->first()->document);
        $this->attach($course, ['quiz_id' => $second->id, 'is_required' => true])->assertCreated();
        $this->patchLink($course, $quiz->id, ['is_required' => false])->assertOk();
        $this->detach($course, $quiz->id)->assertOk();
        $this->assertSame([], $checker->failures($course->fresh()));
        $this->assertTrue($course->fresh()->isPublished());
    }

    public function test_structure_rules_after_first_enrollment(): void
    {
        $material = $this->material();
        $required = $this->link($this->validQuiz($material->document), required: true, sortOrder: 0);
        $optional = $this->link($this->validQuiz($material->document), sortOrder: 1);
        $approved = $this->validQuiz($material->document);
        $pending = Quiz::factory()->forCourse($material->document)->create();
        Enrollment::factory()->for($this->course)->create();
        $locked = ['message' => 'Khóa học đã có sinh viên đăng ký nên không thể thay đổi cấu trúc này.', 'code' => 'course_structure_locked'];

        // Bị khóa: đổi is_required (hai chiều), gỡ quiz bắt buộc, thêm quiz bắt buộc
        $this->patchLink($this->course, $required->quiz_id, ['is_required' => false])->assertUnprocessable()->assertExactJson($locked);
        $this->patchLink($this->course, $optional->quiz_id, ['is_required' => true])->assertUnprocessable()->assertExactJson($locked);
        $this->detach($this->course, $required->quiz_id)->assertUnprocessable()->assertExactJson($locked);
        $this->attach($this->course, ['quiz_id' => $approved->id, 'is_required' => true])->assertUnprocessable()->assertExactJson($locked);
        // Quiz không bắt buộc: thiết kế chưa nêu rõ → chặn, chờ quyết định
        $this->detach($this->course, $optional->quiz_id)->assertUnprocessable()->assertExactJson($locked);
        // Chỉ thêm quiz không bắt buộc ĐÃ DUYỆT (mục 4.2.1)
        $this->attach($this->course, ['quiz_id' => $pending->id])->assertUnprocessable()->assertJsonPath('code', 'course_quiz_requires_approval');

        $this->assertSame([true, false], [$required->fresh()->is_required, $optional->fresh()->is_required]);
        $this->assertSame(2, $this->course->courseQuizzes()->count());

        // Được phép: sắp xếp (kể cả quiz bắt buộc), gửi lại đúng giá trị is_required hiện tại, thêm quiz không bắt buộc đã duyệt
        $this->patchLink($this->course, $required->quiz_id, ['sort_order' => 5, 'is_required' => true])->assertOk()->assertJsonPath('data.sort_order', 5);
        $this->attach($this->course, ['quiz_id' => $approved->id])->assertCreated()->assertJsonPath('data.is_required', false);
        $this->assertSame(3, $this->course->courseQuizzes()->count());
        $this->assertTrue($required->fresh()->is_required);
    }

    public function test_failed_detach_rolls_back(): void
    {
        ['quiz' => $quiz] = $this->context();
        $link = $this->link($quiz);
        CourseQuiz::deleted(function (): void {
            throw new RuntimeException('Giả lập lỗi sau khi xóa liên kết');
        });

        $this->detach($this->course, $quiz->id)->assertServerError();

        $this->assertModelExists($link);
    }
}
