<?php

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\Submission;
use App\Models\User;
use App\Services\Quizzes\PersonalQuizService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * QUIZ-CÁ-NHÂN C2 – quiz cá nhân do AI tạo (/api/student/personal-quizzes). Provider được giả lập bằng Http::fake –
 * KHÔNG gọi mạng, KHÔNG dùng API key thật.
 */
class StudentPersonalQuizApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/student/personal-quizzes';

    private const OPENAI_URL = 'https://api.openai.test/v1/chat/completions';

    private const CONTENT = "Khóa chính xác định duy nhất mỗi dòng.\nKhóa ngoại tham chiếu khóa chính của bảng khác.";

    private User $student;

    private Document $personalDoc;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Document::STORAGE_DISK);
        config([
            'services.openai.api_key' => 'test-key-not-real',
            'services.openai.model' => 'gpt-test-mini',
            'services.openai.base_url' => 'https://api.openai.test/v1',
            'services.openai.timeout' => 30,
        ]);
        Http::preventStrayRequests();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/quizzes']);
        $this->student = User::factory()->create();
        $this->personalDoc = Document::factory()->for($this->student)->create(['title' => 'Ghi chú CSDL', 'content' => self::CONTENT]);
    }

    // ---------- Quyền ----------

    public function test_guest_and_admin_are_rejected(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL, [])->assertUnauthorized();

        $admin = User::factory()->admin()->create();
        $this->as($admin)->getJson(self::URL)->assertForbidden();
        $this->as($admin)->getJson(self::URL.'/sources')->assertForbidden();
        $this->as($admin)->postJson(self::URL, self::input($this->personalDoc->id))->assertForbidden();
        Http::assertNothingSent();
    }

    // ---------- Nguồn ----------

    public function test_sources_lists_only_usable_own_documents_and_enrolled_materials(): void
    {
        $other = User::factory()->create();
        Document::factory()->for($other)->create(['content' => self::CONTENT]);
        Document::factory()->for($this->student)->create(['content' => null, 'title' => 'Chưa trích xuất']);
        Document::factory()->for($this->student)->create(['content' => '', 'title' => 'Rỗng']);
        $deleted = Document::factory()->for($this->student)->create(['content' => self::CONTENT]);
        $deleted->delete();

        [$course, $material] = $this->enrolledMaterial();
        // Học liệu không có văn bản, học liệu đã ngừng trước khi ghi danh, khóa học chưa ghi danh → không xuất hiện
        $noText = CourseDocument::factory()->for($course)->create();
        CourseDocument::factory()->for($course)->retired(at: now()->subDay())->create();
        $this->enrolledMaterial(enroll: false);

        $response = $this->as($this->student)->getJson(self::URL.'/sources')->assertOk();

        $this->assertSame([
            ['document_id' => $this->personalDoc->id, 'title' => 'Ghi chú CSDL', 'kind' => 'personal', 'course' => null],
            ['document_id' => $material->document_id, 'title' => 'Chương 1 – Khóa', 'kind' => 'course',
                'course' => ['id' => $course->id, 'title' => $course->title]],
        ], $response->json('data'));
        $this->assertNotContains($noText->document_id, array_column($response->json('data'), 'document_id'));
        $this->assertStringNotContainsString('Khóa ngoại tham chiếu', $response->getContent(), 'Không trả nội dung tài liệu');
    }

    // ---------- Tạo quiz ----------

    public function test_student_generates_personal_quiz_from_own_document(): void
    {
        $this->fakeAi(self::quizPayload(5));

        $response = $this->generate(self::input($this->personalDoc->id, 5))->assertCreated()
            ->assertJsonPath('data.title', 'Quiz khóa chính')
            ->assertJsonPath('data.question_count', 5)
            ->assertJsonPath('data.source.document_id', $this->personalDoc->id)
            ->assertJsonPath('data.source.title', 'Ghi chú CSDL')
            ->assertJsonPath('data.ai_model', 'gpt-test-mini-2026')
            ->assertJsonPath('data.stats.attempts', 0)
            ->assertJsonMissingPath('data.questions')
            ->assertJsonMissingPath('data.created_by');
        $this->assertStringNotContainsString('test-key-not-real', $response->getContent());

        $quiz = Quiz::sole();
        $this->assertSame(
            ['personal', $this->student->id, null, true, 5, $this->personalDoc->id],
            [$quiz->scope->value, $quiz->created_by, $quiz->review_status, $quiz->generated_by_ai, $quiz->question_count, $quiz->document_id],
        );
        $this->assertSame(5, Question::query()->where('quiz_id', $quiz->id)->count());
        $this->assertNull($quiz->courseQuiz, 'Không gắn vào khóa học');

        $prompt = $this->sentUserPrompt();
        $this->assertStringContainsString('đúng 5 câu hỏi', $prompt);
        $this->assertStringContainsString('Khóa ngoại tham chiếu', $prompt);
        $this->assertSame(PersonalQuizService::DAILY_GENERATION_LIMIT - 1, PersonalQuizService::remainingGenerations($this->student));
    }

    public function test_student_generates_quiz_from_enrolled_course_material(): void
    {
        [$course, $material] = $this->enrolledMaterial();
        $this->fakeAi(self::quizPayload(6));

        $this->generate(self::input($material->document_id, 6, $course->id))->assertCreated()
            ->assertJsonPath('data.question_count', 6)
            ->assertJsonPath('data.source.title', 'Chương 1 – Khóa');

        $quiz = Quiz::sole();
        $this->assertSame(['personal', $this->student->id, $material->document_id], [$quiz->scope->value, $quiz->created_by, $quiz->document_id]);
        $this->assertSame(0, CourseQuiz::count(), 'Quiz cá nhân không gắn khóa học');
    }

    #[DataProvider('invalidSources')]
    public function test_invalid_source_is_rejected_without_calling_ai(string $case): void
    {
        [$course, $material] = $this->enrolledMaterial();
        [$otherCourse, $otherMaterial] = $this->enrolledMaterial(enroll: false);
        $input = match ($case) {
            'other_student_document' => self::input(Document::factory()->create(['content' => self::CONTENT])->id),
            'course_material_without_course_id' => self::input($material->document_id),
            'personal_document_with_course_id' => self::input($this->personalDoc->id, 5, $course->id),
            'not_enrolled_course' => self::input($otherMaterial->document_id, 5, $otherCourse->id),
            'material_of_another_course' => self::input($otherMaterial->document_id, 5, $course->id),
            'no_content' => self::input(Document::factory()->for($this->student)->create(['content' => null])->id),
            'deleted_document' => self::input(tap($this->personalDoc)->delete()->id),
            'missing_document' => self::input(999999),
        };

        $this->generate($input)->assertUnprocessable()->assertJsonValidationErrors('document_id');
        $this->assertSame(0, Quiz::count());
        Http::assertNothingSent();
        $this->assertSame(PersonalQuizService::DAILY_GENERATION_LIMIT, PersonalQuizService::remainingGenerations($this->student), 'Không tốn lượt');
    }

    public static function invalidSources(): array
    {
        $cases = ['other_student_document', 'course_material_without_course_id', 'personal_document_with_course_id',
            'not_enrolled_course', 'material_of_another_course', 'no_content', 'deleted_document', 'missing_document'];

        return array_combine($cases, array_map(fn (string $case) => [$case], $cases));
    }

    #[DataProvider('invalidInputs')]
    public function test_input_is_validated(array $input, string $field): void
    {
        $this->generate(array_merge(self::input($this->personalDoc->id), $input))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        Http::assertNothingSent();
    }

    public static function invalidInputs(): array
    {
        return [
            'thiếu document_id' => [['document_id' => null], 'document_id'],
            'question_count < 5' => [['question_count' => 4], 'question_count'],
            'question_count > 20' => [['question_count' => 21], 'question_count'],
            'course_id không phải số' => [['course_id' => 'abc'], 'course_id'],
        ];
    }

    public function test_invalid_ai_output_saves_nothing(): void
    {
        $this->fakeAi(self::quizPayload(5, function (array $payload) {
            $payload['questions'][2]['correct_answer'] = 'E';

            return $payload;
        }));

        $this->generate(self::input($this->personalDoc->id))->assertStatus(502)->assertJsonPath('code', 'ai_invalid_output');
        $this->assertSame(0, Quiz::count());
        $this->assertSame(0, Question::count());
    }

    #[DataProvider('providerFailures')]
    public function test_provider_failures_are_mapped(?int $status, int $expected, string $code): void
    {
        if ($status === null) {
            Http::fake([self::OPENAI_URL => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);
        } else {
            $this->fakeAi(self::quizPayload(5), $status);
        }

        $this->generate(self::input($this->personalDoc->id))->assertStatus($expected)->assertJsonPath('code', $code);
        $this->assertSame(0, Quiz::count());
    }

    public static function providerFailures(): array
    {
        return [
            'quota 429' => [429, 503, 'ai_provider_busy'],
            'overloaded 503' => [503, 503, 'ai_provider_busy'],
            'bad key 401' => [401, 502, 'ai_provider_error'],
            'timeout' => [null, 504, 'ai_timeout'],
        ];
    }

    public function test_daily_limit_blocks_before_calling_ai(): void
    {
        $key = PersonalQuizService::rateLimitKey($this->student);
        foreach (range(1, PersonalQuizService::DAILY_GENERATION_LIMIT) as $i) {
            RateLimiter::hit($key, 86400);
        }

        $this->generate(self::input($this->personalDoc->id))->assertStatus(429)->assertJsonPath('code', 'personal_quiz_daily_limit');
        Http::assertNothingSent();
    }

    public function test_saved_quiz_limit_blocks_generation(): void
    {
        Quiz::factory()->count(PersonalQuizService::MAX_PER_USER)->create(['document_id' => $this->personalDoc->id]);

        $this->generate(self::input($this->personalDoc->id))->assertStatus(422)->assertJsonPath('code', 'personal_quiz_limit_reached');
        Http::assertNothingSent();
    }

    public function test_concurrent_generation_is_rejected(): void
    {
        $lock = Cache::lock('personal-quiz-generate:'.$this->student->id, 60);
        $this->assertTrue($lock->get());

        $this->generate(self::input($this->personalDoc->id))->assertStatus(409)->assertJsonPath('code', 'personal_quiz_generation_in_progress');
        Http::assertNothingSent();
        $lock->release();
    }

    // ---------- Danh sách, đề, xóa ----------

    public function test_index_lists_only_own_personal_quizzes_with_stats_and_meta(): void
    {
        $quiz = $this->personalQuiz();
        $this->personalQuiz(User::factory()->create());
        Quiz::factory()->approved()->create();
        $this->postSubmission($quiz, ['A', 'B', 'C', 'D', 'B'])->assertCreated(); // 4/5 = 80
        $this->postSubmission($quiz, ['B', 'B', 'B', 'B', 'B'])->assertCreated(); // 1/5 = 20

        $this->as($this->student)->getJson(self::URL)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $quiz->id)
            ->assertJsonPath('data.0.stats.attempts', 2)
            ->assertJsonPath('data.0.stats.best_score', 80)
            ->assertJsonPath('data.0.stats.last_score', 20)
            ->assertJsonPath('meta.max_quizzes', PersonalQuizService::MAX_PER_USER)
            ->assertJsonPath('meta.daily_limit', PersonalQuizService::DAILY_GENERATION_LIMIT)
            ->assertJsonPath('meta.remaining_generations', PersonalQuizService::DAILY_GENERATION_LIMIT);
    }

    public function test_show_returns_questions_without_answers_and_hides_other_quizzes(): void
    {
        $quiz = $this->personalQuiz();

        $response = $this->as($this->student)->getJson(self::URL."/{$quiz->id}")->assertOk()
            ->assertJsonCount(5, 'data.questions')
            ->assertJsonPath('data.questions.0.position', 1)
            ->assertJsonPath('data.questions.0.choices.0.key', 'A');
        $this->assertStringNotContainsString('correct_answer', $response->getContent());
        $this->assertStringNotContainsString('explanation', $response->getContent());

        $foreign = $this->personalQuiz(User::factory()->create());
        $courseQuiz = Quiz::factory()->approved()->create();
        foreach ([$foreign->id, $courseQuiz->id, 999999, 'abc'] as $id) {
            $this->as($this->student)->getJson(self::URL."/{$id}")->assertNotFound();
        }
    }

    public function test_delete_soft_deletes_own_quiz_and_keeps_submissions(): void
    {
        $quiz = $this->personalQuiz();
        $this->postSubmission($quiz)->assertCreated();
        $foreign = $this->personalQuiz(User::factory()->create());

        $this->as($this->student)->deleteJson(self::URL."/{$foreign->id}")->assertNotFound();
        $this->as($this->student)->deleteJson(self::URL."/{$quiz->id}")->assertNoContent();

        $this->assertSoftDeleted($quiz);
        $this->assertNotSoftDeleted($foreign);
        $this->assertSame(1, Submission::count(), 'Giữ lịch sử bài làm');
        $this->as($this->student)->getJson(self::URL."/{$quiz->id}")->assertNotFound();
        $this->as($this->student)->getJson(self::URL)->assertOk()->assertJsonCount(0, 'data');
    }

    // ---------- Nộp bài ----------

    public function test_submit_grades_on_server_as_practice_without_enrollment(): void
    {
        $quiz = $this->personalQuiz();
        $payload = $this->payload($quiz, ['A', 'B', 'C', null, 'A']);

        $this->as($this->student)->postJson(self::URL."/{$quiz->id}/submissions", $payload)->assertCreated()
            ->assertJsonPath('data.attempt_type', 'practice')
            ->assertJsonPath('data.score', '80.00')
            ->assertJsonPath('data.correct_count', 4)
            ->assertJsonPath('data.question_count', 5)
            ->assertJsonPath('data.answers.3.selected_answer', null)
            ->assertJsonPath('data.answers.3.correct_answer', 'D')
            ->assertJsonPath('data.answers.3.is_correct', false)
            ->assertJsonPath('data.answers.0.explanation', 'Giải thích 0')
            ->assertJsonMissingPath('data.enrollment_id')
            ->assertJsonMissingPath('data.client_attempt_token');

        $submission = Submission::sole();
        $this->assertSame([null, 'practice', $this->student->id], [$submission->enrollment_id, $submission->attempt_type->value, $submission->user_id]);

        // Gửi lại cùng token và nội dung → 200, không tạo thêm; khác nội dung → 409
        $this->as($this->student)->postJson(self::URL."/{$quiz->id}/submissions", $payload)->assertOk()
            ->assertJsonPath('data.id', $submission->id);
        $changed = $payload;
        $changed['answers'][0]['selected_answer'] = 'D';
        $this->as($this->student)->postJson(self::URL."/{$quiz->id}/submissions", $changed)
            ->assertStatus(409)->assertJsonPath('code', 'submission_token_conflict');
        $this->assertSame(1, Submission::count());
    }

    public function test_submit_rejects_incomplete_answers_and_foreign_quiz(): void
    {
        $quiz = $this->personalQuiz();
        $payload = $this->payload($quiz);
        $payload['answers'][4]['question_id'] = $payload['answers'][0]['question_id'];
        $this->as($this->student)->postJson(self::URL."/{$quiz->id}/submissions", $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('answers');

        $foreign = $this->personalQuiz(User::factory()->create());
        $this->as($this->student)->postJson(self::URL."/{$foreign->id}/submissions", $this->payload($foreign))->assertNotFound();

        $admin = User::factory()->admin()->create();
        $this->as($admin)->postJson(self::URL."/{$quiz->id}/submissions", $this->payload($quiz))->assertForbidden();
        $this->assertSame(0, Submission::count());
    }

    public function test_personal_token_reused_on_course_quiz_endpoint_is_a_conflict_not_an_error(): void
    {
        $quiz = $this->personalQuiz();
        $payload = $this->payload($quiz);
        $this->as($this->student)->postJson(self::URL."/{$quiz->id}/submissions", $payload)->assertCreated();

        $course = Course::factory()->published()->create();
        $courseQuiz = Quiz::factory()->approved()->create();
        foreach (range(1, 5) as $i) {
            Question::factory()->for($courseQuiz)->create();
        }
        CourseQuiz::factory()->for($course)->for($courseQuiz)->required()->create();
        Enrollment::factory()->for($this->student)->for($course)->create();

        $this->as($this->student)->postJson("/api/student/courses/{$course->id}/quizzes/{$courseQuiz->id}/submissions", [
            ...$this->payload($courseQuiz), 'client_attempt_token' => $payload['client_attempt_token'],
        ])->assertStatus(409)->assertJsonPath('code', 'submission_token_conflict');
        $this->assertSame(1, Submission::count());
    }

    public function test_history_and_review_are_limited_to_own_submissions(): void
    {
        $quiz = $this->personalQuiz();
        $first = $this->postSubmission($quiz, ['A', 'A', 'A', 'A', 'A'])->assertCreated()->json('data.id');
        $second = $this->postSubmission($quiz)->assertCreated()->json('data.id');

        $this->as($this->student)->getJson(self::URL."/{$quiz->id}/submissions")->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second)
            ->assertJsonPath('data.0.score', '100.00')
            ->assertJsonMissingPath('data.0.answers');

        $this->as($this->student)->getJson(self::URL."/{$quiz->id}/submissions/{$first}")->assertOk()
            ->assertJsonPath('data.score', '40.00')
            ->assertJsonCount(5, 'data.answers');

        $other = User::factory()->create();
        $this->as($other)->getJson(self::URL."/{$quiz->id}/submissions")->assertNotFound();
        $this->as($other)->getJson(self::URL."/{$quiz->id}/submissions/{$first}")->assertNotFound();
        $otherQuiz = $this->personalQuiz();
        $this->as($this->student)->getJson(self::URL."/{$otherQuiz->id}/submissions/{$first}")->assertNotFound();
    }

    public function test_personal_practice_is_not_counted_as_official_in_analytics(): void
    {
        $quiz = $this->personalQuiz();
        $this->postSubmission($quiz)->assertCreated();

        $this->as($this->student)->getJson('/api/student/analytics')->assertOk()
            ->assertJsonPath('data.quizzes.practice_attempts', 1)
            ->assertJsonPath('data.quizzes.official_attempts', 0)
            ->assertJsonPath('data.quizzes.best_score', null)
            ->assertJsonPath('data.score_history.0.attempt_type', 'practice')
            ->assertJsonPath('data.score_history.0.course', null);
    }

    // ---------- Trợ giúp ----------

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    /**
     * @return array<string, mixed>
     */
    private static function input(int $documentId, int $questionCount = 5, ?int $courseId = null): array
    {
        return ['document_id' => $documentId, 'course_id' => $courseId, 'question_count' => $questionCount];
    }

    private function generate(array $input, ?User $user = null): TestResponse
    {
        return $this->as($user ?? $this->student)->postJson(self::URL, $input);
    }

    /**
     * Khóa học có một học liệu văn bản (đã trích xuất); $enroll → sinh viên đã ghi danh.
     *
     * @return array{Course, CourseDocument}
     */
    private function enrolledMaterial(bool $enroll = true): array
    {
        $course = Course::factory()->published()->create();
        $material = CourseDocument::factory()->for($course)->create(['sort_order' => 1]);
        Document::query()->whereKey($material->document_id)->update(['title' => 'Chương 1 – Khóa', 'content' => self::CONTENT]);
        if ($enroll) {
            Enrollment::factory()->for($this->student)->for($course)->create(['enrolled_at' => now()->subHour()]);
        }

        return [$course, $material];
    }

    /**
     * Quiz cá nhân 5 câu với đáp án đúng A, B, C, D, A (theo questions.id tăng dần).
     */
    private function personalQuiz(?User $owner = null): Quiz
    {
        $owner ??= $this->student;
        $document = $owner->is($this->student) ? $this->personalDoc : Document::factory()->for($owner)->create(['content' => self::CONTENT]);
        $quiz = Quiz::factory()->create(['document_id' => $document->id, 'created_by' => $owner->id]);
        foreach (['A', 'B', 'C', 'D', 'A'] as $index => $correct) {
            Question::factory()->for($quiz)->create(['correct_answer' => $correct, 'explanation' => "Giải thích {$index}"]);
        }

        return $quiz;
    }

    /**
     * @param  list<?string>|null  $selected  null → trả lời đúng mọi câu
     * @return array<string, mixed>
     */
    private function payload(Quiz $quiz, ?array $selected = null): array
    {
        return [
            'client_attempt_token' => (string) Str::uuid(),
            'time_spent_seconds' => 90,
            'answers' => $quiz->questions()->orderBy('id')->get()->values()->map(fn (Question $question, int $index) => [
                'question_id' => $question->id,
                'selected_answer' => $selected === null ? $question->correct_answer : $selected[$index],
            ])->all(),
        ];
    }

    private function postSubmission(Quiz $quiz, ?array $selected = null): TestResponse
    {
        return $this->as($this->student)->postJson(self::URL."/{$quiz->id}/submissions", $this->payload($quiz, $selected));
    }

    /**
     * @return array<string, mixed>
     */
    private static function quizPayload(int $count, ?callable $mutate = null): array
    {
        $payload = ['title' => 'Quiz khóa chính', 'questions' => array_map(fn (int $n) => [
            'content' => "Câu hỏi số {$n} về khóa chính?",
            'choices' => [
                ['key' => 'A', 'text' => "Đáp án A{$n}"],
                ['key' => 'B', 'text' => "Đáp án B{$n}"],
                ['key' => 'C', 'text' => "Đáp án C{$n}"],
                ['key' => 'D', 'text' => "Đáp án D{$n}"],
            ],
            'correct_answer' => ['A', 'B', 'C', 'D'][$n % 4],
            'explanation' => "Giải thích câu {$n}.",
        ], range(1, $count))];

        return $mutate ? $mutate($payload) : $payload;
    }

    private function fakeAi(array|string $payload, int $status = 200): void
    {
        $content = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_UNICODE);
        Http::fake([self::OPENAI_URL => Http::response($status === 200 ? [
            'model' => 'gpt-test-mini-2026',
            'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $content, 'refusal' => null]]],
        ] : ['error' => ['message' => 'provider error']], $status)]);
    }

    private function sentUserPrompt(): string
    {
        $prompt = '';
        Http::assertSent(function (HttpRequest $request) use (&$prompt) {
            $prompt = (string) ($request->data()['messages'][1]['content'] ?? '');

            return true;
        });

        return $prompt;
    }
}
