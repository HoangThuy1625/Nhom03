<?php

namespace Tests\Feature\Student;

use App\Enums\EnrollmentStatus;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\User;
use App\Models\VideoWatchHeartbeat;
use App\Models\VideoWatchSession;
use Carbon\Carbon;
use Database\Factories\VideoWatchSessionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Certificates\Concerns\BuildsCompletableCourse;
use Tests\TestCase;

/**
 * P0.5c V-3B-3 – API theo dõi xem video của sinh viên (mở phiên, nhịp báo, đóng phiên) qua HTTP thật trên SQLite
 * in-memory. Nghiệp vụ chi tiết đã có ở VideoWatchServiceTest; ở đây kiểm tra route, xác thực, quyền, validation,
 * hợp đồng phản hồi và mã lỗi. Không chứng minh khóa dòng/tranh chấp của MySQL.
 */
class StudentVideoWatchApiTest extends TestCase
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
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/courses']);
        $this->student = User::factory()->create();
        $this->course = Course::factory()->published()->create();
        $this->requirements('70.00', 100);
        $this->video = VideoWatchSessionFactory::videoMaterialFor($this->course->id, self::DURATION);
        $this->enrollment = $this->enroll();
    }

    // ---------------------------------------------------------------- helpers

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function base(?CourseDocument $link = null, ?int $courseId = null): string
    {
        $link ??= $this->video;

        return '/api/student/courses/'.($courseId ?? $link->course_id).'/materials/'.$link->document_id.'/watch-sessions';
    }

    private function open(?CourseDocument $link = null, ?User $user = null, ?int $courseId = null): TestResponse
    {
        return $this->as($user ?? $this->student)->postJson($this->base($link, $courseId));
    }

    private function token(?User $user = null, ?CourseDocument $link = null): string
    {
        return $this->open($link, $user)->assertCreated()->json('data.session_token');
    }

    private function beat(string $token, array $payload, int $advanceSeconds = 15, ?CourseDocument $link = null, ?User $user = null): TestResponse
    {
        if ($advanceSeconds > 0) {
            $this->travel($advanceSeconds)->seconds();
        }

        return $this->as($user ?? $this->student)->postJson($this->base($link)."/{$token}/heartbeats", $payload);
    }

    private function close(string $token, array $payload = [], int $advanceSeconds = 0, ?CourseDocument $link = null): TestResponse
    {
        if ($advanceSeconds > 0) {
            $this->travel($advanceSeconds)->seconds();
        }

        return $this->as($this->student)->postJson($this->base($link)."/{$token}/close", $payload);
    }

    private static function segment(int $sequence, int|float|null $from, int|float|null $to, string $state = 'playing'): array
    {
        return ['sequence_no' => $sequence, 'player_state' => $state, 'from_seconds' => $from, 'to_seconds' => $to];
    }

    private function assertRule(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status)->assertJsonPath('code', $code);
    }

    private function heartbeatCount(): int
    {
        return VideoWatchHeartbeat::query()->count();
    }

    private function progress(): ?EnrollmentDocumentProgress
    {
        return EnrollmentDocumentProgress::query()
            ->where('enrollment_id', $this->enrollment->id)
            ->where('document_id', $this->video->document_id)
            ->first();
    }

    private function retire(CourseDocument $link): void
    {
        $link->forceFill([
            'retired_at' => now(),
            'retired_by' => User::factory()->admin()->create()->id,
            'retired_reason' => 'Kiểm thử',
        ])->save();
    }

    // ---------------------------------------------------------------- routing và xác thực

    public function test_routes_are_registered_with_student_middleware_and_separate_throttles(): void
    {
        $expected = [
            'student.courses.materials.watch-sessions.store' => [
                'api/student/courses/{course}/materials/{document}/watch-sessions', 'throttle:20,1,video-watch-open',
            ],
            'student.courses.materials.watch-sessions.heartbeats.store' => [
                'api/student/courses/{course}/materials/{document}/watch-sessions/{token}/heartbeats', 'throttle:60,1,video-watch-beat',
            ],
            'student.courses.materials.watch-sessions.close' => [
                'api/student/courses/{course}/materials/{document}/watch-sessions/{token}/close', 'throttle:60,1,video-watch-beat',
            ],
        ];

        foreach ($expected as $name => [$uri, $throttle]) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertSame(['POST'], $route->methods());
            $this->assertSame($uri, $route->uri());
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth:sanctum', $middleware);
            $this->assertContains('role:student', $middleware);
            $this->assertContains($throttle, $middleware);
        }
    }

    public function test_guest_gets_401_and_admin_gets_403(): void
    {
        $token = (string) Str::uuid();
        $urls = [$this->base(), $this->base()."/{$token}/heartbeats", $this->base()."/{$token}/close"];
        $admin = User::factory()->admin()->create();

        foreach ($urls as $url) {
            $this->app['auth']->forgetGuards();
            $this->postJson($url, self::segment(1, 0, 15))->assertUnauthorized();
            $this->as($admin)->postJson($url, self::segment(1, 0, 15))->assertForbidden();
        }
        $this->assertSame(0, VideoWatchSession::query()->count());
    }

    public function test_non_uuid_token_does_not_match_route(): void
    {
        $this->token();

        $this->beat('123', self::segment(1, 0, 15))->assertNotFound();
        $this->close('not-a-uuid')->assertNotFound();
        $this->assertSame(0, $this->heartbeatCount());
    }

    public function test_open_throttle_is_independent_from_heartbeat_and_other_routes(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $token = $this->open()->assertCreated()->json('data.session_token');
        }
        $this->open()->assertStatus(429);

        // Bộ đếm nhịp báo và bộ đếm chung của route không đặt tên vẫn còn nguyên
        $this->beat($token, self::segment(1, 0, 15))->assertOk();
        $document = $this->link();
        $this->as($this->student)
            ->postJson("/api/student/courses/{$this->course->id}/materials/{$document->document_id}/completion")
            ->assertStatus(201);
    }

    public function test_heartbeat_throttle_is_independent_from_open(): void
    {
        $token = $this->token();
        for ($i = 1; $i <= 60; $i++) {
            $this->beat($token, self::segment(1, 0, 1), 0)->assertOk();
        }
        $this->beat($token, self::segment(2, 1, 2), 0)->assertStatus(429);

        $this->open()->assertCreated();
    }

    // ---------------------------------------------------------------- open

    public function test_open_returns_201_with_exact_contract(): void
    {
        $response = $this->open()->assertCreated();

        $data = $response->json('data');
        $this->assertSame(
            ['session_token', 'heartbeat_interval_seconds', 'expires_after_seconds', 'max_playback_rate', 'video', 'progress'],
            array_keys($data),
        );
        $this->assertTrue(Str::isUuid($data['session_token']));
        $this->assertSame(15, $data['heartbeat_interval_seconds']);
        $this->assertSame(45, $data['expires_after_seconds']);
        $this->assertSame(2, $data['max_playback_rate']);
        $this->assertSame(['video_id', 'duration_seconds'], array_keys($data['video']));
        $this->assertSame(self::DURATION, $data['video']['duration_seconds']);
        $this->assertSame([
            'watched_seconds' => 0,
            'progress_percent' => 0,
            'threshold_percent' => 80,
            'is_completed' => false,
            'counts_toward_progress' => true,
            'resume_position_seconds' => null,
        ], $data['progress']);

        $body = $response->getContent();
        foreach (['video_url', 'youtube.com', 'active_key', 'enrollment_id', 'user_id', 'session_id', '"id"'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body);
        }
        $this->assertSame(
            VideoWatchSession::query()->sole()->session_token,
            $data['session_token'],
        );
    }

    public function test_open_with_wrong_course_or_document_returns_404(): void
    {
        $otherCourse = Course::factory()->published()->create();
        $foreignVideo = VideoWatchSessionFactory::videoMaterialFor($otherCourse->id);

        $this->open($foreignVideo)->assertNotFound(); // không đăng ký khóa học kia
        $this->open($foreignVideo, courseId: $this->course->id)->assertNotFound(); // học liệu không thuộc khóa học
        $this->as($this->student)->postJson("/api/student/courses/{$this->course->id}/materials/999999/watch-sessions")->assertNotFound();
        $this->as($this->student)->postJson('/api/student/courses/999999/materials/'.$this->video->document_id.'/watch-sessions')->assertNotFound();
        $this->assertSame(0, VideoWatchSession::query()->count());
    }

    public function test_open_without_own_enrollment_returns_404(): void
    {
        $outsider = User::factory()->create();

        $this->open(user: $outsider)->assertNotFound()->assertJsonPath('message', 'Không tìm thấy học liệu.');
        $this->assertSame(0, VideoWatchSession::query()->count());
    }

    public function test_open_non_video_material_returns_422(): void
    {
        $document = $this->link();

        $this->assertRule($this->open($document), 422, 'course_material_not_video');
    }

    public function test_open_on_completed_enrollment_returns_409(): void
    {
        $this->enrollment->forceFill(['status' => EnrollmentStatus::Completed, 'completed_at' => now()])->save();

        $this->assertRule($this->open(), 409, 'enrollment_completed');
        $this->assertSame(0, VideoWatchSession::query()->count());
    }

    public function test_open_on_retired_link_returns_409_for_earlier_enrollment(): void
    {
        $this->travel(1)->seconds();
        $this->retire($this->video);

        $this->assertRule($this->open(), 409, 'course_material_retired');
    }

    public function test_open_on_retired_link_returns_404_for_later_enrollment(): void
    {
        $this->retire($this->video);
        $this->travel(1)->seconds();
        $late = User::factory()->create();
        $this->enroll($late);

        $this->open(user: $late)->assertNotFound();
    }

    public function test_open_without_completion_requirements_returns_409(): void
    {
        $course = Course::factory()->published()->create();
        $link = VideoWatchSessionFactory::videoMaterialFor($course->id);
        $this->enroll(course: $course);

        $this->assertRule($this->open($link), 409, 'course_completion_requirements_missing');
    }

    // ---------------------------------------------------------------- heartbeat

    public function test_heartbeat_results_and_contract(): void
    {
        $token = $this->token();

        $accepted = $this->beat($token, self::segment(1, 0, 15.4))->assertOk();
        $this->assertSame(['result', 'credited_seconds', 'completed_now', 'progress'], array_keys($accepted->json('data')));
        $accepted->assertJsonPath('data.result', 'accepted')
            ->assertJsonPath('data.credited_seconds', 15)
            ->assertJsonPath('data.completed_now', false)
            ->assertJsonPath('data.progress.watched_seconds', 15)
            ->assertJsonPath('data.progress.progress_percent', 15)
            ->assertJsonPath('data.progress.resume_position_seconds', 15);
        $this->assertStringNotContainsString($token, $accepted->getContent(), 'Nhịp báo không trả lại token');

        $this->beat($token, self::segment(2, 15, 60))->assertOk()
            ->assertJsonPath('data.result', 'clamped')->assertJsonPath('data.credited_seconds', 32);

        $this->beat($token, self::segment(3, 50, 40))->assertOk()
            ->assertJsonPath('data.result', 'rejected')->assertJsonPath('data.credited_seconds', 0);

        $this->beat($token, self::segment(4, null, null, 'paused'))->assertOk()
            ->assertJsonPath('data.result', 'keepalive')->assertJsonPath('data.credited_seconds', 0);

        $this->beat($token, self::segment(4, null, null, 'paused'))->assertOk()
            ->assertJsonPath('data.result', 'duplicate')->assertJsonPath('data.progress.watched_seconds', 47);

        $this->assertSame(4, $this->heartbeatCount());
        $this->assertSame([[0, 47]], $this->progress()->watched_segments);
    }

    public function test_heartbeat_reaching_threshold_reports_completion(): void
    {
        $token = $this->token();
        $this->beat($token, self::segment(1, 0, 60), 30)->assertOk();

        $this->beat($token, self::segment(2, 60, 85), 30)->assertOk()
            ->assertJsonPath('data.completed_now', true)
            ->assertJsonPath('data.progress.is_completed', true)
            ->assertJsonPath('data.progress.progress_percent', 85);
        $this->assertSame('watch_time', $this->progress()->completion_method);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidHeartbeats(): array
    {
        $ok = ['sequence_no' => 1, 'player_state' => 'playing', 'from_seconds' => 0, 'to_seconds' => 15];

        return [
            'thiếu sequence_no' => [array_diff_key($ok, ['sequence_no' => 0]), 'sequence_no'],
            'sequence_no = 0' => [['sequence_no' => 0] + $ok, 'sequence_no'],
            'sequence_no quá lớn' => [['sequence_no' => 1000001] + $ok, 'sequence_no'],
            'sequence_no là chuỗi' => [['sequence_no' => '1'] + $ok, 'sequence_no'],
            'sequence_no thập phân' => [['sequence_no' => 1.5] + $ok, 'sequence_no'],
            'sequence_no boolean' => [['sequence_no' => true] + $ok, 'sequence_no'],
            'thiếu player_state' => [array_diff_key($ok, ['player_state' => 0]), 'player_state'],
            'player_state lạ' => [['player_state' => 'rewinding'] + $ok, 'player_state'],
            'player_state là số' => [['player_state' => 5] + $ok, 'player_state'],
            'chỉ có from' => [array_diff_key($ok, ['to_seconds' => 0]), 'to_seconds'],
            'chỉ có to' => [array_diff_key($ok, ['from_seconds' => 0]), 'from_seconds'],
            'from null, to có' => [['from_seconds' => null] + $ok, 'from_seconds'],
            'from âm' => [['from_seconds' => -1] + $ok, 'from_seconds'],
            'to vượt 14.400' => [['to_seconds' => 14400.001] + $ok, 'to_seconds'],
            'to quá lớn' => [['to_seconds' => 99999] + $ok, 'to_seconds'],
            'quá 3 chữ số thập phân' => [['to_seconds' => 15.1234] + $ok, 'to_seconds'],
            'vị trí không phải số' => [['from_seconds' => 'abc'] + $ok, 'from_seconds'],
            'vị trí boolean' => [['from_seconds' => true] + $ok, 'from_seconds'],
            'gửi credited_seconds' => [['credited_seconds' => 999] + $ok, 'credited_seconds'],
            'gửi elapsed_ms' => [['elapsed_ms' => 60000] + $ok, 'elapsed_ms'],
            'gửi watched_seconds' => [['watched_seconds' => 100] + $ok, 'watched_seconds'],
            'gửi progress_percent' => [['progress_percent' => 100] + $ok, 'progress_percent'],
            'gửi is_completed' => [['is_completed' => true] + $ok, 'is_completed'],
            'gửi received_at' => [['received_at' => '2026-12-03 10:00:00'] + $ok, 'received_at'],
        ];
    }

    #[DataProvider('invalidHeartbeats')]
    public function test_invalid_heartbeat_is_rejected_without_writes(array $payload, string $field): void
    {
        $token = $this->token();

        $this->beat($token, $payload)->assertUnprocessable()->assertJsonValidationErrors([$field]);
        $this->assertSame(0, $this->heartbeatCount());
        $this->assertNull($this->progress());
        $this->assertSame(0, VideoWatchSession::query()->where('session_token', $token)->value('last_sequence_no'));
    }

    public function test_valid_boundary_positions_are_accepted(): void
    {
        $token = $this->token();

        $this->beat($token, self::segment(1, 0, 14400))->assertOk()->assertJsonPath('data.credited_seconds', 32);
        $this->beat($token, self::segment(2, 10.125, 20.5))->assertOk();
        $this->assertSame('10.125', VideoWatchHeartbeat::query()->where('sequence_no', 2)->value('reported_from_seconds'));
    }

    public function test_unknown_extra_fields_are_ignored(): void
    {
        $token = $this->token();
        $other = User::factory()->create();

        $this->beat($token, self::segment(1, 0, 15) + [
            'user_id' => $other->id,
            'enrollment_id' => 999,
            'session_token' => (string) Str::uuid(),
            'document_id' => 999,
        ])->assertOk()->assertJsonPath('data.credited_seconds', 15);

        $this->assertSame((int) $this->enrollment->id, (int) EnrollmentDocumentProgress::query()->sole()->enrollment_id);
    }

    public function test_heartbeat_with_wrong_or_foreign_token_returns_404(): void
    {
        $this->token();
        $other = User::factory()->create();
        $this->enroll($other);
        $foreign = $this->token($other);
        $secondVideo = VideoWatchSessionFactory::videoMaterialFor($this->course->id);
        $otherDocumentToken = $this->token(link: $secondVideo);

        $this->beat($foreign, self::segment(1, 0, 15), 0)->assertNotFound();
        $this->beat((string) Str::uuid(), self::segment(1, 0, 15), 0)->assertNotFound();
        $this->beat($otherDocumentToken, self::segment(1, 0, 15), 0)->assertNotFound(); // token của video khác
        $this->beat($foreign, self::segment(1, 0, 15), 15, user: $other)->assertOk(); // chủ sở hữu thật vẫn dùng được

        $this->assertSame(1, $this->heartbeatCount());
    }

    public function test_heartbeat_on_inactive_sessions_returns_409(): void
    {
        $superseded = $this->token();
        $ended = $this->token();
        $this->assertRule($this->beat($superseded, self::segment(1, 0, 15)), 409, 'video_watch_session_superseded');

        $this->close($ended)->assertOk();
        $this->assertRule($this->beat($ended, self::segment(1, 0, 15)), 409, 'video_watch_session_ended');

        $expired = $this->token();
        $this->assertRule($this->beat($expired, self::segment(1, 0, 15), 46), 409, 'video_watch_session_expired');
        $this->assertSame(VideoWatchSession::STATUS_EXPIRED, VideoWatchSession::query()->where('session_token', $expired)->value('status'));

        $this->assertSame(0, $this->heartbeatCount());
    }

    public function test_heartbeat_after_enrollment_completed_or_link_retired_returns_409(): void
    {
        $token = $this->token();
        $this->travel(1)->seconds(); // ngừng sử dụng SAU khi đăng ký → sinh viên vẫn xem được (policy), nhưng không ghi nhận
        $this->retire($this->video);
        $this->assertRule($this->beat($token, self::segment(1, 0, 15)), 409, 'course_material_retired');

        $course = Course::factory()->published()->create();
        $this->requirements(course: $course);
        $link = VideoWatchSessionFactory::videoMaterialFor($course->id);
        $enrollment = $this->enroll(course: $course);
        $other = $this->token(link: $link);
        $enrollment->forceFill(['status' => EnrollmentStatus::Completed, 'completed_at' => now()])->save();
        $this->assertRule($this->beat($other, self::segment(1, 0, 15), link: $link), 409, 'enrollment_completed');

        $this->assertSame(0, $this->heartbeatCount());
    }

    // ---------------------------------------------------------------- close

    public function test_close_with_empty_body(): void
    {
        $token = $this->token();

        $response = $this->close($token)->assertOk();
        $this->assertSame(['status', 'credited_seconds', 'progress'], array_keys($response->json('data')));
        $response->assertJsonPath('data.status', 'ended')->assertJsonPath('data.credited_seconds', 0);
        $this->assertStringNotContainsString($token, $response->getContent());
        $this->assertSame(VideoWatchSession::STATUS_ENDED, VideoWatchSession::query()->where('session_token', $token)->value('status'));
    }

    public function test_close_with_final_segment_and_repeat_is_idempotent(): void
    {
        $token = $this->token();

        $this->close($token, self::segment(1, 0, 15, 'ended'), 15)->assertOk()
            ->assertJsonPath('data.status', 'ended')
            ->assertJsonPath('data.credited_seconds', 15)
            ->assertJsonPath('data.progress.watched_seconds', 15);

        $this->close($token, self::segment(1, 0, 15, 'ended'), 5)->assertOk()
            ->assertJsonPath('data.status', 'ended')->assertJsonPath('data.credited_seconds', 0);
        $this->close($token)->assertOk()->assertJsonPath('data.status', 'ended');

        $this->assertSame(1, $this->heartbeatCount());
        $this->assertSame(15, $this->progress()->watched_seconds);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidCloses(): array
    {
        return [
            'đoạn cuối thiếu sequence_no' => [['player_state' => 'ended', 'from_seconds' => 0, 'to_seconds' => 15], 'sequence_no'],
            'chỉ có vị trí' => [['from_seconds' => 0, 'to_seconds' => 15], 'sequence_no'],
            'thiếu player_state' => [['sequence_no' => 1, 'from_seconds' => 0, 'to_seconds' => 15], 'player_state'],
            'thiếu to' => [['sequence_no' => 1, 'player_state' => 'ended', 'from_seconds' => 0], 'to_seconds'],
            'sequence_no là chuỗi' => [['sequence_no' => '1', 'player_state' => 'ended'], 'sequence_no'],
            'player_state lạ' => [['sequence_no' => 1, 'player_state' => 'stopped'], 'player_state'],
            'quá 3 chữ số thập phân' => [['sequence_no' => 1, 'player_state' => 'ended', 'from_seconds' => 0, 'to_seconds' => 1.0001], 'to_seconds'],
            'gửi credited_seconds' => [['credited_seconds' => 50], 'credited_seconds'],
        ];
    }

    #[DataProvider('invalidCloses')]
    public function test_invalid_close_payload_is_rejected_and_session_stays_active(array $payload, string $field): void
    {
        $token = $this->token();

        $this->close($token, $payload, 15)->assertUnprocessable()->assertJsonValidationErrors([$field]);
        $this->assertSame(VideoWatchSession::STATUS_ACTIVE, VideoWatchSession::query()->where('session_token', $token)->value('status'));
        $this->assertSame(0, $this->heartbeatCount());
    }

    public function test_close_with_wrong_token_returns_404(): void
    {
        $token = $this->token();

        $this->close((string) Str::uuid())->assertNotFound();
        $this->assertSame(VideoWatchSession::STATUS_ACTIVE, VideoWatchSession::query()->where('session_token', $token)->value('status'));
    }

    public function test_close_after_superseded_or_expired_does_not_credit(): void
    {
        $first = $this->token();
        $this->token();
        $this->close($first, self::segment(1, 0, 15, 'ended'), 15)->assertOk()
            ->assertJsonPath('data.status', 'superseded')->assertJsonPath('data.credited_seconds', 0);

        $expired = $this->token();
        $this->close($expired, self::segment(1, 0, 15, 'ended'), 50)->assertOk()
            ->assertJsonPath('data.status', 'expired')->assertJsonPath('data.credited_seconds', 0);

        $this->assertSame(0, $this->heartbeatCount());
        $this->assertNull($this->progress());
    }
}
