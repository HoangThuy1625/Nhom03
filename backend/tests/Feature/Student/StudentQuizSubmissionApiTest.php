<?php

namespace Tests\Feature\Student;

use App\Enums\AttemptType;
use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/**
 * P0.3-1 – POST /api/student/courses/{course}/quizzes/{quiz}/submissions (ERD mục 4.7, 4.7.1; QuizSubmissionService).
 *
 * Chạy trên SQLite :memory: trong transaction của RefreshDatabase. Các nhánh tranh chấp (tra lại token có khóa, lỗi
 * deadlock đã hết lượt thử) được MÔ PHỎNG bằng DB::listen – không chứng minh hành vi khóa/deadlock thật của MySQL.
 */
class StudentQuizSubmissionApiTest extends TestCase
{
    use RefreshDatabase;

    /** Đáp án đúng của 5 câu (theo questions.id tăng dần) trong quiz mặc định */
    private const CORRECT = ['A', 'B', 'C', 'D', 'A'];

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/courses']);
        $this->student = User::factory()->create();
    }

    // ---------- Xác thực, phân quyền, quiz không hợp lệ ----------

    public function test_guest_gets_401_and_admin_gets_403(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();

        $this->postJson($this->url($course, $quiz), $this->payload($quiz))->assertUnauthorized();
        $this->as(User::factory()->admin()->create())->postJson($this->url($course, $quiz), $this->payload($quiz))
            ->assertForbidden()->assertJsonPath('code', 'forbidden');
        $this->assertNothingStored();
    }

    public function test_student_without_enrollment_gets_404(): void
    {
        [$course, $quiz] = $this->attemptableQuiz(enroll: false);

        $this->submit($course, $quiz, $this->payload($quiz))->assertNotFound()
            ->assertJsonPath('message', 'Không tìm thấy quiz của khóa học.');
        $this->assertNothingStored();
    }

    public function test_invalid_quiz_gets_404(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $quiz->delete();

        $this->submit($course, $quiz, $this->payload($quiz))->assertNotFound();
        [$course2, $quiz2] = $this->attemptableQuiz(questionCount: 6, createdQuestions: 5);
        $this->submit($course2, $quiz2, $this->payload($quiz2))->assertNotFound();
        $this->assertNothingStored();
    }

    public function test_route_has_student_middleware_and_throttle(): void
    {
        $route = Route::getRoutes()->getByName('student.courses.quizzes.submissions.store');

        $this->assertNotNull($route);
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame('api/student/courses/{course}/quizzes/{quiz}/submissions', $route->uri());
        foreach (['auth:sanctum', 'role:student', 'throttle:30,1'] as $middleware) {
            $this->assertContains($middleware, $route->gatherMiddleware());
        }
        $this->assertSame('[0-9]+', $route->wheres['course'] ?? null);
        $this->assertSame('[0-9]+', $route->wheres['quiz'] ?? null);
    }

    // ---------- Validation (định dạng – trước khi tra token) ----------

    public function test_token_is_required_and_must_be_a_uuid(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();

        foreach ([null, '', 'not-a-uuid', '12345678-1234-1234-1234-1234567890', 123] as $token) {
            $this->submit($course, $quiz, ['client_attempt_token' => $token] + $this->payload($quiz))
                ->assertUnprocessable()->assertJsonValidationErrors('client_attempt_token');
        }
        $this->assertNothingStored();
    }

    public function test_uppercase_token_is_normalized_and_matches_lowercase_retry(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $token = (string) Str::uuid();
        $payload = $this->payload($quiz, token: '  '.strtoupper($token).' ');

        $this->submit($course, $quiz, $payload)->assertCreated();
        $this->assertSame(strtolower($token), Submission::query()->value('client_attempt_token'));

        $this->submit($course, $quiz, ['client_attempt_token' => strtolower($token)] + $payload)->assertOk();
        $this->assertSame(1, Submission::count());
    }

    public function test_time_spent_must_be_integer_between_0_and_86400(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();

        foreach ([-1, 86401, '60', 1.5, null] as $time) {
            $this->submit($course, $quiz, $this->payload($quiz, time: $time))
                ->assertUnprocessable()->assertJsonValidationErrors('time_spent_seconds');
        }
        $this->assertNothingStored();

        $this->submit($course, $quiz, $this->payload($quiz, time: 0))->assertCreated()->assertJsonPath('data.time_spent_seconds', 0);
        $this->submit($course, $quiz, $this->payload($quiz, time: 86400))->assertCreated()->assertJsonPath('data.time_spent_seconds', 86400);
    }

    public function test_answers_must_be_a_list_of_5_to_20_items_with_only_allowed_keys(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $answers = $this->payload($quiz)['answers'];

        $cases = [
            'thiếu' => null,
            'rỗng' => [],
            '4 phần tử' => array_slice($answers, 0, 4),
            '21 phần tử' => array_map(fn (int $i) => ['question_id' => $i + 1, 'selected_answer' => null], range(1, 21)),
            'object thay vì list' => ['a' => $answers[0], 'b' => $answers[1], 'c' => $answers[2], 'd' => $answers[3], 'e' => $answers[4]],
        ];
        foreach ($cases as $case => $value) {
            $this->submit($course, $quiz, ['answers' => $value] + $this->payload($quiz))
                ->assertUnprocessable()->assertJsonValidationErrors('answers');
        }

        $id = $answers[0]['question_id'];
        $firstElementCases = [
            'thiếu khóa selected_answer' => ['question_id' => $id],
            "selected_answer 'E'" => ['question_id' => $id, 'selected_answer' => 'E'],
            "selected_answer 'a'" => ['question_id' => $id, 'selected_answer' => 'a'],
            'question_id dạng chuỗi' => ['question_id' => (string) $id, 'selected_answer' => 'A'],
            'question_id = 0' => ['question_id' => 0, 'selected_answer' => 'A'],
            'khóa thừa is_correct' => ['question_id' => $id, 'selected_answer' => 'A', 'is_correct' => true],
            'khóa thừa correct_answer' => ['question_id' => $id, 'selected_answer' => 'A', 'correct_answer' => 'A'],
        ];
        foreach ($firstElementCases as $case => $element) {
            $broken = $answers;
            $broken[0] = $element;
            $errors = $this->submit($course, $quiz, ['answers' => $broken] + $this->payload($quiz))
                ->assertUnprocessable()->json('errors');
            $this->assertNotEmpty(preg_grep('/^answers\.0(\.|$)/', array_keys($errors)), $case);
        }
        $this->assertNothingStored();
    }

    // ---------- Đối chiếu với quiz (request mới – 422) ----------

    public function test_duplicate_outside_and_missing_questions_get_422(): void
    {
        [$course, $quiz] = $this->attemptableQuiz(questionCount: 6);
        $answers = $this->payload($quiz)['answers'];
        $outside = Question::factory()->create();

        $cases = [
            'trùng question_id' => [...array_slice($answers, 0, 5), $answers[0]],
            'câu ngoài quiz' => [...array_slice($answers, 0, 5), ['question_id' => $outside->id, 'selected_answer' => 'A']],
            'thiếu một câu (5/6)' => array_slice($answers, 0, 5),
        ];
        foreach ($cases as $case => $value) {
            $this->submit($course, $quiz, ['answers' => $value] + $this->payload($quiz))
                ->assertUnprocessable()->assertJsonValidationErrors('answers');
        }
        $this->assertNothingStored();
    }

    public function test_client_supplied_score_attempt_type_and_owner_are_ignored(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $other = User::factory()->create();

        $response = $this->submit($course, $quiz, $this->payload($quiz, selected: ['B', 'B', 'B', 'B', 'B']) + [
            'score' => '100.00', 'correct_count' => 5, 'attempt_type' => 'practice', 'user_id' => $other->id,
            'enrollment_id' => 999, 'quiz_id' => 999, 'course_id' => 999, 'is_correct' => true,
        ])->assertCreated();

        $response->assertJsonPath('data.score', '20.00')->assertJsonPath('data.correct_count', 1)
            ->assertJsonPath('data.attempt_type', 'official')->assertJsonPath('data.quiz_id', $quiz->id)
            ->assertJsonPath('data.course_id', $course->id);
        $submission = Submission::query()->sole();
        $this->assertSame($this->student->id, $submission->user_id);
        $this->assertSame(0, Submission::query()->where('user_id', $other->id)->count());
    }

    // ---------- Chấm điểm ----------

    public function test_scoring_all_correct_all_wrong_and_skipped(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();

        $this->submit($course, $quiz, $this->payload($quiz))->assertCreated()
            ->assertJsonPath('data.score', '100.00')->assertJsonPath('data.correct_count', 5)->assertJsonPath('data.question_count', 5);
        $this->submit($course, $quiz, $this->payload($quiz, selected: ['D', 'D', 'D', 'C', 'D']))->assertCreated()
            ->assertJsonPath('data.score', '0.00')->assertJsonPath('data.correct_count', 0);
        $skipped = $this->submit($course, $quiz, $this->payload($quiz, selected: ['A', null, 'C', null, null]))->assertCreated()
            ->assertJsonPath('data.score', '40.00')->assertJsonPath('data.correct_count', 2);

        $this->assertSame([null, false], [$skipped->json('data.answers.1.selected_answer'), $skipped->json('data.answers.1.is_correct')]);
        $this->assertSame(3, Submission::count());
        $this->assertSame(15, SubmissionAnswer::count());
    }

    public function test_score_is_rounded_half_up_and_serialized_with_two_decimals(): void
    {
        [$course, $quiz] = $this->attemptableQuiz(questionCount: 6, correct: ['A', 'A', 'A', 'A', 'A', 'A']);
        $this->submit($course, $quiz, $this->payload($quiz, selected: ['A', 'A', 'A', 'A', 'B', 'B']))->assertCreated()
            ->assertJsonPath('data.score', '66.67')->assertJsonPath('data.correct_count', 4)->assertJsonPath('data.question_count', 6);

        [$course7, $quiz7] = $this->attemptableQuiz(questionCount: 7, correct: array_fill(0, 7, 'A'));
        $response = $this->submit($course7, $quiz7, $this->payload($quiz7, selected: ['A', 'B', 'B', 'B', 'B', 'B', 'B']))->assertCreated();
        $response->assertJsonPath('data.score', '14.29');
        $this->assertIsString($response->json('data.score'));
    }

    // ---------- Loại lượt làm ----------

    public function test_in_progress_is_official_completed_is_practice_and_attempts_are_unlimited(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();

        foreach (range(1, 3) as $attempt) {
            $this->submit($course, $quiz, $this->payload($quiz))->assertCreated()->assertJsonPath('data.attempt_type', 'official');
        }
        Enrollment::query()->where('user_id', $this->student->id)->update(['status' => 'completed', 'completed_at' => now()]);
        $this->submit($course, $quiz, $this->payload($quiz))->assertCreated()->assertJsonPath('data.attempt_type', 'practice');

        $this->assertSame(3, Submission::query()->where('attempt_type', AttemptType::Official->value)->count());
        $this->assertSame(1, Submission::query()->where('attempt_type', AttemptType::Practice->value)->count());
    }

    public function test_enrolled_student_can_submit_to_unpublished_course(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $course->forceFill(['status' => 'draft'])->save();

        $this->submit($course, $quiz, $this->payload($quiz))->assertCreated();
    }

    // ---------- Lưu dữ liệu và snapshot ----------

    public function test_creates_one_submission_with_full_snapshot_in_question_id_order(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $questions = $quiz->questions()->orderBy('id')->get();
        $payload = $this->payload($quiz, selected: ['A', 'C', null, 'D', 'B'], time: 321);
        $payload['answers'] = array_reverse($payload['answers']); // thứ tự gửi không quan trọng

        $response = $this->submit($course, $quiz, $payload)->assertCreated();

        $submission = Submission::query()->sole();
        $enrollment = Enrollment::query()->where('user_id', $this->student->id)->sole();
        // Đáp án đúng A B C D A; chọn A C – D B → đúng câu 1 và 4
        $this->assertSame([$enrollment->id, $quiz->id, 5, 2, '40.00', 321], [
            $submission->enrollment_id, $submission->quiz_id, $submission->question_count_snapshot,
            $submission->correct_count, $submission->score, $submission->time_spent_seconds,
        ]);
        $answers = $submission->answers;
        $this->assertCount(5, $answers);
        foreach ($questions as $index => $question) {
            $answer = $answers[$index];
            $this->assertSame([$question->id, $index + 1, $question->content, $question->explanation, $question->correct_answer], [
                $answer->question_id, $answer->question_position, $answer->question_content_snapshot,
                $answer->explanation_snapshot, $answer->correct_answer_snapshot,
            ]);
            $this->assertSame($question->choices_json, $answer->choices_snapshot);
        }
        $this->assertSame(['A', 'C', null, 'D', 'B'], $answers->pluck('selected_answer')->all());
        $this->assertSame([true, false, false, true, false], $answers->pluck('is_correct')->all());

        $data = $response->json('data');
        $this->assertSame(['id', 'course_id', 'quiz_id', 'attempt_type', 'score', 'correct_count', 'question_count',
            'time_spent_seconds', 'submitted_at', 'answers'], array_keys($data));
        $this->assertSame(['position', 'question_id', 'content', 'choices', 'selected_answer', 'correct_answer',
            'is_correct', 'explanation'], array_keys($data['answers'][0]));
        $this->assertSame($questions->pluck('id')->all(), array_column($data['answers'], 'question_id'));
        foreach (['user_id', 'enrollment_id', 'client_attempt_token', 'quiz_title'] as $hidden) {
            $this->assertStringNotContainsString('"'.$hidden.'"', $response->getContent());
        }
        $this->assertStringNotContainsString($payload['client_attempt_token'], $response->getContent());
    }

    public function test_failure_while_storing_answers_rolls_back_everything(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $created = 0;
        SubmissionAnswer::creating(function () use (&$created) {
            if (++$created === 3) {
                throw new RuntimeException('Lỗi giả lập khi lưu câu trả lời thứ 3');
            }
        });

        $this->submit($course, $quiz, $this->payload($quiz))->assertStatus(500);

        $this->assertNothingStored();
    }

    // ---------- Idempotency ----------

    public function test_same_token_and_payload_returns_201_then_200_with_same_result_and_no_new_rows(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $payload = $this->payload($quiz, selected: ['A', null, 'B', 'D', 'C']);

        $first = $this->submit($course, $quiz, $payload)->assertCreated();
        $payload['answers'] = array_reverse($payload['answers']);
        $second = $this->submit($course, $quiz, $payload)->assertOk();

        $this->assertSame($first->json('data'), $second->json('data'));
        $this->assertSame(1, Submission::count());
        $this->assertSame(5, SubmissionAnswer::count());
    }

    public function test_same_token_with_different_content_or_target_gets_409(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        [$course2, $quiz2] = $this->attemptableQuiz();
        $payload = $this->payload($quiz);
        $this->submit($course, $quiz, $payload)->assertCreated();

        $changedAnswer = $payload;
        $changedAnswer['answers'][2]['selected_answer'] = 'D';
        $skippedAnswer = $payload;
        $skippedAnswer['answers'][2]['selected_answer'] = null;
        $duplicate = $payload;
        $duplicate['answers'][4] = $duplicate['answers'][0];

        $cases = [
            'khác câu trả lời' => [$course, $quiz, $changedAnswer],
            'đổi đáp án thành bỏ qua' => [$course, $quiz, $skippedAnswer],
            'khác thời gian làm' => [$course, $quiz, ['time_spent_seconds' => $payload['time_spent_seconds'] + 1] + $payload],
            'question_id trùng' => [$course, $quiz, $duplicate],
            'thiếu một câu' => [$course, $quiz, ['answers' => array_slice($payload['answers'], 0, 4)] + $payload],
            'khác quiz (cùng khóa học khác)' => [$course2, $quiz2, $payload],
            'khác khóa học trên route' => [$course2, $quiz, $payload],
        ];
        foreach ($cases as $case => [$c, $q, $body]) {
            $response = $this->submit($c, $q, $body);
            if ($case === 'thiếu một câu') {
                $response->assertUnprocessable(); // 4 phần tử bị chặn ở bước định dạng (min:5), trước khi tra token

                continue;
            }
            $response->assertStatus(409)->assertExactJson([
                'message' => 'Mã lượt nộp này đã được dùng cho một bài nộp khác.', 'code' => 'submission_token_conflict',
            ]);
        }
        $this->assertSame(1, Submission::count());
        $this->assertSame(5, SubmissionAnswer::count());
    }

    public function test_replay_uses_stored_snapshot_even_after_quiz_is_removed(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $payload = $this->payload($quiz);
        $first = $this->submit($course, $quiz, $payload)->assertCreated();

        $quiz->delete();
        $quiz->questions()->update(['content' => 'Đã sửa', 'correct_answer' => 'D']);

        $this->submit($course, $quiz, $payload)->assertOk()->assertJson(['data' => $first->json('data')]);
        // Request mới (token khác) thì bị từ chối vì quiz không còn hợp lệ
        $this->submit($course, $quiz, $this->payload($quiz))->assertNotFound();
    }

    public function test_two_users_with_the_same_token_get_separate_submissions(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $classmate = User::factory()->create();
        Enrollment::factory()->for($classmate)->for($course)->create();
        $token = strtolower((string) Str::uuid());

        $mine = $this->submit($course, $quiz, $this->payload($quiz, token: $token))->assertCreated();
        $theirs = $this->as($classmate)->postJson($this->url($course, $quiz), $this->payload($quiz, selected: ['B', 'C', 'D', 'A', 'B'], token: $token))
            ->assertCreated();

        $this->assertNotSame($mine->json('data.id'), $theirs->json('data.id'));
        $this->assertSame('0.00', $theirs->json('data.score'));
        $this->assertSame(1, Submission::query()->where('user_id', $this->student->id)->count());
        $this->assertSame(1, Submission::query()->where('user_id', $classmate->id)->count());
    }

    // ---------- Tranh chấp (mô phỏng trên SQLite) ----------

    public function test_token_committed_by_a_concurrent_request_is_found_by_the_locked_recheck(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $payload = $this->payload($quiz);
        $enrollment = Enrollment::query()->where('user_id', $this->student->id)->sole();
        $this->onTokenLookup(1, function () use ($enrollment, $quiz, $payload) {
            // "Request song song" lưu cùng token ngay sau lần tra đầu tiên (chưa có câu trả lời → nội dung khác)
            Submission::factory()->for($enrollment)->create([
                'user_id' => $enrollment->user_id, 'quiz_id' => $quiz->id, 'client_attempt_token' => $payload['client_attempt_token'],
            ]);
        });

        $this->submit($course, $quiz, $payload)->assertStatus(409)->assertJsonPath('code', 'submission_token_conflict');

        $this->assertSame(1, Submission::count(), 'Không tạo bài nộp thứ hai');
        $this->assertSame(0, SubmissionAnswer::count());
    }

    public function test_exhausted_concurrency_error_without_saved_submission_returns_503_busy(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $this->failEnrollmentLockWithDeadlock();

        $this->submit($course, $quiz, $this->payload($quiz))->assertStatus(503)
            ->assertHeader('Retry-After', '2')
            ->assertExactJson(['message' => 'Hệ thống đang bận xử lý bài nộp, vui lòng gửi lại sau giây lát.', 'code' => 'submission_busy']);
        $this->assertNothingStored();
    }

    public function test_exhausted_concurrency_error_with_saved_submission_is_resolved_as_replay(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        $payload = $this->payload($quiz);
        $enrollment = Enrollment::query()->where('user_id', $this->student->id)->sole();
        $this->onTokenLookup(1, function () use ($enrollment, $quiz, $payload) {
            Submission::factory()->for($enrollment)->create([
                'user_id' => $enrollment->user_id, 'quiz_id' => $quiz->id, 'client_attempt_token' => $payload['client_attempt_token'],
            ]);
        });
        $this->failEnrollmentLockWithDeadlock();

        // Tìm thấy bài đã lưu → không trả 503; nội dung khác bài đã lưu → 409
        $this->submit($course, $quiz, $payload)->assertStatus(409)->assertJsonPath('code', 'submission_token_conflict');
        $this->assertSame(1, Submission::count());
    }

    public function test_non_concurrency_database_errors_are_not_swallowed(): void
    {
        [$course, $quiz] = $this->attemptableQuiz();
        DB::listen(function (QueryExecuted $query) {
            if (str_contains($query->sql, 'from "enrollments" where "enrollments"."id" = ?')) {
                throw new QueryException('sqlite', $query->sql, $query->bindings, new PDOException('disk I/O error'));
            }
        });

        $this->submit($course, $quiz, $this->payload($quiz))->assertStatus(500);
        $this->assertNothingStored();
    }

    // ---------- Hỗ trợ ----------

    /**
     * @param  list<string>|null  $correct  đáp án đúng theo questions.id tăng dần
     * @return array{0: Course, 1: Quiz}
     */
    private function attemptableQuiz(bool $enroll = true, int $questionCount = 5, ?int $createdQuestions = null, ?array $correct = null): array
    {
        $course = Course::factory()->published()->create();
        $quiz = Quiz::factory()->approved()->create(['question_count' => $questionCount]);
        $correct ??= array_pad(self::CORRECT, $createdQuestions ?? $questionCount, 'A');
        foreach (range(0, ($createdQuestions ?? $questionCount) - 1) as $index) {
            Question::factory()->for($quiz)->create(['correct_answer' => $correct[$index], 'explanation' => "Giải thích {$index}"]);
        }
        CourseQuiz::factory()->for($course)->for($quiz)->required()->create();
        if ($enroll) {
            Enrollment::factory()->for($this->student)->for($course)->create();
        }

        return [$course, $quiz];
    }

    /**
     * Payload hợp lệ: mặc định trả lời đúng mọi câu (đáp án đúng đọc từ database chỉ để dựng dữ liệu test).
     *
     * @param  list<?string>|null  $selected
     * @return array{client_attempt_token: string, time_spent_seconds: mixed, answers: list<array{question_id: int, selected_answer: ?string}>}
     */
    private function payload(Quiz $quiz, ?array $selected = null, mixed $time = 120, ?string $token = null): array
    {
        $questions = $quiz->questions()->orderBy('id')->get();

        return [
            'client_attempt_token' => $token ?? strtolower((string) Str::uuid()),
            'time_spent_seconds' => $time,
            'answers' => $questions->values()->map(fn (Question $question, int $index) => [
                'question_id' => $question->id,
                'selected_answer' => $selected === null ? $question->correct_answer : $selected[$index],
            ])->all(),
        ];
    }

    private function submit(Course $course, Quiz $quiz, array $payload): TestResponse
    {
        return $this->as($this->student)->postJson($this->url($course, $quiz), $payload);
    }

    private function url(Course $course, Quiz $quiz): string
    {
        return "/api/student/courses/{$course->id}/quizzes/{$quiz->id}/submissions";
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, Submission::count());
        $this->assertSame(0, SubmissionAnswer::count());
    }

    /**
     * Chạy $callback ngay sau lần tra token thứ $nth (lần 1: tra trước transaction; lần 2: tra lại có khóa trong transaction).
     */
    private function onTokenLookup(int $nth, callable $callback): void
    {
        $seen = 0;
        $done = false;
        DB::listen(function (QueryExecuted $query) use ($nth, $callback, &$seen, &$done) {
            if ($done || ! str_contains($query->sql, 'from "submissions" where "user_id" = ? and "client_attempt_token" = ?')) {
                return;
            }
            if (++$seen === $nth) {
                $done = true;
                $callback();
            }
        });
    }

    /**
     * Mô phỏng MySQL báo deadlock khi khóa dòng enrollments (đã hết lượt thử – trong transaction lồng của RefreshDatabase,
     * Laravel ném DeadlockException ngay, không thử lại).
     */
    private function failEnrollmentLockWithDeadlock(): void
    {
        DB::listen(function (QueryExecuted $query) {
            if (str_contains($query->sql, 'from "enrollments" where "enrollments"."id" = ?')) {
                throw new QueryException('sqlite', $query->sql, $query->bindings, new PDOException('Deadlock found when trying to get lock; try restarting transaction'));
            }
        });
    }
}
