<?php

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseCompletionRequirement;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\Quiz;
use App\Models\Submission;
use App\Models\User;
use App\Services\Learning\LearningAlertService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LEARNING-ALERTS-2 – GET /api/student/learning-alerts (P0: materials_incomplete, required_quiz_missing, low_score,
 * repeated_fail). Dữ liệu thật trong SQLite in-memory (phpunit.xml); không mock evaluator/calculator.
 */
class StudentLearningAlertApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/student/learning-alerts';

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->student = User::factory()->create();
    }

    // ---------------------------------------------------------------- fixtures

    private function as(User $user): static
    {
        // Guard sanctum (RequestGuard) nhớ người dùng giữa các request trong cùng test → quên guard khi đổi người
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function course(string $minScore = '70.00', int $materialPercent = 100, ?string $title = null): Course
    {
        $course = Course::factory()->published()->create($title === null ? [] : ['title' => $title]);
        CourseCompletionRequirement::factory()->for($course)->create([
            'min_final_score' => $minScore,
            'required_learning_material_percent' => $materialPercent,
            'video_watch_threshold_percent' => 80,
        ]);

        return $course;
    }

    private function link(Course $course): CourseDocument
    {
        return CourseDocument::factory()->for($course)->create();
    }

    private function quiz(Course $course, bool $required = true, string $title = 'Quiz chương 1'): Quiz
    {
        $quiz = CourseQuiz::factory()->for($course)->create(['is_required' => $required])->quiz;
        $quiz->forceFill(['title' => $title])->save();

        return $quiz;
    }

    private function enroll(Course $course, ?User $user = null, bool $completed = false): Enrollment
    {
        $factory = Enrollment::factory()->for($user ?? $this->student)->for($course);

        return ($completed ? $factory->completed() : $factory)->create(['enrolled_at' => Carbon::parse('2026-11-10 12:00:00')]);
    }

    private function complete(Enrollment $enrollment, CourseDocument $link): void
    {
        (new EnrollmentDocumentProgress)->forceFill([
            'enrollment_id' => $enrollment->id,
            'document_id' => $link->document_id,
            'is_completed' => true,
            'completion_method' => 'student_confirmation',
            'completed_at' => now(),
        ])->save();
    }

    private function submit(Enrollment $enrollment, Quiz $quiz, string $score, string $at, bool $practice = false): void
    {
        $factory = Submission::factory();
        ($practice ? $factory->practice() : $factory)->create([
            'enrollment_id' => $enrollment->id,
            'quiz_id' => $quiz->id,
            'score' => $score,
            'submitted_at' => Carbon::parse($at),
        ]);
    }

    /**
     * Khóa học có 1 học liệu (đã hoàn thành) + 1 quiz bắt buộc; sinh viên đã đăng ký.
     *
     * @return array{Course, Enrollment, Quiz}
     */
    private function readyCourse(string $minScore = '70.00'): array
    {
        $course = $this->course($minScore);
        $link = $this->link($course);
        $quiz = $this->quiz($course);
        $enrollment = $this->enroll($course);
        $this->complete($enrollment, $link);

        return [$course, $enrollment, $quiz];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function alerts(?User $user = null): array
    {
        return $this->as($user ?? $this->student)->getJson(self::URL)->assertOk()->json('data');
    }

    /**
     * @return list<string>
     */
    private function types(?User $user = null): array
    {
        return array_column($this->alerts($user), 'type');
    }

    private function captureQueries(callable $callback): array
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $callback();

        return $queries;
    }

    // ---------------------------------------------------------------- phân quyền

    public function test_requires_authentication(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_admin_is_forbidden(): void
    {
        $this->as(User::factory()->admin()->create())->getJson(self::URL)->assertForbidden();
    }

    public function test_student_without_enrollments_gets_empty_list(): void
    {
        $this->as($this->student)->getJson(self::URL)->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_student_only_sees_own_alerts_and_other_students_attempts_do_not_count(): void
    {
        [$course, , $quiz] = $this->readyCourse();
        $this->submit(Enrollment::query()->where('user_id', $this->student->id)->firstOrFail(), $quiz, '90.00', '2026-11-20 08:00:00');

        // Sinh viên B: cùng khóa học, trượt 2 lần + một khóa khác thiếu học liệu
        $other = User::factory()->create();
        $otherEnrollment = $this->enroll($course, $other);
        $this->submit($otherEnrollment, $quiz, '10.00', '2026-11-21 08:00:00');
        $this->submit($otherEnrollment, $quiz, '20.00', '2026-11-22 08:00:00');
        $otherCourse = $this->course(title: 'Khóa học của B');
        $this->link($otherCourse);
        $this->quiz($otherCourse);
        $this->enroll($otherCourse, $other);

        $this->assertSame([], $this->alerts());

        $otherAlerts = $this->alerts($other);
        $this->assertNotEmpty($otherAlerts);
        $this->assertContains('repeated_fail', array_column($otherAlerts, 'type'));
        $this->assertContains('required_quiz_missing', array_column($otherAlerts, 'type'));
        $this->assertStringNotContainsString((string) $this->student->email, (string) json_encode($otherAlerts));
    }

    // ---------------------------------------------------------------- materials_incomplete

    public function test_materials_incomplete_when_confirmed_materials_below_threshold(): void
    {
        $course = $this->course(materialPercent: 100);
        $done = $this->link($course);
        $this->link($course);
        $quiz = $this->quiz($course);
        $enrollment = $this->enroll($course);
        $this->complete($enrollment, $done);
        $this->submit($enrollment, $quiz, '90.00', '2026-11-20 08:00:00');

        $alerts = $this->alerts();

        $this->assertSame(['materials_incomplete'], array_column($alerts, 'type'));
        $this->assertSame([
            'completed_count' => 1, 'total_count' => 2, 'percent' => 50, 'required_percent' => 100,
        ], $alerts[0]['data']);
        $this->assertSame('medium', $alerts[0]['severity']);
        $this->assertSame(['type' => 'open_course', 'course_id' => $course->id], $alerts[0]['action']);
    }

    public function test_no_materials_alert_when_threshold_met(): void
    {
        $course = $this->course(materialPercent: 50);
        $done = $this->link($course);
        $this->link($course);
        $quiz = $this->quiz($course);
        $enrollment = $this->enroll($course);
        $this->complete($enrollment, $done);
        $this->submit($enrollment, $quiz, '90.00', '2026-11-20 08:00:00');

        $this->assertSame([], $this->types());
    }

    public function test_materials_added_after_enrollment_are_not_counted(): void
    {
        [$course, $enrollment, $quiz] = $this->readyCourse();
        $this->submit($enrollment, $quiz, '90.00', '2026-11-20 08:00:00');
        $this->link($course); // ngoài progress_scope_link_id của enrollment

        $this->assertSame([], $this->types());
    }

    // ---------------------------------------------------------------- required_quiz_missing

    public function test_required_quiz_missing_until_an_official_attempt_exists(): void
    {
        [$course, $enrollment, $quiz] = $this->readyCourse();

        $alerts = $this->alerts();
        $this->assertSame(['required_quiz_missing'], array_column($alerts, 'type'));
        $this->assertSame(['quizzes' => [['id' => $quiz->id, 'title' => 'Quiz chương 1']]], $alerts[0]['data']);
        $this->assertSame(['type' => 'open_quiz', 'course_id' => $course->id, 'quiz_id' => $quiz->id], $alerts[0]['action']);

        $this->submit($enrollment, $quiz, '90.00', '2026-11-20 08:00:00');
        $this->assertSame([], $this->types());
    }

    public function test_practice_attempt_does_not_satisfy_required_quiz(): void
    {
        [, $enrollment, $quiz] = $this->readyCourse();
        $this->submit($enrollment, $quiz, '90.00', '2026-11-20 08:00:00', practice: true);

        $this->assertSame(['required_quiz_missing'], $this->types());
    }

    public function test_optional_quiz_is_never_reported(): void
    {
        [$course, $enrollment, $required] = $this->readyCourse();
        $optional = $this->quiz($course, required: false, title: 'Quiz tự chọn');
        $this->submit($enrollment, $required, '90.00', '2026-11-20 08:00:00');
        // Quiz tự chọn: chưa làm, rồi trượt hai lần – đều không sinh cảnh báo
        $this->assertSame([], $this->types());

        $this->submit($enrollment, $optional, '10.00', '2026-11-21 08:00:00');
        $this->submit($enrollment, $optional, '20.00', '2026-11-22 08:00:00');
        $this->assertSame([], $this->types());
    }

    // ---------------------------------------------------------------- low_score

    public function test_low_score_uses_final_score_against_min_final_score(): void
    {
        [$course, $enrollment, $quiz] = $this->readyCourse('70.00');
        $this->submit($enrollment, $quiz, '65.50', '2026-11-20 08:00:00');

        $alerts = $this->alerts();

        $this->assertSame(['low_score'], array_column($alerts, 'type'));
        $this->assertSame(['final_score' => '65.50', 'min_final_score' => '70.00'], $alerts[0]['data']);
        $this->assertSame('high', $alerts[0]['severity']);
        $this->assertStringContainsString('trung bình điểm cao nhất của các quiz bắt buộc', $alerts[0]['message']);
        $this->assertSame(['id' => $course->id, 'title' => $course->title], $alerts[0]['course']);
    }

    public function test_no_low_score_at_or_above_threshold(): void
    {
        [, $enrollment, $quiz] = $this->readyCourse('70.00');
        $this->submit($enrollment, $quiz, '70.00', '2026-11-20 08:00:00');

        $this->assertSame([], $this->types());
    }

    public function test_low_score_is_based_on_average_of_best_scores_not_each_quiz(): void
    {
        $course = $this->course('70.00');
        $link = $this->link($course);
        $quizA = $this->quiz($course, title: 'Quiz A');
        $quizB = $this->quiz($course, title: 'Quiz B');
        $enrollment = $this->enroll($course);
        $this->complete($enrollment, $link);
        // A = 60 (dưới 70) nhưng trung bình (60 + 90) / 2 = 75 ≥ 70 → không có low_score
        $this->submit($enrollment, $quizA, '60.00', '2026-11-20 08:00:00');
        $this->submit($enrollment, $quizB, '90.00', '2026-11-20 09:00:00');

        $this->assertSame([], $this->types());
    }

    // ---------------------------------------------------------------- repeated_fail

    public function test_repeated_fail_when_two_latest_official_attempts_fail(): void
    {
        [$course, $enrollment, $quiz] = $this->readyCourse('70.00');
        $this->submit($enrollment, $quiz, '50.00', '2026-11-20 08:00:00');
        $this->submit($enrollment, $quiz, '60.00', '2026-11-21 08:00:00');

        $alerts = $this->alerts();

        $this->assertSame(['repeated_fail', 'low_score'], array_column($alerts, 'type'));
        $this->assertSame([
            'min_final_score' => '70.00',
            'attempts_considered' => 2,
            'quizzes' => [['id' => $quiz->id, 'title' => 'Quiz chương 1', 'recent_scores' => ['60.00', '50.00']]],
        ], $alerts[0]['data']);
        $this->assertSame(['type' => 'open_quiz', 'course_id' => $course->id, 'quiz_id' => $quiz->id], $alerts[0]['action']);
    }

    public function test_no_repeated_fail_when_latest_attempt_passes(): void
    {
        [, $enrollment, $quiz] = $this->readyCourse('70.00');
        $this->submit($enrollment, $quiz, '50.00', '2026-11-20 08:00:00');
        $this->submit($enrollment, $quiz, '60.00', '2026-11-21 08:00:00');
        $this->submit($enrollment, $quiz, '85.00', '2026-11-22 08:00:00');

        $this->assertSame([], $this->types());
    }

    public function test_no_repeated_fail_with_single_failed_attempt(): void
    {
        [, $enrollment, $quiz] = $this->readyCourse('70.00');
        $this->submit($enrollment, $quiz, '50.00', '2026-11-20 08:00:00');

        $this->assertSame(['low_score'], $this->types());
    }

    public function test_practice_attempts_are_ignored_for_repeated_fail(): void
    {
        [, $enrollment, $quiz] = $this->readyCourse('70.00');
        $this->submit($enrollment, $quiz, '90.00', '2026-11-20 08:00:00');
        $this->submit($enrollment, $quiz, '10.00', '2026-11-21 08:00:00', practice: true);
        $this->submit($enrollment, $quiz, '20.00', '2026-11-22 08:00:00', practice: true);

        $this->assertSame([], $this->types());
    }

    // ---------------------------------------------------------------- trạng thái enrollment / khóa học

    public function test_completed_enrollment_has_no_alerts(): void
    {
        $course = $this->course();
        $this->link($course);
        $quiz = $this->quiz($course);
        $enrollment = $this->enroll($course, completed: true);
        $this->submit($enrollment, $quiz, '10.00', '2026-11-20 08:00:00');
        $this->submit($enrollment, $quiz, '20.00', '2026-11-21 08:00:00');

        $this->assertSame([], $this->types());
    }

    public function test_course_without_completion_requirements_has_no_alerts(): void
    {
        $course = Course::factory()->published()->create();
        $this->link($course);
        $this->quiz($course);
        $this->enroll($course);

        $this->assertSame([], $this->types());
    }

    public function test_alerts_are_limited_to_one_per_type_per_course_and_sorted_by_severity(): void
    {
        $course = $this->course('70.00');
        $this->link($course);
        $this->link($course);
        $quizA = $this->quiz($course, title: 'Quiz A');
        $quizB = $this->quiz($course, title: 'Quiz B');
        $quizC = $this->quiz($course, title: 'Quiz C');
        $enrollment = $this->enroll($course);
        foreach ([$quizA, $quizB] as $quiz) {
            $this->submit($enrollment, $quiz, '10.00', '2026-11-20 08:00:00');
            $this->submit($enrollment, $quiz, '20.00', '2026-11-21 08:00:00');
        }

        $alerts = $this->alerts();

        // Quiz C chưa làm → chưa có điểm tổng kết → không có low_score
        $this->assertSame(['repeated_fail', 'required_quiz_missing', 'materials_incomplete'], array_column($alerts, 'type'));
        $this->assertSame([$quizA->id, $quizB->id], array_column($alerts[0]['data']['quizzes'], 'id'));
        $this->assertSame([['id' => $quizC->id, 'title' => 'Quiz C']], $alerts[1]['data']['quizzes']);
        $this->assertStringContainsString('Có 2 quiz bắt buộc', $alerts[0]['message']);
    }

    // ---------------------------------------------------------------- schema, chỉ đọc, hiệu năng

    public function test_response_schema_has_no_personal_or_internal_identifiers(): void
    {
        [, $enrollment, $quiz] = $this->readyCourse('70.00');
        $this->submit($enrollment, $quiz, '50.00', '2026-11-20 08:00:00');
        $this->submit($enrollment, $quiz, '60.00', '2026-11-21 08:00:00');

        $response = $this->as($this->student)->getJson(self::URL)->assertOk();
        foreach ($response->json('data') as $alert) {
            $this->assertSame(['type', 'severity', 'course', 'message', 'data', 'action'], array_keys($alert));
            $this->assertSame(['id', 'title'], array_keys($alert['course']));
            $this->assertContains($alert['severity'], ['high', 'medium']);
            $this->assertNotSame('', $alert['message']);
        }
        $raw = $response->getContent();
        foreach (['user_id', 'enrollment_id', 'email', 'correct_answer', 'selected_answer', 'explanation', $this->student->email] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw);
        }
    }

    public function test_get_does_not_write_to_database(): void
    {
        [, $enrollment, $quiz] = $this->readyCourse();
        $this->submit($enrollment, $quiz, '50.00', '2026-11-20 08:00:00');

        $queries = $this->captureQueries(fn () => $this->alerts());

        $writes = array_filter($queries, fn (string $sql) => preg_match('/^\s*(insert|update|delete|replace|create|alter|drop)\b/i', $sql) === 1);
        $this->assertSame([], array_values($writes));
    }

    public function test_query_count_is_linear_in_enrollments_and_independent_of_attempts_and_materials(): void
    {
        $makeCourse = function (int $materials, int $attempts): void {
            $course = $this->course('70.00');
            $links = [];
            for ($i = 0; $i < $materials; $i++) {
                $links[] = $this->link($course);
            }
            $quiz = $this->quiz($course);
            $enrollment = $this->enroll($course);
            $this->complete($enrollment, $links[0]);
            for ($i = 0; $i < $attempts; $i++) {
                $this->submit($enrollment, $quiz, '40.00', '2026-11-2'.($i % 9).' 08:00:00');
            }
        };

        $makeCourse(1, 2);
        $one = count($this->captureQueries(fn () => $this->alerts()));

        $makeCourse(5, 8);
        $makeCourse(5, 8);
        $three = count($this->captureQueries(fn () => $this->alerts()));

        // Phần cố định dùng chung; mỗi enrollment thêm chỉ phần evaluator (không phụ thuộc số học liệu/bài nộp)
        $perEnrollment = intdiv($three - $one, 2);
        $this->assertLessThanOrEqual(6, $perEnrollment, "Mỗi enrollment thêm {$perEnrollment} truy vấn");
        $this->assertSame($three - $one, 2 * $perEnrollment);
    }

    public function test_service_ignores_users_other_than_the_given_one(): void
    {
        $other = User::factory()->create();
        [$course] = $this->readyCourse();
        $this->enroll($course, $other);

        // Sinh viên chính đã hoàn thành học liệu; B thì chưa – kết quả của B chỉ dựa trên enrollment của B
        $alerts = app(LearningAlertService::class)->forStudent($other);

        $this->assertSame(['required_quiz_missing', 'materials_incomplete'], array_column($alerts, 'type'));
        $this->assertSame(0, $alerts[1]['data']['completed_count']);
        $this->assertSame(['required_quiz_missing'], array_column(app(LearningAlertService::class)->forStudent($this->student), 'type'));
    }
}
