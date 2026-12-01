<?php

namespace Tests\Feature\Certificates;

use App\Enums\AttemptType;
use App\Enums\EnrollmentStatus;
use App\Models\Certificate;
use App\Models\CertificateStatusHistory;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\Quiz;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use App\Models\User;
use App\Services\Certificates\CertificateCodeGenerator;
use App\Services\Certificates\CertificateIssuer;
use App\Services\Certificates\CertificateIssueResult;
use App\Services\Courses\CourseCompletionEvaluator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\Certificates\Concerns\BuildsCompletableCourse;
use Tests\TestCase;

/**
 * P0.3-3B – xét cấp chứng chỉ sau khi bài nộp / xác nhận học liệu đã commit (QuizSubmissionService,
 * MaterialCompletionService → CertificateIssuer qua DB::afterCommit). Chạy qua API thật trên SQLite in-memory
 * (RefreshDatabase bỏ qua transaction bọc ngoài khi xét afterCommit – giống môi trường chạy thật).
 */
class CertificateIssuanceHookTest extends TestCase
{
    use BuildsCompletableCourse, RefreshDatabase;

    private User $student;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/courses']);
        $this->student = User::factory()->create();
        $this->course = Course::factory()->published()->create();
    }

    // ---------------------------------------------------------------- helpers

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    /**
     * @return array{client_attempt_token: string, time_spent_seconds: int, answers: list<array{question_id: int, selected_answer: string}>}
     */
    private function payload(Quiz $quiz, string $answer = 'A', ?string $token = null): array
    {
        return [
            'client_attempt_token' => $token ?? strtolower((string) Str::uuid()),
            'time_spent_seconds' => 60,
            'answers' => $quiz->questions()->orderBy('id')->pluck('id')
                ->map(fn ($id) => ['question_id' => (int) $id, 'selected_answer' => $answer])->all(),
        ];
    }

    private function submitQuiz(Quiz $quiz, array $payload): TestResponse
    {
        return $this->as($this->student)->postJson("/api/student/courses/{$this->course->id}/quizzes/{$quiz->id}/submissions", $payload);
    }

    private function confirmMaterial(CourseDocument $link): TestResponse
    {
        return $this->as($this->student)->postJson("/api/student/courses/{$this->course->id}/materials/{$link->document_id}/completion");
    }

    /**
     * Thay CertificateIssuer bằng lớp con đếm số lần được gọi (vẫn chạy logic thật).
     */
    private function spyIssuer(): CertificateIssuer
    {
        $spy = new class(app(CourseCompletionEvaluator::class), app(CertificateCodeGenerator::class)) extends CertificateIssuer
        {
            public int $calls = 0;

            public function issueSafely(int $enrollmentId): ?CertificateIssueResult
            {
                $this->calls++;

                return parent::issueSafely($enrollmentId);
            }
        };
        $this->app->instance(CertificateIssuer::class, $spy);

        return $spy;
    }

    /**
     * Ghi lại thứ tự vào $events: bắt đầu/commit transaction và câu INSERT vào các bảng quan tâm.
     *
     * @param  list<string>  $events
     */
    private function recordSequence(array &$events): void
    {
        Event::listen(TransactionBeginning::class, function () use (&$events) {
            $events[] = 'begin';
        });
        Event::listen(TransactionCommitted::class, function () use (&$events) {
            $events[] = 'commit';
        });
        DB::listen(function (QueryExecuted $query) use (&$events) {
            if (preg_match('/^insert into "(submissions|enrollment_document_progress|certificates|certificate_status_histories)"/', $query->sql, $m) === 1) {
                $events[] = 'insert:'.$m[1];
            }
        });
    }

    /**
     * Khóa học: 1 học liệu, 1 quiz bắt buộc (5 câu, đáp án đúng 'A'), ngưỡng 70 / 100%.
     *
     * @return array{Enrollment, CourseDocument, Quiz}
     */
    private function course(): array
    {
        $this->requirements('70.00', 100);
        $link = $this->link();
        $quiz = $this->quiz();

        return [$this->enroll(), $link, $quiz];
    }

    private function assertIssuedFor(Enrollment $enrollment): void
    {
        $this->assertSame(1, Certificate::query()->where('enrollment_id', $enrollment->id)->count());
        $this->assertSame(1, CertificateStatusHistory::count());
        $this->assertSame(EnrollmentStatus::Completed, $enrollment->fresh()->status);
    }

    private function assertNotIssued(Enrollment $enrollment): void
    {
        $this->assertSame(0, Certificate::count());
        $this->assertSame(EnrollmentStatus::InProgress, $enrollment->fresh()->status);
    }

    // ---------------------------------------------------------------- nộp quiz

    public function test_new_official_submission_issues_certificate_after_its_transaction_commits(): void
    {
        [$enrollment, $link, $quiz] = $this->course();
        $this->completeMaterial($enrollment, $link);
        $events = [];
        $this->recordSequence($events);

        $this->submitQuiz($quiz, $this->payload($quiz))->assertCreated()
            ->assertJsonPath('data.attempt_type', 'official')->assertJsonPath('data.score', '100.00');

        $this->assertIssuedFor($enrollment);
        // Bài nộp: begin → insert → commit; sau đó cấp chứng chỉ trong transaction RIÊNG: begin → insert → commit
        $submissionInsert = array_search('insert:submissions', $events, true);
        $certificateInsert = array_search('insert:certificates', $events, true);
        $this->assertNotFalse($submissionInsert);
        $this->assertNotFalse($certificateInsert);
        $between = array_slice($events, $submissionInsert, $certificateInsert - $submissionInsert);
        $this->assertContains('commit', $between, 'Chứng chỉ chỉ được ghi sau khi transaction bài nộp đã commit.');
        $this->assertSame('begin', $events[$certificateInsert - 1]);
        $this->assertSame(['insert:certificates', 'insert:certificate_status_histories'], array_slice($events, $certificateInsert, 2));
    }

    public function test_not_yet_eligible_submission_keeps_enrollment_in_progress(): void
    {
        [$enrollment, , $quiz] = $this->course(); // học liệu chưa hoàn thành

        $this->submitQuiz($quiz, $this->payload($quiz))->assertCreated();

        $this->assertNotIssued($enrollment);
        $this->assertSame(1, Submission::count());
    }

    public function test_replay_200_gives_issuer_another_chance(): void
    {
        [$enrollment, $link, $quiz] = $this->course();
        $payload = $this->payload($quiz);
        $this->submitQuiz($quiz, $payload)->assertCreated();
        $this->assertNotIssued($enrollment);

        $this->completeMaterial($enrollment, $link); // ghi trực tiếp – không qua API
        $spy = $this->spyIssuer();
        $this->submitQuiz($quiz, $payload)->assertOk()->assertJsonPath('data.attempt_type', 'official');

        $this->assertSame(1, $spy->calls);
        $this->assertSame(1, Submission::count());
        $this->assertIssuedFor($enrollment);

        // Replay lần nữa: issuer idempotent, không cấp thêm
        $this->submitQuiz($quiz, $payload)->assertOk();
        $this->assertSame(2, $spy->calls);
        $this->assertIssuedFor($enrollment);
    }

    public function test_practice_submission_and_failed_requests_do_not_call_issuer(): void
    {
        [$enrollment, $link, $quiz] = $this->course();
        $this->completeMaterial($enrollment, $link);
        $this->submitQuiz($quiz, $this->payload($quiz))->assertCreated();
        $this->assertIssuedFor($enrollment);

        $spy = $this->spyIssuer();
        $this->submitQuiz($quiz, $this->payload($quiz))->assertCreated()->assertJsonPath('data.attempt_type', 'practice');
        $this->submitQuiz($quiz, ['client_attempt_token' => 'x'] + $this->payload($quiz))->assertUnprocessable();
        $this->as($this->student)->postJson("/api/student/courses/{$this->course->id}/quizzes/999999/submissions", $this->payload($quiz))
            ->assertNotFound();

        $this->assertSame(0, $spy->calls);
        $this->assertSame(1, Certificate::count());
        $this->assertSame(AttemptType::Practice, Submission::query()->latest('id')->first()->attempt_type);
    }

    public function test_issuer_failure_keeps_submission_and_status_code_and_logs_safely(): void
    {
        [$enrollment, $link, $quiz] = $this->course();
        $this->completeMaterial($enrollment, $link);
        CertificateStatusHistory::creating(fn () => throw new RuntimeException('history failed EDUAI-2026-SECRET01'));
        Log::spy();

        $this->submitQuiz($quiz, $this->payload($quiz))->assertCreated()
            ->assertJsonPath('data.attempt_type', 'official')->assertJsonPath('data.correct_count', 5);

        $this->assertSame(1, Submission::count());
        $this->assertSame(5, SubmissionAnswer::count());
        $this->assertNotIssued($enrollment);
        $this->assertSame(0, CertificateStatusHistory::count());
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $context === [
            'enrollment_id' => $enrollment->id,
            'exception' => RuntimeException::class,
            'sqlstate' => null,
        ]);
    }

    // ---------------------------------------------------------------- xác nhận học liệu

    public function test_material_completion_201_issues_certificate_after_commit(): void
    {
        [$enrollment, $link, $quiz] = $this->course();
        $this->submission($enrollment, $quiz, '90.00'); // ghi trực tiếp
        $events = [];
        $this->recordSequence($events);

        $this->confirmMaterial($link)->assertCreated()
            ->assertJsonPath('data.is_completed', true)
            ->assertJsonPath('progress.percent', 100);

        $this->assertIssuedFor($enrollment);
        $this->assertSame('90.00', Certificate::query()->sole()->final_score);
        $progressInsert = array_search('insert:enrollment_document_progress', $events, true);
        $certificateInsert = array_search('insert:certificates', $events, true);
        $this->assertNotFalse($progressInsert);
        $this->assertNotFalse($certificateInsert);
        $this->assertContains('commit', array_slice($events, $progressInsert, $certificateInsert - $progressInsert));
    }

    public function test_material_completion_replay_200_gives_issuer_another_chance(): void
    {
        [$enrollment, $link, $quiz] = $this->course();
        $this->confirmMaterial($link)->assertCreated();
        $this->assertNotIssued($enrollment);

        $this->submission($enrollment, $quiz, '75.00'); // ghi trực tiếp
        $spy = $this->spyIssuer();
        $this->confirmMaterial($link)->assertOk()->assertJsonPath('data.is_completed', true);

        $this->assertSame(1, $spy->calls);
        $this->assertSame(1, EnrollmentDocumentProgress::count());
        $this->assertIssuedFor($enrollment);

        // Sau khi completed: xác nhận tiếp bị chặn như trước (409), không gọi issuer
        $this->confirmMaterial($link)->assertStatus(409)->assertJsonPath('code', 'enrollment_completed');
        $this->assertSame(1, $spy->calls);
    }

    public function test_material_completion_issuer_failure_keeps_progress_and_status_code(): void
    {
        [$enrollment, $link, $quiz] = $this->course();
        $this->submission($enrollment, $quiz, '90.00');
        Enrollment::updating(fn () => throw new RuntimeException('enrollment failed'));
        Log::spy();

        $this->confirmMaterial($link)->assertCreated()->assertJsonPath('data.is_completed', true);

        $this->assertSame(1, EnrollmentDocumentProgress::query()->where('is_completed', true)->count());
        $this->assertNotIssued($enrollment);
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $context['enrollment_id'] === $enrollment->id
            && array_keys($context) === ['enrollment_id', 'exception', 'sqlstate']);
    }

    public function test_failed_issuance_is_retried_by_next_learning_event(): void
    {
        [$enrollment, $link, $quiz] = $this->course();
        $this->completeMaterial($enrollment, $link);
        $fail = true;
        CertificateStatusHistory::creating(function () use (&$fail) {
            if ($fail) {
                throw new RuntimeException('transient');
            }
        });
        Log::spy();

        $this->submitQuiz($quiz, $this->payload($quiz, 'B'))->assertCreated(); // 0 điểm – chưa đủ
        $this->submitQuiz($quiz, $this->payload($quiz))->assertCreated();       // đủ nhưng cấp lỗi
        $this->assertNotIssued($enrollment);

        $fail = false;
        $this->submitQuiz($quiz, $this->payload($quiz, 'B'))->assertCreated()->assertJsonPath('data.attempt_type', 'official');

        $this->assertIssuedFor($enrollment);
        $this->assertSame('100.00', Certificate::query()->sole()->final_score); // điểm cao nhất, không phải lần mới nhất
    }
}
