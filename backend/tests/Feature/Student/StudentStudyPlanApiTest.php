<?php

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\StudyPlan;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use App\Models\User;
use App\Services\Learning\StudyPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ROADMAP-B – lộ trình học cá nhân hóa do AI tạo (/api/student/study-plans). Provider được giả lập bằng Http::fake –
 * KHÔNG gọi mạng, KHÔNG dùng API key thật.
 */
class StudentStudyPlanApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/student/study-plans';

    private const OPENAI_URL = 'https://api.openai.test/v1/chat/completions';

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Document::STORAGE_DISK);
        Carbon::setTestNow(Carbon::parse('2026-12-07 03:00:00', 'UTC'));
        config([
            'services.openai.api_key' => 'test-key-not-real',
            'services.openai.model' => 'gpt-test-mini',
            'services.openai.base_url' => 'https://api.openai.test/v1',
            'services.openai.timeout' => 30,
        ]);
        Http::preventStrayRequests();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/roadmap']);
        $this->student = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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
    private static function input(array $overrides = []): array
    {
        return array_merge([
            'subject' => 'Cơ sở dữ liệu',
            'level' => 'beginner',
            'duration_weeks' => 4,
            'hours_per_week' => 6,
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private static function aiPlan(?callable $mutate = null): array
    {
        $plan = [
            'overview' => 'Lộ trình 4 tuần tập trung vào nền tảng SQL.',
            'stages' => [
                [
                    'title' => 'Nền tảng',
                    'week_start' => 1,
                    'week_end' => 2,
                    'objective' => 'Nắm vững SELECT và WHERE.',
                    'tasks' => [
                        ['title' => 'Đọc chương 1', 'description' => 'Đọc kỹ phần khóa chính.', 'type' => 'study', 'minutes' => 90, 'ref' => ''],
                        ['title' => 'Bài tập JOIN', 'description' => 'Làm 10 câu JOIN.', 'type' => 'practice', 'minutes' => 2000, 'ref' => ''],
                    ],
                ],
                [
                    'title' => 'Ôn tập',
                    'week_start' => 9,
                    'week_end' => 3,
                    'objective' => 'Củng cố.',
                    'tasks' => [
                        ['title' => 'Làm quiz', 'description' => '', 'type' => 'quiz', 'minutes' => 1, 'ref' => ''],
                    ],
                ],
            ],
            'tips' => ['Học đều mỗi ngày.', '   ', 'Ghi chú lỗi sai.'],
        ];

        return $mutate ? $mutate($plan) : $plan;
    }

    private function fakeAi(array|string $payload, int $status = 200): void
    {
        $content = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_UNICODE);
        Http::fake([self::OPENAI_URL => Http::response($status === 200 ? [
            'model' => 'gpt-test-mini-2026',
            'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $content, 'refusal' => null]]],
        ] : ['error' => ['message' => 'provider error']], $status)]);
    }

    private function generate(array $overrides = [], ?User $user = null): TestResponse
    {
        return $this->as($user ?? $this->student)->postJson(self::URL, self::input($overrides));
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

    // ---------- Quyền ----------

    public function test_guest_and_admin_are_rejected(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL, self::input())->assertUnauthorized();

        $admin = User::factory()->admin()->create();
        $this->as($admin)->getJson(self::URL)->assertForbidden();
        $this->as($admin)->postJson(self::URL, self::input())->assertForbidden();
        Http::assertNothingSent();
    }

    // ---------- Tạo lộ trình ----------

    public function test_generates_subject_plan_with_normalized_output(): void
    {
        $this->fakeAi(self::aiPlan());

        $response = $this->generate(['focus' => '  Chuẩn bị thi cuối kỳ  '])->assertCreated();

        $response->assertJsonPath('data.subject', 'Cơ sở dữ liệu')
            ->assertJsonPath('data.level', 'beginner')
            ->assertJsonPath('data.duration_weeks', 4)
            ->assertJsonPath('data.hours_per_week', 6)
            ->assertJsonPath('data.focus', 'Chuẩn bị thi cuối kỳ')
            ->assertJsonPath('data.course', null)
            ->assertJsonPath('data.basis.mode', 'subject')
            ->assertJsonPath('data.progress', ['done' => 0, 'total' => 3, 'percent' => 0])
            ->assertJsonPath('data.stages.0.id', 's1')
            ->assertJsonPath('data.stages.0.tasks.1.id', 's1t2')
            ->assertJsonPath('data.stages.0.tasks.1.minutes', 600)   // kẹp 2000 → 600
            ->assertJsonPath('data.stages.1.week_start', 3)          // 9 → 4 rồi hoán đổi với 3
            ->assertJsonPath('data.stages.1.week_end', 4)
            ->assertJsonPath('data.stages.1.tasks.0.minutes', 5)     // kẹp 1 → 5
            ->assertJsonPath('data.stages.1.tasks.0.ref', null)
            ->assertJsonPath('data.tips', ['Học đều mỗi ngày.', 'Ghi chú lỗi sai.'])
            ->assertJsonPath('data.model', 'gpt-test-mini-2026')
            ->assertJsonMissingPath('data.user_id');

        $this->assertDatabaseCount('study_plans', 1);
        $this->assertSame($this->student->id, StudyPlan::query()->sole()->user_id);

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => $request['response_format']['type'] === 'json_schema'
            && $request['response_format']['json_schema']['strict'] === true
            && $request->hasHeader('Authorization', 'Bearer test-key-not-real'));
        $prompt = $this->sentUserPrompt();
        $this->assertStringContainsString('Cơ sở dữ liệu', $prompt);
        $this->assertStringContainsString('4 tuần', $prompt);
        $this->assertStringContainsString('6 giờ mỗi tuần', $prompt);
        $this->assertStringContainsString('Chuẩn bị thi cuối kỳ', $prompt);
    }

    public function test_course_plan_uses_own_learning_data_and_resolves_references(): void
    {
        $course = Course::factory()->published()->create(['title' => 'Cơ Sở Dữ Liệu', 'description' => 'Khóa học nền tảng.']);
        $doneLink = CourseDocument::factory()->for($course)->create(['sort_order' => 1]);
        $todoLink = CourseDocument::factory()->for($course)->create(['sort_order' => 2]);
        Document::query()->whereKey($doneLink->document_id)->update(['title' => 'Chương 1 – Mô hình quan hệ']);
        Document::query()->whereKey($todoLink->document_id)->update(['title' => 'Chương 2 – SQL nâng cao']);
        $quiz = CourseQuiz::factory()->for($course)->required()->create()->quiz;
        $quiz->forceFill(['title' => 'Quiz cuối khóa'])->save();

        $enrollment = Enrollment::factory()->for($this->student)->for($course)->create(['enrolled_at' => Carbon::parse('2026-11-20')]);
        (new EnrollmentDocumentProgress)->forceFill([
            'enrollment_id' => $enrollment->id, 'document_id' => $doneLink->document_id, 'is_completed' => true,
            'completion_method' => 'student_confirmation', 'completed_at' => now(),
        ])->save();
        $submission = Submission::factory()->create([
            'enrollment_id' => $enrollment->id, 'quiz_id' => $quiz->id, 'score' => '40.00', 'submitted_at' => now()->subDay(),
        ]);
        SubmissionAnswer::factory()->wrong()->for($submission)->create(['question_content_snapshot' => 'Khóa ngoại dùng để làm gì?']);

        // Dữ liệu của sinh viên khác cùng khóa – không được lọt vào prompt
        $other = User::factory()->create();
        $otherEnrollment = Enrollment::factory()->for($other)->for($course)->create();
        $otherSubmission = Submission::factory()->create(['enrollment_id' => $otherEnrollment->id, 'quiz_id' => $quiz->id, 'score' => '10.00']);
        SubmissionAnswer::factory()->wrong()->for($otherSubmission)->create(['question_content_snapshot' => 'Câu hỏi riêng của người khác?']);

        $this->fakeAi(self::aiPlan(function (array $plan) {
            $plan['stages'][0]['tasks'][0]['ref'] = 'm2';
            $plan['stages'][0]['tasks'][1]['ref'] = 'M99';
            $plan['stages'][1]['tasks'][0]['ref'] = 'Q1';

            return $plan;
        }));

        $response = $this->generate(['course_id' => $course->id, 'subject' => 'Cơ Sở Dữ Liệu'])->assertCreated();

        $response->assertJsonPath('data.course', ['id' => $course->id, 'title' => 'Cơ Sở Dữ Liệu'])
            ->assertJsonPath('data.basis.mode', 'course')
            ->assertJsonPath('data.basis.materials_completed', 1)
            ->assertJsonPath('data.basis.materials_total', 2)
            ->assertJsonPath('data.basis.material_percent', 50)
            ->assertJsonPath('data.basis.quizzes.0', ['title' => 'Quiz cuối khóa', 'best_score' => 40, 'attempts' => 1])
            ->assertJsonPath('data.basis.weak_question_count', 1)
            ->assertJsonPath('data.stages.0.tasks.0.ref', [
                'kind' => 'material', 'id' => $todoLink->document_id, 'course_id' => $course->id, 'title' => 'Chương 2 – SQL nâng cao',
            ])
            ->assertJsonPath('data.stages.0.tasks.1.ref', null)
            ->assertJsonPath('data.stages.1.tasks.0.ref.kind', 'quiz')
            ->assertJsonPath('data.stages.1.tasks.0.ref.id', $quiz->id);

        $prompt = $this->sentUserPrompt();
        $this->assertStringContainsString('[M1] Chương 1 – Mô hình quan hệ – tài liệu – đã hoàn thành', $prompt);
        $this->assertStringContainsString('[M2] Chương 2 – SQL nâng cao – tài liệu – chưa hoàn thành', $prompt);
        $this->assertStringContainsString('[Q1] Quiz cuối khóa (bắt buộc) – điểm chính thức cao nhất 40/100, 1 lần làm', $prompt);
        $this->assertStringContainsString('Khóa ngoại dùng để làm gì?', $prompt);
        $this->assertStringNotContainsString('Câu hỏi riêng của người khác?', $prompt);
        $this->assertStringNotContainsString($this->student->email, $prompt);
    }

    public function test_course_not_enrolled_is_rejected_without_ai_call(): void
    {
        $course = Course::factory()->published()->create();
        Enrollment::factory()->for(User::factory())->for($course)->create();

        $this->generate(['course_id' => $course->id])->assertUnprocessable()->assertJsonValidationErrors('course_id');
        $this->generate(['course_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('course_id');
        Http::assertNothingSent();
        $this->assertDatabaseCount('study_plans', 0);
    }

    public function test_validates_input(): void
    {
        $this->as($this->student)->postJson(self::URL, [])->assertUnprocessable()
            ->assertJsonValidationErrors(['subject', 'level', 'duration_weeks', 'hours_per_week']);
        $this->generate(['subject' => ' x ', 'level' => 'expert', 'duration_weeks' => 17, 'hours_per_week' => 0,
            'focus' => str_repeat('a', 501), 'course_id' => 'abc'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['subject', 'level', 'duration_weeks', 'hours_per_week', 'focus', 'course_id']);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{0: array<string, mixed>|string}>
     */
    public static function invalidOutputs(): array
    {
        return [
            'not json' => ['Đây không phải JSON'],
            'no stages' => [self::aiPlan(fn ($p) => ['stages' => []] + $p)],
            'bad task type' => [self::aiPlan(function ($p) {
                $p['stages'][0]['tasks'][0]['type'] = 'party';

                return $p;
            })],
            'string weeks' => [self::aiPlan(function ($p) {
                $p['stages'][0]['week_start'] = '1';

                return $p;
            })],
            'empty title' => [self::aiPlan(function ($p) {
                $p['stages'][0]['tasks'][0]['title'] = '  ';

                return $p;
            })],
            'too many stages' => [self::aiPlan(fn ($p) => ['stages' => array_fill(0, 9, $p['stages'][0])] + $p)],
            'tips not list' => [self::aiPlan(fn ($p) => ['tips' => 'Học đều.'] + $p)],
        ];
    }

    #[DataProvider('invalidOutputs')]
    public function test_invalid_ai_output_is_not_saved(array|string $payload): void
    {
        $this->fakeAi($payload);

        $this->generate()->assertStatus(502)->assertJsonPath('code', 'ai_invalid_output');
        $this->assertDatabaseCount('study_plans', 0);
    }

    public function test_accepts_json_wrapped_in_code_fence(): void
    {
        $this->fakeAi("```json\n".json_encode(self::aiPlan(), JSON_UNESCAPED_UNICODE)."\n```");

        $this->generate()->assertCreated();
    }

    /**
     * @return array<string, array{0: int|null, 1: int, 2: string}>
     */
    public static function providerFailures(): array
    {
        return [
            'quota 429' => [429, 503, 'ai_provider_busy'],
            'overloaded 503' => [503, 503, 'ai_provider_busy'],
            'bad key 401' => [401, 502, 'ai_provider_error'],
            'server 500' => [500, 502, 'ai_provider_error'],
            'timeout' => [null, 504, 'ai_timeout'],
        ];
    }

    #[DataProvider('providerFailures')]
    public function test_provider_errors_are_mapped_and_nothing_saved(?int $providerStatus, int $status, string $code): void
    {
        if ($providerStatus === null) {
            Http::fake([self::OPENAI_URL => fn () => throw new ConnectionException('timed out')]);
        } else {
            $this->fakeAi('', $providerStatus);
        }

        $this->generate()->assertStatus($status)->assertJsonPath('code', $code)
            ->assertJsonMissing(['message' => 'provider error']);
        $this->assertDatabaseCount('study_plans', 0);
    }

    public function test_missing_configuration_does_not_call_provider(): void
    {
        config(['services.openai.api_key' => '']);

        $this->generate()->assertStatus(503)->assertJsonPath('code', 'ai_not_configured');
        Http::assertNothingSent();
    }

    public function test_daily_generation_limit(): void
    {
        $key = StudyPlanService::rateLimitKey($this->student);
        for ($i = 0; $i < StudyPlan::DAILY_GENERATION_LIMIT; $i++) {
            RateLimiter::hit($key, 86400);
        }

        $this->generate()->assertStatus(429)->assertJsonPath('code', 'study_plan_daily_limit');
        Http::assertNothingSent();

        $this->as($this->student)->getJson(self::URL)->assertOk()->assertJsonPath('meta.remaining_generations', 0);

        // Giới hạn tính riêng từng sinh viên
        $this->fakeAi(self::aiPlan());
        $this->generate(user: User::factory()->create())->assertCreated();
    }

    public function test_saved_plan_limit(): void
    {
        StudyPlan::factory()->count(StudyPlan::MAX_PER_USER)->for($this->student)->create();

        $this->generate()->assertUnprocessable()->assertJsonPath('code', 'study_plan_limit_reached');
        Http::assertNothingSent();
    }

    public function test_concurrent_generation_is_rejected(): void
    {
        $lock = Cache::lock('study-plan-generate:'.$this->student->id, 60);
        $this->assertTrue($lock->get());

        $this->generate()->assertStatus(409)->assertJsonPath('code', 'study_plan_generation_in_progress');
        Http::assertNothingSent();
        $lock->release();
    }

    // ---------- Xem / cập nhật / xóa ----------

    public function test_index_and_show_only_own_plans(): void
    {
        $older = StudyPlan::factory()->for($this->student)->create(['created_at' => now()->subDay()]);
        $newer = StudyPlan::factory()->for($this->student)->create(['subject' => 'Giải tích']);
        $foreign = StudyPlan::factory()->create();

        $this->as($this->student)->getJson(self::URL)->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.1.id', $older->id)
            ->assertJsonPath('data.0.progress', ['done' => 0, 'total' => 2, 'percent' => 0])
            ->assertJsonMissingPath('data.0.stages')
            ->assertJsonPath('meta.max_plans', StudyPlan::MAX_PER_USER)
            ->assertJsonPath('meta.remaining_generations', StudyPlan::DAILY_GENERATION_LIMIT);

        $this->as($this->student)->getJson(self::URL.'/'.$newer->id)->assertOk()
            ->assertJsonPath('data.subject', 'Giải tích')
            ->assertJsonPath('data.stages.0.tasks.0.id', 's1t1');
        $this->as($this->student)->getJson(self::URL.'/'.$foreign->id)->assertNotFound();
    }

    public function test_toggle_task_progress(): void
    {
        $plan = StudyPlan::factory()->for($this->student)->create();
        $url = self::URL.'/'.$plan->id.'/tasks/s1t2';

        $this->as($this->student)->patchJson($url, ['done' => true])->assertOk()
            ->assertJsonPath('data.stages.0.tasks.1.done', true)
            ->assertJsonPath('data.stages.0.tasks.1.done_at', now()->toIso8601String())
            ->assertJsonPath('data.progress', ['done' => 1, 'total' => 2, 'percent' => 50]);

        $this->as($this->student)->patchJson($url, ['done' => false])->assertOk()
            ->assertJsonPath('data.stages.0.tasks.1.done', false)
            ->assertJsonPath('data.stages.0.tasks.1.done_at', null);

        $this->as($this->student)->patchJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('done');
        $this->as($this->student)->patchJson(self::URL.'/'.$plan->id.'/tasks/s9t9', ['done' => true])->assertNotFound();
        $this->as($this->student)->patchJson(self::URL.'/'.$plan->id.'/tasks/abc', ['done' => true])->assertNotFound();

        $foreign = StudyPlan::factory()->create();
        $this->as($this->student)->patchJson(self::URL.'/'.$foreign->id.'/tasks/s1t1', ['done' => true])->assertNotFound();
        $this->assertFalse($foreign->refresh()->plan_json['stages'][0]['tasks'][0]['done']);
    }

    public function test_delete_own_plan_only(): void
    {
        $plan = StudyPlan::factory()->for($this->student)->create();
        $foreign = StudyPlan::factory()->create();

        $this->as($this->student)->deleteJson(self::URL.'/'.$foreign->id)->assertNotFound();
        $this->as($this->student)->deleteJson(self::URL.'/'.$plan->id)->assertNoContent();
        $this->assertModelMissing($plan);
        $this->assertModelExists($foreign);
    }
}
