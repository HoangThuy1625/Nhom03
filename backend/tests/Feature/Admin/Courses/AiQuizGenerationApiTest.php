<?php

namespace Tests\Feature\Admin\Courses;

use App\Enums\QuizReviewStatus;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * AI-MVP – AI tạo quiz từ học liệu đã trích xuất (OpenAiQuizGenerator + GeneratedQuizValidator +
 * CourseQuizGenerationService) và luồng admin xem trước / duyệt / từ chối; quiz đã duyệt dùng được bằng luồng làm bài
 * sẵn có của sinh viên. Provider OpenAI được giả lập bằng Http::fake – KHÔNG gọi mạng, KHÔNG dùng API key thật.
 */
class AiQuizGenerationApiTest extends TestCase
{
    use RefreshDatabase;

    private const FAKE_KEY = 'test-key-not-real';

    private const OPENAI_URL = 'https://api.openai.test/v1/chat/completions';

    private User $admin;

    private Course $course;

    private CourseDocument $material;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.openai.api_key' => self::FAKE_KEY,
            'services.openai.model' => 'gpt-test-mini',
            'services.openai.base_url' => 'https://api.openai.test/v1',
            'services.openai.timeout' => 30,
        ]);
        Http::preventStrayRequests();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/admin']);
        $this->admin = User::factory()->admin()->create();
        $this->course = Course::factory()->for($this->admin, 'creator')->create();
        $this->material = CourseDocument::factory()->for($this->course)->create();
        Document::query()->whereKey($this->material->document_id)->update([
            'title' => 'Chương 1 – Cơ sở dữ liệu',
            'content' => "Cơ sở dữ liệu quan hệ lưu dữ liệu trong các bảng.\nKhóa chính xác định duy nhất mỗi dòng.",
        ]);
    }

    // ---------- Trợ giúp ----------

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function url(string $suffix = '', ?Course $course = null): string
    {
        return '/api/admin/courses/'.($course ?? $this->course)->id.'/ai-quizzes'.$suffix;
    }

    private function generate(array $payload = [], ?User $user = null): TestResponse
    {
        return $this->as($user ?? $this->admin)->postJson($this->url(), $payload + [
            'document_id' => $this->material->document_id,
            'question_count' => 5,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function question(int $n, array $overrides = []): array
    {
        return array_merge([
            'content' => "Câu hỏi số {$n} về khóa chính?",
            'choices' => [
                ['key' => 'A', 'text' => "Đáp án A{$n}"],
                ['key' => 'B', 'text' => "Đáp án B{$n}"],
                ['key' => 'C', 'text' => "Đáp án C{$n}"],
                ['key' => 'D', 'text' => "Đáp án D{$n}"],
            ],
            'correct_answer' => ['A', 'B', 'C', 'D'][$n % 4],
            'explanation' => "Giải thích câu {$n} theo học liệu.",
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private static function quizPayload(int $count = 5, ?callable $mutate = null): array
    {
        $payload = ['title' => 'Quiz Cơ sở dữ liệu', 'questions' => array_map(fn (int $n) => self::question($n), range(1, $count))];

        return $mutate ? $mutate($payload) : $payload;
    }

    /** Phản hồi Chat Completions với nội dung là JSON của $payload (hoặc chuỗi thô) */
    private function fakeOpenAi(array|string $payload, int $status = 200): void
    {
        $content = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_UNICODE);
        Http::fake([self::OPENAI_URL => Http::response($status === 200 ? [
            'model' => 'gpt-test-mini-2026',
            'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $content, 'refusal' => null]]],
        ] : ['error' => ['message' => 'Incorrect API key provided: sk-xxxx', 'type' => 'invalid_request_error']], $status)]);
    }

    // ---------- Tạo quiz ----------

    public function test_admin_generates_pending_course_quiz_from_extracted_material(): void
    {
        $this->fakeOpenAi(self::quizPayload(5));
        $this->freezeTime();

        $response = $this->generate()->assertCreated()
            ->assertJsonPath('data.title', 'Quiz Cơ sở dữ liệu')
            ->assertJsonPath('data.review_status', 'pending')
            ->assertJsonPath('data.question_count', 5)
            ->assertJsonPath('data.ai_model', 'gpt-test-mini-2026')
            ->assertJsonPath('data.linked_course_id', null)
            ->assertJsonPath('data.source_title', 'Chương 1 – Cơ sở dữ liệu')
            ->assertJsonCount(5, 'data.questions')
            ->assertJsonPath('data.questions.0.correct_answer', 'B')
            ->assertJsonPath('data.questions.0.choices.3', ['key' => 'D', 'text' => 'Đáp án D1']);
        $this->assertStringNotContainsString(self::FAKE_KEY, $response->getContent());

        $quiz = Quiz::sole();
        $this->assertSame(
            ['course', true, 'pending', $this->admin->id, $this->material->document_id, 5, now()->getTimestamp(), null, null],
            [$quiz->scope->value, $quiz->generated_by_ai, $quiz->review_status->value, $quiz->created_by, $quiz->document_id,
                $quiz->question_count, $quiz->generated_at->getTimestamp(), $quiz->reviewed_by, $quiz->reviewed_at],
        );
        $this->assertSame(5, Question::query()->where('quiz_id', $quiz->id)->count());
        $this->assertSame(0, CourseQuiz::count(), 'Quiz mới chưa được gắn vào khóa học');

        // Yêu cầu gửi tới provider: key từ cấu hình, model, structured output, chỉ văn bản trích xuất
        Http::assertSent(function (HttpRequest $request) {
            $body = $request->data();

            return $request->url() === self::OPENAI_URL
                && $request->hasHeader('Authorization', 'Bearer '.self::FAKE_KEY)
                && $body['model'] === 'gpt-test-mini'
                && $body['response_format']['type'] === 'json_schema'
                && $body['response_format']['json_schema']['strict'] === true
                && str_contains($body['messages'][1]['content'], 'Khóa chính xác định duy nhất mỗi dòng.')
                && str_contains($body['messages'][1]['content'], 'đúng 5 câu hỏi');
        });
    }

    public function test_long_material_is_truncated_before_sending(): void
    {
        Document::query()->whereKey($this->material->document_id)->update(['content' => str_repeat('Dữ liệu ', 10000).'ĐOẠN CUỐI BỊ CẮT']);
        $this->fakeOpenAi(self::quizPayload(5));

        $this->generate()->assertCreated();

        Http::assertSent(fn (HttpRequest $request) => ! str_contains($request->data()['messages'][1]['content'], 'ĐOẠN CUỐI BỊ CẮT')
            && mb_strlen($request->data()['messages'][1]['content']) < 31000);
    }

    public function test_missing_api_key_returns_503_without_calling_provider(): void
    {
        config(['services.openai.api_key' => '']);
        Http::fake();

        $this->generate()->assertStatus(503)->assertJsonPath('code', 'ai_not_configured');

        Http::assertNothingSent();
        $this->assertSame(0, Quiz::count());
    }

    public function test_provider_timeout_returns_504_and_saves_nothing(): void
    {
        Http::fake([self::OPENAI_URL => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);

        $this->generate()->assertStatus(504)->assertJsonPath('code', 'ai_timeout');
        $this->assertSame(0, Quiz::count());
        $this->assertSame(0, Question::count());
    }

    #[DataProvider('providerErrors')]
    public function test_provider_error_returns_502_without_leaking_details(int $status): void
    {
        $this->fakeOpenAi(self::quizPayload(5), $status);

        $response = $this->generate()->assertStatus(502)->assertJsonPath('code', 'ai_provider_error');

        $this->assertStringNotContainsString('sk-', $response->getContent());
        $this->assertStringNotContainsString('Incorrect API key', $response->getContent());
        $this->assertStringNotContainsString(self::FAKE_KEY, $response->getContent());
        $this->assertSame(0, Quiz::count());
    }

    public static function providerErrors(): array
    {
        return ['401' => [401], '500' => [500]];
    }

    #[DataProvider('busyProviderErrors')]
    public function test_provider_busy_returns_503_ai_provider_busy(int $status): void
    {
        $this->fakeOpenAi(self::quizPayload(5), $status);

        $this->generate()->assertStatus(503)->assertJsonPath('code', 'ai_provider_busy');
        $this->assertSame(0, Quiz::count());
    }

    public static function busyProviderErrors(): array
    {
        return ['quota 429' => [429], 'overloaded 503' => [503]];
    }

    #[DataProvider('invalidOutputs')]
    public function test_invalid_ai_output_is_rejected_and_nothing_is_saved(array|string $payload): void
    {
        $this->fakeOpenAi($payload);

        $this->generate()->assertStatus(502)->assertJsonPath('code', 'ai_invalid_output');

        $this->assertSame(0, Quiz::count());
        $this->assertSame(0, Question::count());
    }

    public static function invalidOutputs(): array
    {
        $mutate = fn (callable $change) => self::quizPayload(5, function (array $p) use ($change) {
            $change($p['questions'][2]);

            return $p;
        });

        return [
            'không phải JSON' => ['đây không phải JSON'],
            'thiếu questions' => [['title' => 'X']],
            'chỉ 4 câu' => [self::quizPayload(4)],
            '21 câu' => [self::quizPayload(21)],
            'đáp án đúng E' => [$mutate(function (&$q) {
                $q['correct_answer'] = 'E';
            })],
            'chỉ 3 lựa chọn' => [$mutate(function (&$q) {
                array_pop($q['choices']);
            })],
            'trùng khóa lựa chọn' => [$mutate(function (&$q) {
                $q['choices'][1]['key'] = 'A';
            })],
            'lựa chọn rỗng' => [$mutate(function (&$q) {
                $q['choices'][0]['text'] = '  ';
            })],
            'trùng nội dung lựa chọn' => [$mutate(function (&$q) {
                $q['choices'][1]['text'] = $q['choices'][0]['text'];
            })],
            'giải thích rỗng' => [$mutate(function (&$q) {
                $q['explanation'] = '';
            })],
            'câu hỏi rỗng' => [$mutate(function (&$q) {
                $q['content'] = '';
            })],
            'trùng câu hỏi' => [self::quizPayload(5, function (array $p) {
                $p['questions'][4]['content'] = $p['questions'][0]['content'];

                return $p;
            })],
        ];
    }

    public function test_refused_or_truncated_provider_answer_is_rejected(): void
    {
        $content = json_encode(self::quizPayload(5), JSON_UNESCAPED_UNICODE);
        Http::fake([self::OPENAI_URL => Http::sequence()
            ->push(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => null, 'refusal' => 'Tôi không thể giúp.']]]])
            ->push(['choices' => [['finish_reason' => 'length', 'message' => ['content' => $content, 'refusal' => null]]]])]);

        $this->generate()->assertStatus(502)->assertJsonPath('code', 'ai_invalid_output');
        $this->generate()->assertStatus(502)->assertJsonPath('code', 'ai_invalid_output');
        $this->assertSame(0, Quiz::count());
    }

    public function test_choices_are_normalized_to_a_b_c_d_order(): void
    {
        $this->fakeOpenAi(self::quizPayload(5, function (array $p) {
            $p['questions'][0]['choices'] = array_reverse($p['questions'][0]['choices']);

            return $p;
        }));

        $this->generate()->assertCreated();

        $choices = Question::query()->orderBy('id')->first()->choices_json;
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($choices, 'key'));
        $this->assertSame('Đáp án A1', $choices[0]['text']);
    }

    public function test_material_must_be_an_active_material_of_this_course_with_extracted_text(): void
    {
        Http::fake();
        $otherCourseMaterial = CourseDocument::factory()->for(Course::factory()->create())->create();
        Document::query()->whereKey($otherCourseMaterial->document_id)->update(['content' => 'Nội dung khóa khác']);
        $noText = CourseDocument::factory()->for($this->course)->create();
        $retired = CourseDocument::factory()->for($this->course)->retired()->create();
        Document::query()->whereKey($retired->document_id)->update(['content' => 'Đã ngừng sử dụng']);

        $this->generate(['document_id' => $otherCourseMaterial->document_id])->assertUnprocessable()->assertJsonValidationErrors('document_id');
        $this->generate(['document_id' => $retired->document_id])->assertUnprocessable()->assertJsonValidationErrors('document_id');
        $this->generate(['document_id' => $noText->document_id])->assertUnprocessable()
            ->assertJsonPath('errors.document_id.0', 'Học liệu chưa có nội dung văn bản đã trích xuất. Hãy trích xuất nội dung trước.');
        $this->generate(['question_count' => 4])->assertUnprocessable()->assertJsonValidationErrors('question_count');
        $this->generate(['question_count' => 21])->assertUnprocessable()->assertJsonValidationErrors('question_count');

        Http::assertNothingSent();
        $this->assertSame(0, Quiz::count());
    }

    // ---------- Quyền ----------

    public function test_only_admins_can_generate_list_view_and_review(): void
    {
        Http::fake();
        $student = User::factory()->create();
        $quiz = $this->pendingQuiz();

        $this->app['auth']->forgetGuards();
        $this->postJson($this->url(), ['document_id' => $this->material->document_id, 'question_count' => 5])->assertUnauthorized();
        foreach ([
            ['postJson', '', ['document_id' => $this->material->document_id, 'question_count' => 5]],
            ['getJson', '', []],
            ['getJson', "/{$quiz->id}", []],
            ['postJson', "/{$quiz->id}/approve", []],
            ['postJson', "/{$quiz->id}/reject", ['review_note' => 'x']],
        ] as [$method, $suffix, $body]) {
            $this->as($student)->{$method}($this->url($suffix), $body)->assertForbidden();
        }

        Http::assertNothingSent();
        $this->assertSame(QuizReviewStatus::Pending, $quiz->fresh()->review_status);
        $this->assertSame(1, Quiz::count());
    }

    // ---------- Xem trước, duyệt, từ chối ----------

    public function test_admin_lists_and_previews_quiz_with_answers_and_explanations(): void
    {
        $quiz = $this->pendingQuiz();
        $foreign = Quiz::factory()->forCourse(CourseDocument::factory()->for(Course::factory()->create())->create()->document)
            ->create(['created_by' => $this->admin->id]);

        $this->as($this->admin)->getJson($this->url())->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $quiz->id)->assertJsonMissingPath('data.0.questions');
        $this->as($this->admin)->getJson($this->url("/{$quiz->id}"))->assertOk()
            ->assertJsonCount(5, 'data.questions')
            ->assertJsonStructure(['data' => ['questions' => [['id', 'position', 'content', 'choices', 'correct_answer', 'explanation']]]]);
        $this->as($this->admin)->getJson($this->url("/{$foreign->id}"))->assertNotFound();
    }

    public function test_approve_and_reject_only_pending_quizzes(): void
    {
        $this->freezeTime();
        $approved = $this->pendingQuiz();
        $rejected = $this->pendingQuiz();

        $this->as($this->admin)->postJson($this->url("/{$approved->id}/approve"))->assertOk()->assertJsonPath('data.review_status', 'approved');
        $this->as($this->admin)->postJson($this->url("/{$rejected->id}/reject"), [])->assertUnprocessable()->assertJsonValidationErrors('review_note');
        $this->as($this->admin)->postJson($this->url("/{$rejected->id}/reject"), ['review_note' => '  Câu 3 sai kiến thức  '])->assertOk()
            ->assertJsonPath('data.review_status', 'rejected')->assertJsonPath('data.review_note', 'Câu 3 sai kiến thức');

        $this->as($this->admin)->postJson($this->url("/{$approved->id}/reject"), ['review_note' => 'x'])->assertStatus(409)->assertJsonPath('code', 'course_quiz_not_pending');
        $this->as($this->admin)->postJson($this->url("/{$rejected->id}/approve"))->assertStatus(409)->assertJsonPath('code', 'course_quiz_not_pending');

        $approved->refresh();
        $this->assertSame([QuizReviewStatus::Approved, $this->admin->id, now()->getTimestamp(), null],
            [$approved->review_status, $approved->reviewed_by, $approved->reviewed_at->getTimestamp(), $approved->review_note]);
        $this->assertSame(QuizReviewStatus::Rejected, $rejected->fresh()->review_status);
    }

    // ---------- Tích hợp luồng sinh viên (S5.4) ----------

    public function test_unapproved_ai_quiz_is_not_usable_and_approved_one_works_with_the_student_flow(): void
    {
        $this->fakeOpenAi(self::quizPayload(5));
        $quizId = $this->generate()->assertCreated()->json('data.id');
        // Gắn bằng API sẵn có khi còn pending (khóa học chưa có sinh viên) – vẫn chưa dùng được
        $this->as($this->admin)->postJson("/api/admin/courses/{$this->course->id}/quizzes", ['quiz_id' => $quizId])->assertCreated();
        // Quiz bắt buộc phải đã duyệt
        $this->as($this->admin)->patchJson("/api/admin/courses/{$this->course->id}/quizzes/{$quizId}", ['is_required' => true])
            ->assertUnprocessable()->assertJsonPath('code', 'course_quiz_not_eligible_required');

        $this->course->forceFill(['status' => 'published', 'published_at' => now()])->save();
        $student = User::factory()->create();
        Enrollment::factory()->for($student)->for($this->course)->create();
        $studentQuizUrl = "/api/student/courses/{$this->course->id}/quizzes/{$quizId}";

        $this->as($student)->getJson("/api/student/courses/{$this->course->id}/quizzes")->assertOk()->assertJsonCount(0, 'data');
        $this->as($student)->getJson($studentQuizUrl)->assertNotFound();

        $this->as($this->admin)->postJson($this->url("/{$quizId}/approve"))->assertOk();

        $this->as($student)->getJson("/api/student/courses/{$this->course->id}/quizzes")->assertOk()->assertJsonPath('data.0.id', $quizId);
        $attempt = $this->as($student)->getJson($studentQuizUrl)->assertOk()
            ->assertJsonMissingPath('data.questions.0.correct_answer')->assertJsonMissingPath('data.questions.0.explanation')
            ->json('data');
        $answers = array_map(fn (array $q) => ['question_id' => $q['id'], 'selected_answer' => 'B'], $attempt['questions']);
        $this->as($student)->postJson("{$studentQuizUrl}/submissions", [
            'client_attempt_token' => (string) Str::uuid(),
            'time_spent_seconds' => 60,
            'answers' => $answers,
        ])->assertCreated()
            ->assertJsonPath('data.attempt_type', 'official')
            ->assertJsonPath('data.question_count', 5)
            ->assertJsonPath('data.correct_count', 2) // đáp án đúng: B, C, D, A, B → chọn B đúng câu 1 và 5
            ->assertJsonPath('data.answers.0.explanation', 'Giải thích câu 1 theo học liệu.');
    }

    private function pendingQuiz(): Quiz
    {
        $quiz = Quiz::factory()->forCourse($this->material->document)->create(['question_count' => 5, 'created_by' => $this->admin->id]);
        Question::factory()->count(5)->for($quiz)->create();

        return $quiz;
    }
}
