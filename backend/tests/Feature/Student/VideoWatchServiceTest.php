<?php

namespace Tests\Feature\Student;

use App\Enums\EnrollmentStatus;
use App\Exceptions\CourseRuleException;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\User;
use App\Models\VideoWatchHeartbeat;
use App\Models\VideoWatchSession;
use App\Services\Certificates\CertificateCodeGenerator;
use App\Services\Certificates\CertificateIssuer;
use App\Services\Certificates\CertificateIssueResult;
use App\Services\Courses\CourseCompletionEvaluator;
use App\Services\Courses\EnrollmentProgressCalculator;
use App\Services\Courses\VideoSegments;
use App\Services\Courses\VideoWatchOutcome;
use App\Services\Courses\VideoWatchService;
use Carbon\Carbon;
use Closure;
use Database\Factories\VideoWatchSessionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Feature\Certificates\Concerns\BuildsCompletableCourse;
use Tests\TestCase;
use Throwable;

/**
 * P0.5c V-3B-2 – VideoWatchService: mở phiên, nhịp báo, đóng phiên, tiến độ và cấp chứng chỉ (SQLite in-memory).
 *
 * Dữ liệu chung: khóa học published, điều kiện 70 điểm / 100% học liệu / ngưỡng video 80%, MỘT học liệu video 100 giây
 * gắn TRƯỚC khi đăng ký (nằm trong mốc tiến độ), một quiz bắt buộc đã có bài official 80 điểm – nên xem đủ video là
 * điều kiện cuối cùng để được cấp chứng chỉ. Thời gian được cố định (travelTo/travel) để elapsed tất định.
 *
 * Không chứng minh khóa dòng/tranh chấp thật: SQLite bỏ qua lockForUpdate – phần đó kiểm chứng trên MySQL (V-5/V-6).
 */
class VideoWatchServiceTest extends TestCase
{
    use BuildsCompletableCourse, RefreshDatabase;

    private const DURATION = 100;

    private User $student;

    private Course $course;

    private CourseDocument $video;

