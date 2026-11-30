<?php

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * P0.3-1 – GET /api/student/courses/{course}/quizzes/{quiz}: đề quiz cho sinh viên (ERD mục 4.7.1; QuizAttemptResolver).
 */
class StudentQuizApiTest extends TestCase
{
    use RefreshDatabase;

    private const NOT_FOUND = 'Không tìm thấy quiz của khóa học.';

    /** Khóa không bao giờ được xuất hiện ở bất kỳ cấp nào của JSON lấy đề */
    private const FORBIDDEN_KEYS = [
        'correct_answer', 'correct_answer_snapshot', 'explanation', 'explanation_snapshot', 'is_correct', 'user_id',
        'enrollment_id', 'client_attempt_token', 'document_id', 'ai_model', 'review_status', 'reviewed_by', 'created_by',
        'choices_json', 'quiz_title', 'attempt_type',
    ];

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/courses']);
        $this->student = User::factory()->create();
    }

    // ---------- Xác thực và phân quyền ----------

    public function test_guest_gets_401(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();

        $this->getJson($this->url($course, $quiz))->assertUnauthorized();
    }

    public function test_admin_gets_403(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();

        $this->as(User::factory()->admin()->create())->getJson($this->url($course, $quiz))
            ->assertForbidden()->assertJsonPath('code', 'forbidden');
    }

    public function test_student_without_enrollment_gets_404(): void
    {
        [$course, $quiz] = $this->attemptableQuiz(enroll: false);

        $this->assertNotFound($this->as($this->student)->getJson($this->url($course, $quiz)));
    }

    public function test_course_where_only_another_student_is_enrolled_gets_404(): void
    {
        $this->attemptableQuiz(); // khóa học của chính sinh viên – không dùng
        [$otherCourse, $otherQuiz] = $this->attemptableQuiz(enroll: false);
        Enrollment::factory()->for($otherCourse)->create(); // sinh viên khác

        $this->assertNotFound($this->as($this->student)->getJson($this->url($otherCourse, $otherQuiz)));
    }

    // ---------- Quiz và khóa học không hợp lệ ----------

    public function test_quiz_linked_to_another_course_gets_404(): void
    {
        [$course] = $this->attemptableQuiz();
        [, $foreignQuiz] = $this->attemptableQuiz(enroll: false);

        $this->assertNotFound($this->as($this->student)->getJson($this->url($course, $foreignQuiz)));
    }

    public function test_quiz_not_linked_to_any_course_gets_404(): void
    {
        [$course] = $this->attemptableQuiz();
        $unlinked = Quiz::factory()->approved()->create();
        Question::factory()->count(5)->for($unlinked)->create();

        $this->assertNotFound($this->as($this->student)->getJson($this->url($course, $unlinked)));
    }

    public function test_pending_and_rejected_quizzes_get_404(): void
    {
        foreach ([Quiz::factory()->forCourse(), Quiz::factory()->rejected()] as $factory) {
            [$course, $quiz] = $this->attemptableQuiz(quizFactory: $factory);

            $this->assertNotFound($this->as($this->student)->getJson($this->url($course, $quiz)));
        }
    }

    public function test_soft_deleted_quiz_gets_404(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $quiz->delete();

        $this->assertNotFound($this->as($this->student)->getJson($this->url($course, $quiz)));
    }

    public function test_unpublished_course_is_404_without_enrollment_but_still_attemptable_when_enrolled(): void
    {
        [$enrolledCourse, $enrolledQuiz] = $this->attemptableQuiz();
        [$otherCourse, $otherQuiz] = $this->attemptableQuiz(enroll: false);
        foreach ([$enrolledCourse, $otherCourse] as $course) {
            $course->forceFill(['status' => 'draft'])->save(); // gỡ công bố
        }

        // Đã đăng ký vẫn làm được quiz hợp lệ của khóa học đã gỡ công bố (ERD mục 4.7, P3-D20)
        $this->as($this->student)->getJson($this->url($enrolledCourse, $enrolledQuiz))->assertOk();
        $this->assertNotFound($this->as($this->student)->getJson($this->url($otherCourse, $otherQuiz)), 'Không tìm thấy khóa học.');
    }

    public function test_soft_deleted_course_gets_404_even_when_enrolled(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $course->delete();

        $this->assertNotFound($this->as($this->student)->getJson($this->url($course, $quiz)), 'Không tìm thấy khóa học.');
    }

    public function test_missing_or_malformed_ids_get_404(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();

        $this->assertNotFound($this->as($this->student)->getJson("/api/student/courses/{$course->id}/quizzes/999999"));
        $this->as($this->student)->getJson("/api/student/courses/{$course->id}/quizzes/0")->assertNotFound();
        $this->as($this->student)->getJson("/api/student/courses/{$course->id}/quizzes/99999999999999999999")->assertNotFound();
        $this->as($this->student)->getJson("/api/student/courses/{$course->id}/quizzes/abc")->assertNotFound();
        $this->as($this->student)->getJson("/api/student/courses/999999/quizzes/{$quiz->id}")->assertNotFound();
    }

    public function test_question_count_outside_5_to_20_gets_404(): void
    {
        foreach ([4, 21] as $count) {
            [$course, $quiz] = $this->attemptableQuiz(questionCount: $count);

            $this->assertNotFound($this->as($this->student)->getJson($this->url($course, $quiz)), self::NOT_FOUND, "{$count} câu");
        }
    }

    public function test_actual_questions_not_matching_question_count_gets_404(): void
    {
        [$course, $quiz] = $this->attemptableQuiz(questionCount: 6, createdQuestions: 5);
        [$course2, $quiz2] = $this->attemptableQuiz(questionCount: 5, createdQuestions: 6);

        $this->assertNotFound($this->as($this->student)->getJson($this->url($course, $quiz)));
        $this->assertNotFound($this->as($this->student)->getJson($this->url($course2, $quiz2)));
    }

    public function test_quiz_with_an_unusable_question_gets_404(): void
    {
        $broken = [
            'thiếu lựa chọn D' => ['choices_json' => [['key' => 'A', 'text' => 'a'], ['key' => 'B', 'text' => 'b'], ['key' => 'C', 'text' => 'c']]],
            'sai thứ tự key' => ['choices_json' => [['key' => 'B', 'text' => 'b'], ['key' => 'A', 'text' => 'a'], ['key' => 'C', 'text' => 'c'], ['key' => 'D', 'text' => 'd']]],
            'text rỗng' => ['choices_json' => [['key' => 'A', 'text' => ' '], ['key' => 'B', 'text' => 'b'], ['key' => 'C', 'text' => 'c'], ['key' => 'D', 'text' => 'd']]],
            'đáp án đúng không phải A–D' => ['correct_answer' => 'a'],
            'thiếu giải thích' => ['explanation' => ''],
            'nội dung rỗng' => ['content' => ''],
        ];
        foreach ($broken as $case => $attributes) {
            [$course, $quiz] = $this->attemptableQuiz();
            $quiz->questions()->orderByDesc('id')->first()->forceFill($attributes)->save();

            $this->assertNotFound($this->as($this->student)->getJson($this->url($course, $quiz)), self::NOT_FOUND, $case);
        }
    }

    // ---------- Nội dung và quyền riêng tư ----------

    public function test_valid_quiz_returns_questions_in_id_order_with_four_choices_and_no_answers(): void
    {
        [$course, $quiz] = $this->attemptableQuiz(questionCount: 5, required: true);
        // Nội dung đặt ngược thứ tự id ("Câu 5?" … "Câu 1?") để chứng minh sắp theo questions.id, không theo nội dung
        $questions = $quiz->questions()->orderBy('id')->get();
        foreach ($questions as $index => $question) {
            $question->forceFill(['content' => 'Câu '.(5 - $index).'?', 'correct_answer' => 'C', 'explanation' => 'GIAI-THICH-'.$index])->save();
        }

        $response = $this->as($this->student)->getJson($this->url($course, $quiz))->assertOk();

        $response->assertJsonPath('data.id', $quiz->id)
            ->assertJsonPath('data.title', $quiz->title)
            ->assertJsonPath('data.question_count', 5)
            ->assertJsonPath('data.is_required', true);
        $this->assertSame(['id', 'title', 'question_count', 'is_required', 'questions'], array_keys($response->json('data')));
        $this->assertSame($questions->pluck('id')->all(), array_column($response->json('data.questions'), 'id'));
        $this->assertSame([1, 2, 3, 4, 5], array_column($response->json('data.questions'), 'position'));
        foreach ($response->json('data.questions') as $index => $item) {
            $this->assertSame(['id', 'position', 'content', 'choices'], array_keys($item));
            $this->assertSame('Câu '.(5 - $index).'?', $item['content']);
            $this->assertSame([
                ['key' => 'A', 'text' => 'Lựa chọn A'], ['key' => 'B', 'text' => 'Lựa chọn B'],
                ['key' => 'C', 'text' => 'Lựa chọn C'], ['key' => 'D', 'text' => 'Lựa chọn D'],
            ], $item['choices']);
        }
        $this->assertNoForbiddenKeys($response->json());
        $this->assertStringNotContainsString('GIAI-THICH-', $response->getContent());
    }

    public function test_optional_quiz_reports_is_required_false(): void
    {
        [$course, $quiz] = $this->attemptableQuiz(required: false);

        $this->as($this->student)->getJson($this->url($course, $quiz))->assertOk()->assertJsonPath('data.is_required', false);
    }

    public function test_reading_quiz_writes_nothing(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $before = [Enrollment::count(), Quiz::count(), Question::count(), CourseQuiz::count()];

        $this->as($this->student)->getJson($this->url($course, $quiz))->assertOk();

        $this->assertSame($before, [Enrollment::count(), Quiz::count(), Question::count(), CourseQuiz::count()]);
        $this->assertDatabaseCount('submissions', 0);
        $this->assertDatabaseCount('submission_answers', 0);
    }

    // ---------- Hỗ trợ ----------

    /**
     * Khóa học đã công bố + quiz khóa học (mặc định approved) liên kết với khóa học + câu hỏi hợp lệ, và (mặc định)
     * enrollment của $this->student.
     *
     * @return array{0: Course, 1: Quiz, 2: CourseQuiz}
     */
    private function attemptableQuiz(
        bool $enroll = true,
        int $questionCount = 5,
        ?int $createdQuestions = null,
        bool $required = false,
        mixed $quizFactory = null,
    ): array {
        $course = Course::factory()->published()->create();
        $quiz = ($quizFactory ?? Quiz::factory()->approved())->create(['question_count' => $questionCount]);
        Question::factory()->count($createdQuestions ?? $questionCount)->for($quiz)->create();
        $link = CourseQuiz::factory()->for($course)->for($quiz)->create(['is_required' => $required]);
        if ($enroll) {
            Enrollment::factory()->for($this->student)->for($course)->create();
        }

        return [$course, $quiz, $link];
    }

    private function url(Course $course, Quiz $quiz): string
    {
        return "/api/student/courses/{$course->id}/quizzes/{$quiz->id}";
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function assertNotFound(TestResponse $response, string $message = self::NOT_FOUND, string $case = ''): void
    {
        $response->assertNotFound();
        $this->assertSame($message, $response->json('message'), $case);
        $this->assertNull($response->json('data'), $case);
    }

    /**
     * Duyệt đệ quy toàn bộ JSON – không có khóa bí mật ở bất kỳ cấp nào.
     *
     * @param  array<mixed>  $data
     */
    private function assertNoForbiddenKeys(array $data, string $path = '$'): void
    {
        foreach ($data as $key => $value) {
            $this->assertNotContains($key, self::FORBIDDEN_KEYS, "Khóa bí mật '{$key}' tại {$path}");
            if (is_array($value)) {
                $this->assertNoForbiddenKeys($value, "{$path}.{$key}");
            }
        }
    }
}
