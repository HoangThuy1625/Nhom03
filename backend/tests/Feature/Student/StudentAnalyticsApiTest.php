<?php

namespace Tests\Feature\Student;

use App\Enums\LearningGoalStatus;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\LearningGoal;
use App\Models\Submission;
use App\Models\User;
use App\Models\VideoWatchSession;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * ANALYTICS-GOALS-A – GET /api/student/analytics (thống kê cá nhân, chỉ đọc). Dữ liệu thật trong SQLite in-memory.
 */
class StudentAnalyticsApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/student/analytics';

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Document::STORAGE_DISK);
        // 07/12/2026 10:00 giờ Việt Nam
        Carbon::setTestNow(Carbon::parse('2026-12-07 03:00:00', 'UTC'));
        $this->student = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function complete(Enrollment $enrollment, CourseDocument $link, string $at): void
    {
        (new EnrollmentDocumentProgress)->forceFill([
            'enrollment_id' => $enrollment->id,
            'document_id' => $link->document_id,
            'is_completed' => true,
            'completion_method' => 'student_confirmation',
            'completed_at' => Carbon::parse($at, 'UTC'),
        ])->save();
    }

    private function submit(Enrollment $enrollment, int $quizId, string $score, string $at, bool $practice = false, int $seconds = 120): Submission
    {
        $factory = Submission::factory();

        return ($practice ? $factory->practice() : $factory)->create([
            'enrollment_id' => $enrollment->id,
            'quiz_id' => $quizId,
            'score' => $score,
            'time_spent_seconds' => $seconds,
            'submitted_at' => Carbon::parse($at, 'UTC'),
        ]);
    }

    public function test_guest_and_admin_are_rejected(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->as(User::factory()->admin()->create())->getJson(self::URL)->assertForbidden();
    }

    public function test_new_student_gets_empty_statistics(): void
    {
        $response = $this->as($this->student)->getJson(self::URL)->assertOk();

        $response->assertJsonPath('data.courses', ['enrolled' => 0, 'in_progress' => 0, 'completed' => 0])
            ->assertJsonPath('data.materials', ['completed' => 0, 'total' => 0])
            ->assertJsonPath('data.quizzes.attempts', 0)
            ->assertJsonPath('data.quizzes.average_score', null)
            ->assertJsonPath('data.quizzes.best_score', null)
            ->assertJsonPath('data.certificates.issued', 0)
            ->assertJsonPath('data.study_time.total_seconds', 0)
            ->assertJsonPath('data.score_history', [])
            ->assertJsonPath('data.course_progress', [])
            ->assertJsonPath('data.goals', ['in_progress' => 0, 'done' => 0, 'cancelled' => 0, 'overdue' => 0]);

        $activity = $response->json('data.activity');
        $this->assertCount(7, $activity);
        $this->assertSame('2026-12-01', $activity[0]['date']);
        $this->assertSame('2026-12-07', $activity[6]['date']);
        $this->assertSame(['date' => '2026-12-07', 'quiz_attempts' => 0, 'materials_completed' => 0, 'study_seconds' => 0], $activity[6]);
    }

    public function test_aggregates_only_own_data(): void
    {
        // Khóa A: 2 học liệu (hoàn thành 1), quiz bắt buộc, 2 bài official + 1 practice
        $courseA = Course::factory()->published()->create(['title' => 'Khóa A']);
        $linkA1 = CourseDocument::factory()->for($courseA)->create();
        CourseDocument::factory()->for($courseA)->create();
        $quizA = CourseQuiz::factory()->for($courseA)->create()->quiz;
        $quizA->forceFill(['title' => 'Quiz A'])->save();
        $enrollmentA = Enrollment::factory()->for($this->student)->for($courseA)->create(['enrolled_at' => Carbon::parse('2026-11-20')]);
        $this->complete($enrollmentA, $linkA1, '2026-12-06 18:00:00'); // 07/12 01:00 giờ VN

        $this->submit($enrollmentA, $quizA->id, '40.00', '2026-11-25 03:00:00', seconds: 60);
        $this->submit($enrollmentA, $quizA->id, '90.00', '2026-12-05 03:00:00', seconds: 100);
        $this->submit($enrollmentA, $quizA->id, '100.00', '2026-12-06 16:59:59', practice: true, seconds: 40); // 06/12 23:59 VN

        // Khóa B: đã hoàn thành, có chứng chỉ issued và một chứng chỉ không tính vì bị thu hồi ở khóa khác
        $courseB = Course::factory()->published()->create(['title' => 'Khóa B']);
        $linkB = CourseDocument::factory()->for($courseB)->create();
        $enrollmentB = Enrollment::factory()->for($this->student)->for($courseB)->completed()->create(['enrolled_at' => Carbon::parse('2026-11-01')]);
        $this->complete($enrollmentB, $linkB, '2026-11-02 03:00:00');
        Certificate::factory()->create(['enrollment_id' => $enrollmentB->id]);

        // Video: 300 giây được ghi nhận hôm nay
        VideoWatchSession::factory()->ended()->create([
            'enrollment_id' => $enrollmentA->id,
            'started_at' => Carbon::parse('2026-12-07 02:00:00', 'UTC'),
            'credited_seconds' => 300,
        ]);

        // Mục tiêu: 1 đang làm quá hạn, 1 đang làm còn hạn, 1 đã xong
        LearningGoal::factory()->for($this->student)->create(['start_date' => '2026-11-01', 'end_date' => '2026-12-06']);
        LearningGoal::factory()->for($this->student)->create(['start_date' => '2026-12-01', 'end_date' => '2026-12-31']);
        LearningGoal::factory()->for($this->student)->status(LearningGoalStatus::Done)->create();

        // Dữ liệu của sinh viên khác – không được tính
        $other = User::factory()->create();
        $otherEnrollment = Enrollment::factory()->for($other)->for($courseA)->create();
        $this->submit($otherEnrollment, $quizA->id, '10.00', '2026-12-07 01:00:00');
        LearningGoal::factory()->for($other)->create();
        Certificate::factory()->create();

        $response = $this->as($this->student)->getJson(self::URL)->assertOk();

        $response->assertJsonPath('data.courses', ['enrolled' => 2, 'in_progress' => 1, 'completed' => 1])
            ->assertJsonPath('data.materials', ['completed' => 2, 'total' => 3])
            ->assertJsonPath('data.quizzes.attempts', 3)
            ->assertJsonPath('data.quizzes.official_attempts', 2)
            ->assertJsonPath('data.quizzes.practice_attempts', 1)
            ->assertJsonPath('data.quizzes.average_score', 65)
            ->assertJsonPath('data.quizzes.best_score', 90)
            ->assertJsonPath('data.certificates.issued', 1)
            ->assertJsonPath('data.study_time', ['quiz_seconds' => 200, 'video_seconds' => 300, 'total_seconds' => 500])
            ->assertJsonPath('data.goals', ['in_progress' => 2, 'done' => 1, 'cancelled' => 0, 'overdue' => 1]);

        $history = $response->json('data.score_history');
        $this->assertSame([40, 90, 100], array_map(fn ($h) => (int) $h['score'], $history));
        $this->assertSame(['official', 'official', 'practice'], array_column($history, 'attempt_type'));
        $this->assertSame(['id' => $quizA->id, 'title' => 'Quiz A'], $history[0]['quiz']);
        $this->assertSame(['id' => $courseA->id, 'title' => 'Khóa A'], $history[0]['course']);

        $activity = collect($response->json('data.activity'))->keyBy('date');
        $this->assertSame(['date' => '2026-12-05', 'quiz_attempts' => 1, 'materials_completed' => 0, 'study_seconds' => 100], $activity['2026-12-05']);
        $this->assertSame(['date' => '2026-12-06', 'quiz_attempts' => 1, 'materials_completed' => 0, 'study_seconds' => 40], $activity['2026-12-06']);
        $this->assertSame(['date' => '2026-12-07', 'quiz_attempts' => 0, 'materials_completed' => 1, 'study_seconds' => 300], $activity['2026-12-07']);

        $progress = collect($response->json('data.course_progress'))->keyBy('course.id');
        $this->assertSame(50, $progress[$courseA->id]['material_percent']);
        $this->assertEquals(90, $progress[$courseA->id]['best_score']);
        $this->assertSame(2, $progress[$courseA->id]['official_attempts']);
        $this->assertSame('in_progress', $progress[$courseA->id]['status']);
        $this->assertSame(100, $progress[$courseB->id]['material_percent']);
        $this->assertNull($progress[$courseB->id]['best_score']);
        $this->assertSame('completed', $progress[$courseB->id]['status']);

        $this->assertStringNotContainsString('certificate_code', $response->getContent());
        $this->assertStringNotContainsString('user_id', $response->getContent());
    }

    public function test_is_read_only_and_query_count_is_constant(): void
    {
        $course = Course::factory()->published()->create();
        $quiz = CourseQuiz::factory()->for($course)->create()->quiz;
        $enrollment = Enrollment::factory()->for($this->student)->for($course)->create();
        $this->submit($enrollment, $quiz->id, '80.00', '2026-12-06 03:00:00');

        $recording = false;
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$recording, &$queries) {
            if ($recording) {
                $queries[] = $query->sql;
            }
        });
        $count = function () use (&$recording, &$queries): int {
            $queries = [];
            $recording = true;
            $this->as($this->student)->getJson(self::URL)->assertOk();
            $recording = false;
            foreach ($queries as $sql) {
                $this->assertMatchesRegularExpression('/^\s*select/i', $sql, 'Analytics chỉ được đọc: '.$sql);
            }

            return count($queries);
        };
        $before = $count();

        foreach (range(1, 3) as $i) {
            $c = Course::factory()->published()->create();
            $q = CourseQuiz::factory()->for($c)->create()->quiz;
            $e = Enrollment::factory()->for($this->student)->for($c)->create();
            $this->submit($e, $q->id, '70.00', '2026-12-06 04:00:00');
        }

        $this->assertSame($before, $count());
    }
}