    private Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-03 10:00:00'));
        $this->student = User::factory()->create();
        $this->course = Course::factory()->published()->create();
        $this->requirements('70.00', 100);
        $this->video = VideoWatchSessionFactory::videoMaterialFor($this->course->id, self::DURATION);
        $quiz = $this->quiz();
        $this->enrollment = $this->enroll();
        $this->submission($this->enrollment, $quiz, '80.00');
    }

    // ---------------------------------------------------------------- helpers

    private function service(): VideoWatchService
    {
        return app(VideoWatchService::class);
    }

    private function open(?CourseDocument $link = null, ?Enrollment $enrollment = null, ?User $user = null): VideoWatchOutcome
    {
        return $this->service()->open($user ?? $this->student, $enrollment ?? $this->enrollment, $link ?? $this->video);
    }

    private function beat(
        string $token,
        int $sequence,
        int|float|null $from,
        int|float|null $to,
        int $advanceSeconds = 15,
        string $state = 'playing',
        ?CourseDocument $link = null,
    ): VideoWatchOutcome {
        if ($advanceSeconds > 0) {
            $this->travel($advanceSeconds)->seconds();
        }

        return $this->service()->heartbeat($this->student, $this->enrollment, $link ?? $this->video, $token, $sequence, $state, $from, $to);
    }

    private function close(string $token, ?int $sequence = null, int|float|null $from = null, int|float|null $to = null, int $advanceSeconds = 0): VideoWatchOutcome
    {
        if ($advanceSeconds > 0) {
            $this->travel($advanceSeconds)->seconds();
        }

        return $this->service()->close($this->student, $this->enrollment, $this->video, $token, $sequence, $sequence === null ? null : 'ended', $from, $to);
    }

    private function progress(?Enrollment $enrollment = null, ?CourseDocument $link = null): ?EnrollmentDocumentProgress
    {
        return EnrollmentDocumentProgress::query()
            ->where('enrollment_id', ($enrollment ?? $this->enrollment)->id)
            ->where('document_id', ($link ?? $this->video)->document_id)
            ->first();
    }

    private function storedSession(VideoWatchOutcome $outcome): VideoWatchSession
    {
        return VideoWatchSession::query()->findOrFail($outcome->session->id);
    }

    private function heartbeatCount(): int
    {
        return VideoWatchHeartbeat::query()->count();
    }

    private function assertRule(string $code, int $status, Closure $callback): void
    {
        try {
            $callback();
        } catch (CourseRuleException $exception) {
            $this->assertSame($code, $exception->errorCode);
            $this->assertSame($status, $exception->status);

            return;
        }
        $this->fail("Không ném CourseRuleException {$code}.");
    }

    private function assertNotFound(Closure $callback): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            $this->assertInstanceOf(HttpExceptionInterface::class, $exception);
            $this->assertSame(404, $exception->getStatusCode());

            return;
        }
        $this->fail('Không trả 404.');
    }

    private function retire(CourseDocument $link): void
    {
        $link->forceFill([
            'retired_at' => now(),
            'retired_by' => User::factory()->admin()->create()->id,
            'retired_reason' => 'Kiểm thử',
        ])->save();
    }

    /**
     * Thay CertificateIssuer bằng lớp con đếm số lần gọi, ghi mức transaction lúc gọi; có thể buộc issue() lỗi.
     */
    private function spyIssuer(bool $fail = false): CertificateIssuer
    {
        $spy = new class(app(CourseCompletionEvaluator::class), app(CertificateCodeGenerator::class), $fail) extends CertificateIssuer
        {
            public int $calls = 0;

            /** @var list<int> */
            public array $levels = [];

            /** @var list<bool> */
            public array $progressCommittedAtCall = [];

            public function __construct(CourseCompletionEvaluator $evaluator, CertificateCodeGenerator $codes, private bool $fail)
            {
                parent::__construct($evaluator, $codes);
            }

            public function issueSafely(int $enrollmentId): ?CertificateIssueResult
            {
                $this->calls++;
                $this->levels[] = DB::transactionLevel();
                $this->progressCommittedAtCall[] = EnrollmentDocumentProgress::query()
                    ->where('enrollment_id', $enrollmentId)->where('is_completed', true)->exists();

                return parent::issueSafely($enrollmentId);
            }

            public function issue(int $enrollmentId): CertificateIssueResult
            {
                if ($this->fail) {
                    throw new RuntimeException('Lỗi giả lập khi cấp chứng chỉ.');
                }

                return parent::issue($enrollmentId);
            }
        };
        $this->app->instance(CertificateIssuer::class, $spy);

        return $spy;
    }

    /**
     * Xem 0 → 60 rồi 60 → 85 (mỗi nhịp sau 30 giây, hạn mức 62) – đạt 85% ≥ ngưỡng 80% ở nhịp thứ hai.
     */
    private function watchToCompletion(string $token, int $firstSequence = 1): VideoWatchOutcome
    {
        $this->beat($token, $firstSequence, 0, 60, 30);

        return $this->beat($token, $firstSequence + 1, 60, 85, 30);
    }

    // ---------------------------------------------------------------- open

    public function test_open_creates_active_session_with_client_parameters(): void
    {
        $outcome = $this->open();
        $session = $this->storedSession($outcome);

        $this->assertSame(VideoWatchSession::STATUS_ACTIVE, $session->status);
        $this->assertTrue(Str::isUuid($session->session_token));
        $this->assertSame(VideoWatchSession::activeKeyFor($this->enrollment->id, $this->video->document_id), $session->active_key);
        $this->assertNull($session->ended_at);
        $this->assertSame('2026-12-03 10:00:00', $session->started_at->format('Y-m-d H:i:s'));
        $this->assertNull($outcome->result);

        $this->assertSame([
            'session_token' => $session->session_token,
            'status' => 'active',
            'heartbeat_interval_seconds' => 15,
            'expires_after_seconds' => 45,
            'max_playback_rate' => 2,
        ], $outcome->sessionSummary());
        $this->assertSame(['provider', 'video_id', 'duration_seconds'], array_keys($outcome->video()));
        $this->assertSame(self::DURATION, $outcome->video()['duration_seconds']);
        $this->assertSame([
            'watched_seconds' => 0,
            'progress_percent' => 0,
            'threshold_percent' => 80,
            'is_completed' => false,
            'counts_toward_progress' => true,
            'resume_position_seconds' => null,
        ], $outcome->progressSummary());
    }

    public function test_open_never_exposes_video_url(): void
    {
        $outcome = $this->open();
        $payload = json_encode([$outcome->sessionSummary(), $outcome->video(), $outcome->progressSummary()]);

        $this->assertStringNotContainsString('video_url', $payload);
        $this->assertStringNotContainsString('youtube.com', $payload);
        $this->assertSame(11, strlen($outcome->video()['video_id']));
    }

    public function test_opening_again_supersedes_previous_session(): void
    {
        $first = $this->open();
        $this->travel(5)->seconds();
        $second = $this->open();
        $third = $this->open();

        $old = $this->storedSession($first);
        $this->assertSame(VideoWatchSession::STATUS_SUPERSEDED, $old->status);
        $this->assertNull($old->active_key);
        $this->assertNotNull($old->ended_at);
        $this->assertSame(VideoWatchSession::STATUS_SUPERSEDED, $this->storedSession($second)->status);
        $this->assertSame(VideoWatchSession::STATUS_ACTIVE, $this->storedSession($third)->status);
        $this->assertSame(1, VideoWatchSession::query()->where('status', 'active')->count(), 'Tối đa một phiên active');
        $this->assertSame(3, VideoWatchSession::query()->count());
    }

    public function test_open_rejects_completed_enrollment(): void
    {
        $this->enrollment->forceFill(['status' => EnrollmentStatus::Completed, 'completed_at' => now()])->save();

        $this->assertRule(CourseRuleException::ENROLLMENT_COMPLETED, 409, fn () => $this->open());
        $this->assertSame(0, VideoWatchSession::query()->count());
    }

    public function test_open_rejects_enrollment_of_another_student(): void
    {
        $other = User::factory()->create();
        $otherEnrollment = $this->enroll($other);

        $this->assertNotFound(fn () => $this->open(enrollment: $otherEnrollment));
        $this->assertSame(0, VideoWatchSession::query()->count());
    }

    public function test_open_rejects_link_of_another_course(): void
    {
        $otherCourse = Course::factory()->published()->create();
        $foreign = VideoWatchSessionFactory::videoMaterialFor($otherCourse->id);

        $this->assertNotFound(fn () => $this->open($foreign));
    }

    public function test_open_rejects_non_video_material(): void
    {
        $document = $this->link();

        $this->assertRule(CourseRuleException::MATERIAL_NOT_VIDEO, 422, fn () => $this->open($document));
        $this->assertSame(0, VideoWatchSession::query()->count());
    }

    public function test_open_rejects_retired_link(): void
    {
        $this->retire($this->video);

        $this->assertRule(CourseRuleException::MATERIAL_RETIRED, 409, fn () => $this->open($this->video->fresh()));
        $this->assertSame(0, VideoWatchSession::query()->count());
    }

    public function test_open_rejects_course_without_completion_requirements(): void
    {
        $course = Course::factory()->published()->create();
        $link = VideoWatchSessionFactory::videoMaterialFor($course->id);
        $enrollment = $this->enroll(course: $course);

        $this->assertRule(CourseRuleException::COMPLETION_REQUIREMENTS_MISSING, 409, fn () => $this->open($link, $enrollment));
        $this->assertSame(0, VideoWatchSession::query()->count());
    }

    public function test_video_added_after_enrollment_is_tracked_but_not_counted(): void
    {
        $late = VideoWatchSessionFactory::videoMaterialFor($this->course->id, self::DURATION);
        $calculator = app(EnrollmentProgressCalculator::class);
        $before = $calculator->forEnrollment($this->enrollment);

        $outcome = $this->open($late);
        $this->assertFalse($outcome->countsTowardProgress);

        $this->beat($outcome->session->session_token, 1, 0, 60, 30, link: $late);
        $done = $this->beat($outcome->session->session_token, 2, 60, 85, 30, link: $late);

        $this->assertTrue($done->completedNow);
        $this->assertFalse($done->progressSummary()['counts_toward_progress']);
        $this->assertTrue($this->progress(link: $late)->is_completed, 'Tiến độ riêng vẫn được lưu');
        $this->assertSame($before, $calculator->forEnrollment($this->enrollment->fresh()), 'Tiến độ tổng C1 không đổi');
        $this->assertSame(0, Certificate::query()->count());
    }

    // ---------------------------------------------------------------- heartbeat

    public function test_accepted_heartbeat_records_audit_session_and_progress(): void
    {
        $token = $this->open()->session->session_token;
        $outcome = $this->beat($token, 1, 0, 15.4);

        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $outcome->result);
        $this->assertSame(15, $outcome->creditedSeconds);
        $this->assertFalse($outcome->completedNow);

        $heartbeat = VideoWatchHeartbeat::query()->sole();
        $this->assertSame(1, $heartbeat->sequence_no);
        $this->assertSame('playing', $heartbeat->player_state);
        $this->assertSame('0.000', $heartbeat->reported_from_seconds);
        $this->assertSame('15.400', $heartbeat->reported_to_seconds);
        $this->assertSame(15000, $heartbeat->server_elapsed_ms);
        $this->assertSame(15, $heartbeat->credited_seconds);
        $this->assertSame('accepted', $heartbeat->result);
        $this->assertNull($heartbeat->reject_reason);
        $this->assertSame('2026-12-03 10:00:15', $heartbeat->received_at->format('Y-m-d H:i:s'));

        $session = $this->storedSession($outcome);
        $this->assertSame(1, $session->last_sequence_no);
        $this->assertSame(15, $session->credited_seconds);
        $this->assertSame(0, $session->rejected_seconds);
        $this->assertSame(15, $session->last_position_seconds);
        $this->assertSame('2026-12-03 10:00:15', $session->last_heartbeat_at->format('Y-m-d H:i:s'));

        $progress = $this->progress();
        $this->assertSame([[0, 15]], $progress->watched_segments);
        $this->assertSame(15, $progress->watched_seconds);
        $this->assertSame(15, $progress->progress_percent);
        $this->assertSame(15, $progress->last_position_seconds);
        $this->assertFalse($progress->is_completed);
        $this->assertNull($progress->completion_method);
    }

    public function test_clamped_heartbeat_credits_only_allowance(): void
    {
        $token = $this->open()->session->session_token;
        $outcome = $this->beat($token, 1, 0, 60);

        $this->assertSame(VideoSegments::RESULT_CLAMPED, $outcome->result);
        $this->assertSame(32, $outcome->creditedSeconds);
        $this->assertSame(28, $this->storedSession($outcome)->rejected_seconds);
        $this->assertSame([[0, 32]], $this->progress()->watched_segments);
        $this->assertSame('clamped', VideoWatchHeartbeat::query()->sole()->result);
    }

    public function test_negative_span_is_rejected_without_progress(): void
    {
        $token = $this->open()->session->session_token;
        $outcome = $this->beat($token, 1, 30, 20);

        $this->assertSame(VideoSegments::RESULT_REJECTED, $outcome->result);
        $this->assertSame(0, $outcome->creditedSeconds);
        $heartbeat = VideoWatchHeartbeat::query()->sole();
        $this->assertSame('rejected', $heartbeat->result);
        $this->assertSame('negative_span', $heartbeat->reject_reason);
        $this->assertSame(0, $heartbeat->credited_seconds);
        $this->assertNull($this->progress(), 'Không tạo dòng tiến độ khi không có gì để ghi');
        $this->assertSame(1, $this->storedSession($outcome)->last_sequence_no);
    }

    public function test_keepalive_resets_elapsed_without_credit(): void
    {
        $token = $this->open()->session->session_token;
        $outcome = $this->beat($token, 1, null, null, state: 'paused');

        $this->assertSame(VideoSegments::RESULT_KEEPALIVE, $outcome->result);
        $heartbeat = VideoWatchHeartbeat::query()->sole();
        $this->assertNull($heartbeat->reported_from_seconds);
        $this->assertNull($heartbeat->reported_to_seconds);
        $this->assertSame('keepalive', $heartbeat->result);
        $this->assertNull($this->progress());

        // Mốc elapsed là nhịp giữ phiên: 15 giây sau chỉ được 32 giây, không dồn 30 giây trước đó
        $next = $this->beat($token, 2, 0, 60);
        $this->assertSame(32, $next->creditedSeconds);
        $this->assertSame(15000, VideoWatchHeartbeat::query()->where('sequence_no', 2)->value('server_elapsed_ms'));
    }

    public function test_duplicate_sequence_writes_nothing(): void
    {
        $token = $this->open()->session->session_token;
        $this->beat($token, 1, 0, 15);
        $duplicate = $this->beat($token, 1, 0, 15);

        $this->assertSame(VideoWatchOutcome::RESULT_DUPLICATE, $duplicate->result);
        $this->assertSame(0, $duplicate->creditedSeconds);
        $this->assertSame(15, $duplicate->progressSummary()['watched_seconds'], 'Trả tiến độ hiện tại');
        $this->assertSame(1, $this->heartbeatCount());
        $session = $this->storedSession($duplicate);
        $this->assertSame(15, $session->credited_seconds);
        $this->assertSame('2026-12-03 10:00:15', $session->last_heartbeat_at->format('Y-m-d H:i:s'), 'Không đổi mốc elapsed');
    }

    public function test_sequence_gaps_are_accepted_and_older_sequences_ignored(): void
    {
        $token = $this->open()->session->session_token;
        $this->beat($token, 1, 0, 15);
        $jump = $this->beat($token, 5, 15, 30);
        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $jump->result);
        $this->assertSame(5, $this->storedSession($jump)->last_sequence_no);

        $old = $this->beat($token, 3, 30, 45);
        $this->assertSame(VideoWatchOutcome::RESULT_DUPLICATE, $old->result);
        $this->assertSame(2, $this->heartbeatCount());
        $this->assertSame([[0, 30]], $this->progress()->watched_segments);
    }

    public function test_rewatching_does_not_credit_twice(): void
    {
        $token = $this->open()->session->session_token;
        $this->beat($token, 1, 0, 15);
        $again = $this->beat($token, 2, 0, 15);

        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $again->result);
        $this->assertSame(0, $again->creditedSeconds);
        $this->assertSame(15, $this->progress()->watched_seconds);
        $this->assertSame(15, $this->storedSession($again)->credited_seconds);
    }

    public function test_seeking_forward_records_separate_segment(): void
    {
        $token = $this->open()->session->session_token;
        $this->beat($token, 1, 0, 15);
        $this->beat($token, 2, 50, 65);

        $progress = $this->progress();
        $this->assertSame([[0, 15], [50, 65]], $progress->watched_segments);
        $this->assertSame(30, $progress->watched_seconds);
        $this->assertSame(65, $progress->last_position_seconds);
    }

    public function test_positions_are_clamped_to_duration(): void
    {
        $token = $this->open()->session->session_token;
        $outcome = $this->beat($token, 1, 90, 110);

        $this->assertSame(10, $outcome->creditedSeconds);
        $this->assertSame([[90, 100]], $this->progress()->watched_segments);
        $this->assertSame(100, $this->progress()->last_position_seconds);
        $this->assertSame('110.000', VideoWatchHeartbeat::query()->sole()->reported_to_seconds, 'Lưu nguyên giá trị client khai');
    }

    public function test_session_expires_after_45_seconds_and_state_is_committed(): void
    {
        $token = $this->open()->session->session_token;
        $this->travel(46)->seconds();

        $this->assertRule(CourseRuleException::VIDEO_WATCH_SESSION_EXPIRED, 409, fn () => $this->beat($token, 1, 0, 15, 0));

        $session = VideoWatchSession::query()->where('session_token', $token)->sole();
        $this->assertSame(VideoWatchSession::STATUS_EXPIRED, $session->status, 'Trạng thái expired không bị rollback');
        $this->assertNull($session->active_key);
        $this->assertSame('2026-12-03 10:00:46', $session->ended_at->format('Y-m-d H:i:s'));
        $this->assertSame(0, $this->heartbeatCount());
        $this->assertNull($this->progress());

        // Lần sau: phiên đã expired → vẫn 409 expired, không ghi gì
        $this->assertRule(CourseRuleException::VIDEO_WATCH_SESSION_EXPIRED, 409, fn () => $this->beat($token, 2, 0, 15));
        $this->assertSame(0, $this->heartbeatCount());
    }

    public function test_exactly_45_seconds_is_not_expired(): void
    {
        $token = $this->open()->session->session_token;
        $outcome = $this->beat($token, 1, 0, 15, 45);

        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $outcome->result);
        $this->assertSame(15, $outcome->creditedSeconds);
    }

    public function test_expiry_is_measured_from_last_heartbeat(): void
    {
        $token = $this->open()->session->session_token;
        $this->beat($token, 1, 0, 15, 40);
        $outcome = $this->beat($token, 2, 15, 30, 40);

        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $outcome->result);
        $this->assertSame(30, $this->progress()->watched_seconds);
    }

    public function test_heartbeat_on_superseded_session_is_rejected(): void
    {
        $first = $this->open()->session->session_token;
        $this->open();

        $this->assertRule(CourseRuleException::VIDEO_WATCH_SESSION_SUPERSEDED, 409, fn () => $this->beat($first, 1, 0, 15));
        $this->assertSame(0, $this->heartbeatCount());
        $this->assertNull($this->progress());
    }

    public function test_heartbeat_on_ended_session_is_rejected(): void
    {
        $token = $this->open()->session->session_token;
        $this->close($token);

        $this->assertRule(CourseRuleException::VIDEO_WATCH_SESSION_ENDED, 409, fn () => $this->beat($token, 1, 0, 15));
        $this->assertSame(0, $this->heartbeatCount());
    }

    public function test_heartbeat_on_completed_enrollment_is_rejected(): void
    {
        $token = $this->open()->session->session_token;
        $this->enrollment->forceFill(['status' => EnrollmentStatus::Completed, 'completed_at' => now()])->save();

        $this->assertRule(CourseRuleException::ENROLLMENT_COMPLETED, 409, fn () => $this->beat($token, 1, 0, 15));
        $this->assertSame(0, $this->heartbeatCount());
    }

    public function test_wrong_tokens_are_not_found_without_side_effects(): void
    {
        $token = $this->open()->session->session_token;

        // Phiên của sinh viên khác (cùng khóa học, cùng video)
        $other = User::factory()->create();
        $otherEnrollment = $this->enroll($other);
        $foreignToken = $this->open(enrollment: $otherEnrollment, user: $other)->session->session_token;
        // Phiên của chính sinh viên nhưng học liệu video khác
        $secondVideo = VideoWatchSessionFactory::videoMaterialFor($this->course->id);
        $otherDocumentToken = $this->open($secondVideo)->session->session_token;

        foreach ([$foreignToken, $otherDocumentToken, (string) Str::uuid(), 'không-phải-uuid'] as $wrong) {
            $this->assertNotFound(fn () => $this->beat($wrong, 1, 0, 15));
            $this->assertNotFound(fn () => $this->close($wrong, 1, 0, 15));
        }
        $this->assertSame(0, $this->heartbeatCount());
        $this->assertSame(3, VideoWatchSession::query()->where('status', 'active')->count(), 'Không phiên nào bị đóng');
        $this->assertSame(VideoWatchSession::STATUS_ACTIVE, VideoWatchSession::query()->where('session_token', $token)->value('status'));
    }

    public function test_heartbeat_with_another_students_enrollment_is_not_found(): void
    {
        $other = User::factory()->create();
        $otherEnrollment = $this->enroll($other);
        $token = $this->open(enrollment: $otherEnrollment, user: $other)->session->session_token;

        // Sinh viên hiện tại truyền enrollment của người khác
        $this->assertNotFound(fn () => $this->service()->heartbeat($this->student, $otherEnrollment, $this->video, $token, 1, 'playing', 0, 15));
        $this->assertSame(0, $this->heartbeatCount());
    }

    public function test_progress_is_never_written_to_another_enrollment(): void
    {
        $other = User::factory()->create();
        $otherEnrollment = $this->enroll($other);
        $this->open(enrollment: $otherEnrollment, user: $other);

        $token = $this->open()->session->session_token;
        $this->beat($token, 1, 0, 15);

        $this->assertNotNull($this->progress());
        $this->assertNull($this->progress($otherEnrollment));
        $this->assertSame(1, EnrollmentDocumentProgress::query()->count());
    }

    public function test_heartbeat_on_link_retired_mid_session_is_rejected(): void
    {
        $token = $this->open()->session->session_token;
        $this->retire($this->video);

        $this->assertRule(CourseRuleException::MATERIAL_RETIRED, 409, fn () => $this->beat($token, 1, 0, 15));
        $this->assertSame(0, $this->heartbeatCount());
    }

    public function test_completed_progress_is_never_reset(): void
    {
        $completedAt = now()->subDay();
        (new EnrollmentDocumentProgress)->forceFill([
            'enrollment_id' => $this->enrollment->id,
            'document_id' => $this->video->document_id,
            'watched_segments' => [[0, 90]],
            'watched_seconds' => 90,
            'progress_percent' => 90,
            'is_completed' => true,
            'completion_method' => 'watch_time',
            'completed_at' => $completedAt,
        ])->save();
        $spy = $this->spyIssuer();

        $token = $this->open()->session->session_token;
        $outcome = $this->beat($token, 1, 90, 100);

        $this->assertFalse($outcome->completedNow);
        $progress = $this->progress();
        $this->assertTrue($progress->is_completed);
        $this->assertSame('watch_time', $progress->completion_method);
        $this->assertSame($completedAt->format('Y-m-d H:i:s'), $progress->completed_at->format('Y-m-d H:i:s'));
        $this->assertSame(100, $progress->progress_percent);
        $this->assertSame(0, $spy->calls, 'Không đăng ký cấp chứng chỉ khi không có chuyển đổi');
    }

    // ---------------------------------------------------------------- close

    public function test_close_ends_session(): void
    {
        $token = $this->open()->session->session_token;
        $this->travel(10)->seconds();
        $outcome = $this->close($token);

        $session = $this->storedSession($outcome);
        $this->assertSame(VideoWatchSession::STATUS_ENDED, $session->status);
        $this->assertNull($session->active_key);
        $this->assertSame('2026-12-03 10:00:10', $session->ended_at->format('Y-m-d H:i:s'));
        $this->assertNull($outcome->result);
        $this->assertNull($outcome->sessionSummary()['session_token'], 'Không trả token của phiên đã đóng');
        $this->assertSame('ended', $outcome->sessionSummary()['status']);
        $this->assertSame(0, $this->heartbeatCount());
    }

    public function test_close_is_idempotent(): void
    {
        $token = $this->open()->session->session_token;
        $this->close($token);
        $endedAt = VideoWatchSession::query()->where('session_token', $token)->sole()->ended_at->format('Y-m-d H:i:s');

        $again = $this->close($token, 2, 0, 15, 10);

        $this->assertSame(VideoWatchSession::STATUS_ENDED, $this->storedSession($again)->status);
        $this->assertSame($endedAt, VideoWatchSession::query()->where('session_token', $token)->sole()->ended_at->format('Y-m-d H:i:s'), 'Không đổi ended_at');
        $this->assertSame(0, $again->creditedSeconds);
        $this->assertSame(0, $this->heartbeatCount());
    }

    public function test_close_with_final_segment_credits_it_once(): void
    {
        $token = $this->open()->session->session_token;
        $outcome = $this->close($token, 1, 0, 15, 15);

        $this->assertSame(VideoSegments::RESULT_ACCEPTED, $outcome->result);
        $this->assertSame(15, $outcome->creditedSeconds);
        $this->assertSame(VideoWatchSession::STATUS_ENDED, $this->storedSession($outcome)->status);
        $this->assertSame('ended', VideoWatchHeartbeat::query()->sole()->player_state);
        $this->assertSame(15, $this->progress()->watched_seconds);

        $again = $this->close($token, 1, 0, 15, 5);
        $this->assertSame(0, $again->creditedSeconds);
        $this->assertSame(1, $this->heartbeatCount());
        $this->assertSame(15, $this->progress()->watched_seconds);
    }

    public function test_close_with_already_processed_sequence_does_not_credit_twice(): void
    {
        $token = $this->open()->session->session_token;
        $this->beat($token, 1, 0, 15);
        $outcome = $this->close($token, 1, 0, 15, 5);

        $this->assertNull($outcome->result);
        $this->assertSame(0, $outcome->creditedSeconds);
        $this->assertSame(1, $this->heartbeatCount());
        $this->assertSame(15, $this->storedSession($outcome)->credited_seconds);
        $this->assertSame(VideoWatchSession::STATUS_ENDED, $this->storedSession($outcome)->status);
    }

    public function test_close_after_superseded_does_not_credit_or_revive(): void
    {
        $first = $this->open()->session->session_token;
        $this->open();
        $outcome = $this->close($first, 1, 0, 15, 15);

        $this->assertSame(VideoWatchSession::STATUS_SUPERSEDED, $this->storedSession($outcome)->status);
        $this->assertNull($this->storedSession($outcome)->active_key);
        $this->assertSame(0, $outcome->creditedSeconds);
        $this->assertSame(0, $this->heartbeatCount());
        $this->assertNull($this->progress());
    }

    public function test_close_after_expiry_does_not_credit(): void
    {
        $token = $this->open()->session->session_token;
        $outcome = $this->close($token, 1, 0, 15, 50);

        $this->assertSame(VideoWatchSession::STATUS_EXPIRED, $this->storedSession($outcome)->status);
        $this->assertSame(0, $outcome->creditedSeconds);
        $this->assertSame(0, $this->heartbeatCount());
        $this->assertNull($this->progress());
    }

    // ---------------------------------------------------------------- hoàn thành và chứng chỉ

    public function test_reaching_threshold_completes_with_watch_time(): void
    {
        $this->spyIssuer();
        $token = $this->open()->session->session_token;

        $first = $this->beat($token, 1, 0, 60, 30);
        $this->assertFalse($first->completedNow);
        $this->assertSame(60, $this->progress()->progress_percent);

        $done = $this->beat($token, 2, 60, 85, 30);
        $this->assertTrue($done->completedNow);
        $progress = $this->progress();
        $this->assertTrue($progress->is_completed);
        $this->assertSame('watch_time', $progress->completion_method);
        $this->assertSame('2026-12-03 10:01:00', $progress->completed_at->format('Y-m-d H:i:s'));
        $this->assertSame(85, $progress->progress_percent);
        $this->assertSame(85, $progress->watched_seconds);
    }

    public function test_video_as_last_condition_issues_one_certificate_after_commit(): void
    {
        $spy = $this->spyIssuer();
        $baseline = DB::transactionLevel();
        $token = $this->open()->session->session_token;

        $done = $this->watchToCompletion($token);

        $this->assertTrue($done->completedNow);
        $this->assertSame(1, $spy->calls);
        $this->assertSame([$baseline], $spy->levels, 'issueSafely chạy khi transaction của nhịp báo đã kết thúc');
        $this->assertSame([true], $spy->progressCommittedAtCall);
        $this->assertSame(EnrollmentStatus::Completed, $this->enrollment->fresh()->status);
        $this->assertSame(1, Certificate::query()->where('enrollment_id', $this->enrollment->id)->count());
    }

    public function test_certificate_is_not_issued_twice(): void
    {
        $spy = $this->spyIssuer();
        $token = $this->open()->session->session_token;
        $this->watchToCompletion($token);

        // Enrollment đã completed: mọi ghi nhận sau đều bị chặn, không phát sinh chứng chỉ mới
        $this->assertRule(CourseRuleException::ENROLLMENT_COMPLETED, 409, fn () => $this->beat($token, 3, 85, 100));
        $this->assertRule(CourseRuleException::ENROLLMENT_COMPLETED, 409, fn () => $this->open());
        $this->close($token, 4, 85, 100, 5);

        $this->assertSame(1, $spy->calls);
        $this->assertSame(1, Certificate::query()->count());
        $this->assertSame(85, $this->progress()->watched_seconds, 'Đóng phiên sau khi hoàn thành khóa học không cộng thêm');
    }

    public function test_issuer_is_called_once_per_completion_transition(): void
    {
        // Không đủ điều kiện chứng chỉ (thêm quiz bắt buộc chưa làm) để enrollment còn in_progress sau khi xem xong
        $this->quiz();
        $spy = $this->spyIssuer();
        $token = $this->open()->session->session_token;

        $this->watchToCompletion($token);
        $this->beat($token, 3, 85, 100, 15);

        $this->assertSame(1, $spy->calls);
        $this->assertSame(0, Certificate::query()->count());
        $this->assertSame(EnrollmentStatus::InProgress, $this->enrollment->fresh()->status);
    }

    public function test_issuer_failure_does_not_lose_committed_heartbeat(): void
    {
        Log::spy();
        $spy = $this->spyIssuer(fail: true);
        $token = $this->open()->session->session_token;

        $done = $this->watchToCompletion($token);

        $this->assertTrue($done->completedNow);
        $this->assertSame(1, $spy->calls);
        $this->assertSame(2, $this->heartbeatCount());
        $this->assertTrue($this->progress()->is_completed);
        $this->assertSame(2, VideoWatchSession::query()->where('session_token', $token)->value('last_sequence_no'));
        $this->assertSame(0, Certificate::query()->count());
        Log::shouldHaveReceived('error')->once();
    }

    // ---------------------------------------------------------------- rollback

    public function test_failure_while_writing_heartbeat_rolls_back_everything(): void
    {
        $token = $this->open()->session->session_token;
        VideoWatchHeartbeat::creating(fn () => throw new RuntimeException('Lỗi giả lập khi ghi nhịp báo.'));

        try {
            $this->beat($token, 1, 0, 15);
            $this->fail('Phải ném lỗi.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Lỗi giả lập khi ghi nhịp báo.', $exception->getMessage());
        }

        $this->assertSame(0, $this->heartbeatCount());
        $this->assertNull($this->progress());
        $session = VideoWatchSession::query()->where('session_token', $token)->sole();
        $this->assertSame(0, $session->last_sequence_no);
        $this->assertSame(0, $session->credited_seconds);
        $this->assertNull($session->last_heartbeat_at);
    }

    public function test_failure_after_heartbeat_insert_rolls_back_and_skips_certificate(): void
    {
        $spy = $this->spyIssuer();
        $token = $this->open()->session->session_token;
        $this->beat($token, 1, 0, 60, 30);
        // Lỗi ở bước cuối (ghi tiến độ) của nhịp báo làm video hoàn thành – sau khi đã INSERT nhịp báo và cập nhật phiên
        EnrollmentDocumentProgress::saving(fn () => throw new RuntimeException('Lỗi giả lập khi ghi tiến độ.'));

        try {
            $this->beat($token, 2, 60, 85, 30);
            $this->fail('Phải ném lỗi.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Lỗi giả lập khi ghi tiến độ.', $exception->getMessage());
        }

        $this->assertSame(1, $this->heartbeatCount(), 'Nhịp báo thứ hai bị rollback');
        $session = VideoWatchSession::query()->where('session_token', $token)->sole();
        $this->assertSame(1, $session->last_sequence_no);
        $this->assertSame(60, $session->credited_seconds);
        $progress = $this->progress();
        $this->assertFalse($progress->is_completed);
        $this->assertSame(60, $progress->watched_seconds);
        $this->assertSame(0, $spy->calls, 'Không đăng ký cấp chứng chỉ khi rollback');
        $this->assertSame(0, Certificate::query()->count());
    }

    // ---------------------------------------------------------------- xung đột UNIQUE (retryOnUniqueViolation)

    /**
     * Ngay trước khi service INSERT phiên mới, chèn (query builder, cùng transaction) một phiên "đối thủ" active cùng
     * active_key → INSERT của service vi phạm UNIQUE THẬT của SQLite → transaction của service rollback (kéo theo dòng đối
     * thủ) → UniqueConstraintViolationException tới retryOnUniqueViolation (ngoài transaction) – đúng ranh giới thật.
     * Mô phỏng request song song đã giành active_key; không chứng minh khóa dòng (SQLite) – phần đó thuộc V6 MySQL.
     *
     * @param  int  $conflictingAttempts  số lần INSERT đầu tiên bị xung đột
     * @return object{attempts: int} bộ đếm số lần service cố INSERT phiên
     */
    private function competingActiveSession(int $conflictingAttempts): object
    {
        $counter = (object) ['attempts' => 0];
        VideoWatchSession::creating(function (VideoWatchSession $session) use ($counter, $conflictingAttempts): void {
            $counter->attempts++;
            if ($counter->attempts <= $conflictingAttempts) {
                DB::table('video_watch_sessions')->insert([
                    'enrollment_id' => $session->enrollment_id,
                    'document_id' => $session->document_id,
                    'session_token' => (string) Str::uuid(),
                    'active_key' => $session->active_key,
                    'status' => VideoWatchSession::STATUS_ACTIVE,
                    'started_at' => now()->format('Y-m-d H:i:s.v'),
                ]);
            }
        });

        return $counter;
    }

    public function test_unique_conflict_on_first_attempt_is_retried_once_and_succeeds(): void
    {
        $first = $this->open();
        $this->travel(5)->seconds();
        $counter = $this->competingActiveSession(conflictingAttempts: 1);

        $outcome = $this->open();

        $this->assertSame(2, $counter->attempts, 'Lần đầu xung đột UNIQUE → thử lại đúng một lần');
        $session = $this->storedSession($outcome);
        $this->assertSame(VideoWatchSession::STATUS_ACTIVE, $session->status);
        $this->assertSame(VideoWatchSession::activeKeyFor($this->enrollment->id, $this->video->document_id), $session->active_key);
        $this->assertSame(VideoWatchSession::STATUS_SUPERSEDED, $this->storedSession($first)->status, 'Phiên cũ bị thay ở lần thử thành công');
        // Không còn dòng đối thủ hay dòng dở dang của lần thử đầu: chỉ phiên cũ (superseded) + phiên mới
        $this->assertSame(2, VideoWatchSession::query()->count());
        $this->assertSame(1, VideoWatchSession::query()->where('status', VideoWatchSession::STATUS_ACTIVE)->count());
        $this->assertSame(0, $this->heartbeatCount());
        $this->assertNull($this->progress());
    }

    public function test_unique_conflict_after_retry_returns_409_video_watch_conflict_without_partial_writes(): void
    {
        $first = $this->open();
        $this->travel(5)->seconds();
        $counter = $this->competingActiveSession(conflictingAttempts: PHP_INT_MAX);

        try {
            $this->open();
            $this->fail('Phải ném CourseRuleException video_watch_conflict.');
        } catch (CourseRuleException $exception) {
            $this->assertSame(CourseRuleException::VIDEO_WATCH_CONFLICT, $exception->errorCode);
            $this->assertSame(409, $exception->status);
            // Ánh xạ API hiện có: render() → 409 { message, code }
            $response = $exception->render();
            $this->assertSame(409, $response->getStatusCode());
            $this->assertSame('video_watch_conflict', $response->getData(true)['code']);
        }

        $this->assertSame(VideoWatchService::UNIQUE_ATTEMPTS, $counter->attempts, 'Thử đúng số lần giới hạn rồi dừng');
        // Cả hai transaction đã rollback: phiên cũ vẫn active (không bị superseded), không có phiên mới/đối thủ, không có nhịp báo
        $this->assertSame(1, VideoWatchSession::query()->count());
        $stored = $this->storedSession($first);
        $this->assertSame(VideoWatchSession::STATUS_ACTIVE, $stored->status);
        $this->assertNull($stored->ended_at);
        $this->assertSame(0, $this->heartbeatCount());
        $this->assertNull($this->progress());
    }

    public function test_session_open_failure_leaves_previous_session_active(): void
    {
        $first = $this->open()->session->session_token;
        VideoWatchSession::creating(fn () => throw new RuntimeException('Lỗi giả lập khi tạo phiên.'));

        try {
            $this->open();
            $this->fail('Phải ném lỗi.');
        } catch (RuntimeException) {
        }

        $this->assertSame(1, VideoWatchSession::query()->count());
        $this->assertSame(VideoWatchSession::STATUS_ACTIVE, VideoWatchSession::query()->where('session_token', $first)->value('status'));
    }
}
