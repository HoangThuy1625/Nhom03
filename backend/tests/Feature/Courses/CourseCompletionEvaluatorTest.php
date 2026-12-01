<?php

namespace Tests\Feature\Courses;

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
use App\Services\Courses\CompletionEvaluation;
use App\Services\Courses\CourseCompletionEvaluator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P0.3-3A – xét điều kiện hoàn thành khóa học (ERD_DATABASE_STATUS.md mục 4.8). Evaluator chỉ đọc; tiến độ học liệu
 * dùng lại EnrollmentProgressCalculator (C1). Chỉ SQLite in-memory (phpunit.xml).
 */
class CourseCompletionEvaluatorTest extends TestCase
{
    use RefreshDatabase;

    private CourseCompletionEvaluator $evaluator;

    private User $student;

    private Course $course;

    private Carbon $enrolledAt;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->evaluator = app(CourseCompletionEvaluator::class);
        $this->student = User::factory()->create();
        $this->course = Course::factory()->published()->create();
        $this->enrolledAt = Carbon::parse('2026-11-10 12:00:00');
    }

    // ---------------------------------------------------------------- fixtures

    private function requirements(string $minScore = '70.00', int $materialPercent = 100): void
    {
        CourseCompletionRequirement::factory()->for($this->course)->create([
            'min_final_score' => $minScore,
            'required_learning_material_percent' => $materialPercent,
            'video_watch_threshold_percent' => 80,
        ]);
    }

    private function link(): CourseDocument
    {
        return CourseDocument::factory()->for($this->course)->create();
    }

    private function quiz(bool $required = true): Quiz
    {
        return CourseQuiz::factory()->for($this->course)->create(['is_required' => $required])->quiz;
    }

    private function enroll(?User $user = null): Enrollment
    {
        return Enrollment::factory()->for($user ?? $this->student)->for($this->course)
            ->create(['enrolled_at' => $this->enrolledAt]);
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

    private function submit(Enrollment $enrollment, Quiz $quiz, string $score, bool $practice = false): void
    {
        $factory = Submission::factory();
        ($practice ? $factory->practice() : $factory)->create([
            'enrollment_id' => $enrollment->id,
            'quiz_id' => $quiz->id,
            'score' => $score,
        ]);
    }

    /**
     * Khóa học 1 học liệu (đã hoàn thành) + 1 quiz bắt buộc; trả về [enrollment, quiz].
     *
     * @return array{Enrollment, Quiz}
     */
    private function oneQuizCourse(string $minScore = '70.00'): array
    {
        $this->requirements($minScore);
        $link = $this->link();
        $quiz = $this->quiz();
        $enrollment = $this->enroll();
        $this->complete($enrollment, $link);

        return [$enrollment, $quiz];
    }

    private function evaluate(Enrollment $enrollment): CompletionEvaluation
    {
        return $this->evaluator->evaluate($enrollment->fresh());
    }

    // ---------------------------------------------------------------- đủ điều kiện

    public function test_eligible_when_required_quiz_and_materials_meet_thresholds(): void
    {
        [$enrollment, $quiz] = $this->oneQuizCourse();
        $this->submit($enrollment, $quiz, '80.00');

        $result = $this->evaluate($enrollment);

        $this->assertTrue($result->eligible);
        $this->assertSame(CompletionEvaluation::ELIGIBLE, $result->reason);
        $this->assertSame([], $result->unmet);
        $this->assertSame('80.00', $result->finalScore);
        $this->assertSame(100, $result->learningMaterialPercent);
        $this->assertSame([$quiz->id], $result->requiredQuizIds);
        $this->assertSame([], $result->missingRequiredQuizIds);
    }

    public function test_final_score_is_average_of_best_official_score_per_required_quiz_erd_example(): void
    {
        // ERD 4.8: A (70, 85, 80 → 85), B (60, 90 → 90), C (80) → 85.00
        $this->requirements('85.00');
        $link = $this->link();
        [$a, $b, $c] = [$this->quiz(), $this->quiz(), $this->quiz()];
        $enrollment = $this->enroll();
        $this->complete($enrollment, $link);
        foreach (['70.00', '85.00', '80.00'] as $score) {
            $this->submit($enrollment, $a, $score);
        }
        foreach (['60.00', '90.00'] as $score) {
            $this->submit($enrollment, $b, $score);
        }
        $this->submit($enrollment, $c, '80.00');

        $result = $this->evaluate($enrollment);

        $this->assertSame('85.00', $result->finalScore);
        $this->assertTrue($result->eligible, 'final_score bằng đúng ngưỡng 85.00 phải đạt');
    }

    public function test_best_score_is_used_not_latest_attempt(): void
    {
        [$enrollment, $quiz] = $this->oneQuizCourse();
        $this->submit($enrollment, $quiz, '90.00');
        $this->submit($enrollment, $quiz, '40.00'); // lần mới nhất thấp hơn

        $result = $this->evaluate($enrollment);

        $this->assertSame('90.00', $result->finalScore);
        $this->assertTrue($result->eligible);
    }

    // ---------------------------------------------------------------- những gì không được tính

    public function test_optional_quiz_does_not_affect_result(): void
    {
        [$enrollment, $required] = $this->oneQuizCourse();
        $optional = $this->quiz(required: false);
        $this->quiz(required: false); // quiz không bắt buộc chưa làm cũng không làm thiếu điều kiện
        $this->submit($enrollment, $required, '60.00');
        $this->submit($enrollment, $optional, '100.00');

        $result = $this->evaluate($enrollment);

        $this->assertSame('60.00', $result->finalScore);
        $this->assertSame([$required->id], $result->requiredQuizIds);
        $this->assertSame(CompletionEvaluation::SCORE_BELOW_MIN, $result->reason);
        $this->assertFalse($result->eligible);
    }

    public function test_practice_submissions_are_ignored(): void
    {
        [$enrollment, $quiz] = $this->oneQuizCourse();
        $this->submit($enrollment, $quiz, '60.00');
        $this->submit($enrollment, $quiz, '100.00', practice: true);

        $result = $this->evaluate($enrollment);

        $this->assertSame('60.00', $result->finalScore);
        $this->assertSame(CompletionEvaluation::SCORE_BELOW_MIN, $result->reason);
    }

    public function test_only_practice_submission_counts_as_missing_required_quiz(): void
    {
        [$enrollment, $quiz] = $this->oneQuizCourse();
        $this->submit($enrollment, $quiz, '100.00', practice: true);

        $result = $this->evaluate($enrollment);

        $this->assertFalse($result->eligible);
        $this->assertSame(CompletionEvaluation::MISSING_REQUIRED_QUIZ, $result->reason);
        $this->assertSame([$quiz->id], $result->missingRequiredQuizIds);
        $this->assertNull($result->finalScore);
    }

    public function test_submissions_of_other_enrollments_are_ignored(): void
    {
        [$enrollment, $quiz] = $this->oneQuizCourse();
        $other = $this->enroll(User::factory()->create());
        $this->submit($other, $quiz, '100.00');

        $result = $this->evaluate($enrollment);

        $this->assertSame(CompletionEvaluation::MISSING_REQUIRED_QUIZ, $result->reason);
        $this->assertSame([$quiz->id], $result->missingRequiredQuizIds);
    }

    // ---------------------------------------------------------------- quiz bắt buộc

    public function test_missing_submission_of_one_required_quiz_is_not_treated_as_zero(): void
    {
        $this->requirements('0.00');
        $link = $this->link();
        [$a, $b] = [$this->quiz(), $this->quiz()];
        $enrollment = $this->enroll();
        $this->complete($enrollment, $link);
        $this->submit($enrollment, $a, '100.00');

        $result = $this->evaluate($enrollment);

        // Ngưỡng 0 vẫn không đạt: thiếu bài không phải 0 điểm
        $this->assertFalse($result->eligible);
        $this->assertSame(CompletionEvaluation::MISSING_REQUIRED_QUIZ, $result->reason);
        $this->assertSame([$b->id], $result->missingRequiredQuizIds);
        $this->assertNull($result->finalScore);
        $this->assertSame(100, $result->learningMaterialPercent);
    }

    public function test_course_without_required_quiz_is_not_eligible(): void
    {
        $this->requirements('0.00', 0);
        $link = $this->link();
        $optional = $this->quiz(required: false);
        $enrollment = $this->enroll();
        $this->complete($enrollment, $link);
        $this->submit($enrollment, $optional, '100.00');

        $result = $this->evaluate($enrollment);

        $this->assertFalse($result->eligible);
        $this->assertSame(CompletionEvaluation::NO_REQUIRED_QUIZ, $result->reason);
        $this->assertSame([], $result->requiredQuizIds);
        $this->assertNull($result->finalScore);
    }

    public function test_required_link_to_invalid_quiz_blocks_completion(): void
    {
        [$enrollment, $quiz] = $this->oneQuizCourse();
        $this->submit($enrollment, $quiz, '100.00');
        $broken = $this->quiz();
        $broken->delete(); // xóa mềm – C2 chặn ở API, đây là dữ liệu bất thường

        $result = $this->evaluate($enrollment);

        $this->assertFalse($result->eligible);
        $this->assertSame(CompletionEvaluation::INVALID_REQUIRED_QUIZ, $result->reason);
        $this->assertSame([$quiz->id], $result->requiredQuizIds);
        $this->assertNull($result->finalScore);
    }

    // ---------------------------------------------------------------- học liệu (C1)

    public function test_materials_below_threshold_is_not_eligible(): void
    {
        $this->requirements('70.00', 100);
        $done = $this->link();
        $this->link();
        $quiz = $this->quiz();
        $enrollment = $this->enroll();
        $this->complete($enrollment, $done);
        $this->submit($enrollment, $quiz, '100.00');

        $result = $this->evaluate($enrollment);

        $this->assertFalse($result->eligible);
        $this->assertSame(CompletionEvaluation::MATERIALS_BELOW_MIN, $result->reason);
        $this->assertSame(50, $result->learningMaterialPercent);
        $this->assertSame('100.00', $result->finalScore);
    }

    public function test_empty_material_scope_is_not_eligible(): void
    {
        // Liên kết duy nhất đã ngừng sử dụng TRƯỚC khi đăng ký và chưa hoàn thành → D = 0, percent null
        $this->requirements('0.00', 0);
        CourseDocument::factory()->for($this->course)->retired(at: $this->enrolledAt->copy()->subDay())->create();
        $quiz = $this->quiz();
        $enrollment = $this->enroll();
        $this->submit($enrollment, $quiz, '100.00');

        $result = $this->evaluate($enrollment);

        $this->assertFalse($result->eligible);
        $this->assertSame(CompletionEvaluation::NO_MATERIAL_SCOPE, $result->reason);
        $this->assertNull($result->learningMaterialPercent);
    }

    /**
     * 2/3 học liệu → 66%: ngưỡng ngay dưới, bằng và ngay trên.
     */
    #[DataProvider('materialThresholds')]
    public function test_material_threshold_boundaries(int $required, bool $eligible): void
    {
        $this->requirements('0.00', $required);
        [$l1, $l2] = [$this->link(), $this->link()];
        $this->link();
        $quiz = $this->quiz();
        $enrollment = $this->enroll();
        $this->complete($enrollment, $l1);
        $this->complete($enrollment, $l2);
        $this->submit($enrollment, $quiz, '50.00');

        $result = $this->evaluate($enrollment);

        $this->assertSame(66, $result->learningMaterialPercent);
        $this->assertSame($eligible, $result->eligible);
        $this->assertSame($eligible ? CompletionEvaluation::ELIGIBLE : CompletionEvaluation::MATERIALS_BELOW_MIN, $result->reason);
    }

    public static function materialThresholds(): array
    {
        return [
            'ngưỡng 65 (dưới tỷ lệ)' => [65, true],
            'ngưỡng 66 (bằng tỷ lệ)' => [66, true],
            'ngưỡng 67 (trên tỷ lệ)' => [67, false],
        ];
    }

    // ---------------------------------------------------------------- ngưỡng điểm và làm tròn

    #[DataProvider('scoreThresholds')]
    public function test_score_threshold_boundaries(string $score, bool $eligible): void
    {
        [$enrollment, $quiz] = $this->oneQuizCourse('70.00');
        $this->submit($enrollment, $quiz, $score);

        $result = $this->evaluate($enrollment);

        $this->assertSame($score, $result->finalScore);
        $this->assertSame($eligible, $result->eligible);
        $this->assertSame($eligible ? CompletionEvaluation::ELIGIBLE : CompletionEvaluation::SCORE_BELOW_MIN, $result->reason);
    }

    public static function scoreThresholds(): array
    {
        return [
            'ngay dưới ngưỡng' => ['69.99', false],
            'bằng ngưỡng' => ['70.00', true],
            'ngay trên ngưỡng' => ['70.01', true],
        ];
    }

    /**
     * @param  list<string>  $bestScores  điểm cao nhất của từng quiz bắt buộc
     */
    #[DataProvider('roundingCases')]
    public function test_final_score_rounds_half_up_to_two_decimals(array $bestScores, string $expected): void
    {
        $this->requirements('0.00');
        $link = $this->link();
        $quizzes = array_map(fn () => $this->quiz(), $bestScores);
        $enrollment = $this->enroll();
        $this->complete($enrollment, $link);
        foreach ($bestScores as $i => $score) {
            $this->submit($enrollment, $quizzes[$i], $score);
        }

        $this->assertSame($expected, $this->evaluate($enrollment)->finalScore);
    }

    public static function roundingCases(): array
    {
        return [
            'chia hết' => [['70.00', '85.00'], '77.50'],
            '.xx5 làm tròn lên' => [['33.33', '33.34'], '33.34'],
            'nhỏ nhất .005' => [['0.01', '0.00'], '0.01'],
            'dưới .5 làm tròn xuống' => [['66.67', '66.66', '66.66'], '66.66'],
            'trên .5 làm tròn lên' => [['66.67', '66.67', '66.66'], '66.67'],
            '1/3 lặp vô hạn' => [['100.00', '0.00', '0.00'], '33.33'],
            '2/3 lặp vô hạn' => [['100.00', '100.00', '0.00'], '66.67'],
            'biên 0 và 100' => [['100.00', '100.00'], '100.00'],
            'tất cả 0' => [['0.00', '0.00'], '0.00'],
        ];
    }

    public function test_rounded_average_reaching_threshold_is_eligible(): void
    {
        // 69.99 và 70.00 → 69.995 → half-up 70.00 ≥ 70.00 (float/làm tròn xuống sẽ cho 69.99)
        $this->requirements('70.00');
        $link = $this->link();
        [$a, $b] = [$this->quiz(), $this->quiz()];
        $enrollment = $this->enroll();
        $this->complete($enrollment, $link);
        $this->submit($enrollment, $a, '69.99');
        $this->submit($enrollment, $b, '70.00');

        $result = $this->evaluate($enrollment);

        $this->assertSame('70.00', $result->finalScore);
        $this->assertTrue($result->eligible);
    }

    // ---------------------------------------------------------------- điều kiện tiên quyết

    public function test_enrollment_not_in_progress_is_not_eligible(): void
    {
        $this->requirements('0.00', 0);
        $link = $this->link();
        $quiz = $this->quiz();
        $enrollment = Enrollment::factory()->for($this->student)->for($this->course)->completed()
            ->create(['enrolled_at' => $this->enrolledAt]);
        $this->complete($enrollment, $link);
        $this->submit($enrollment, $quiz, '100.00');

        $result = $this->evaluate($enrollment);

        $this->assertFalse($result->eligible);
        $this->assertSame(CompletionEvaluation::NOT_IN_PROGRESS, $result->reason);
        $this->assertSame([CompletionEvaluation::NOT_IN_PROGRESS], $result->unmet);
        $this->assertNull($result->finalScore);
        $this->assertNull($result->learningMaterialPercent);
    }

    public function test_enrollment_without_progress_scope_is_not_eligible(): void
    {
        [$enrollment, $quiz] = $this->oneQuizCourse();
        $this->submit($enrollment, $quiz, '100.00');
        // Cột NOT NULL trong DB → chỉ mô phỏng trên model trong bộ nhớ, không ghi
        $model = $enrollment->fresh();
        $model->progress_scope_link_id = null;

        $result = $this->evaluator->evaluate($model);

        $this->assertFalse($result->eligible);
        $this->assertSame(CompletionEvaluation::MISSING_PROGRESS_SCOPE, $result->reason);
        $this->assertNull($result->finalScore);
    }

    public function test_course_without_completion_requirements_is_not_eligible(): void
    {
        $link = $this->link();
        $quiz = $this->quiz();
        $enrollment = $this->enroll();
        $this->complete($enrollment, $link);
        $this->submit($enrollment, $quiz, '100.00');

        $result = $this->evaluate($enrollment);

        $this->assertFalse($result->eligible);
        $this->assertSame(CompletionEvaluation::MISSING_COMPLETION_REQUIREMENTS, $result->reason);
    }

    // ---------------------------------------------------------------- tổng hợp và tính chỉ đọc

    public function test_all_unmet_conditions_are_reported_in_priority_order(): void
    {
        $this->requirements('70.00', 100);
        $this->link();
        $this->link();
        [$a, $b] = [$this->quiz(), $this->quiz()];
        $enrollment = $this->enroll();
        $this->submit($enrollment, $a, '100.00');

        $result = $this->evaluate($enrollment);

        $this->assertSame(CompletionEvaluation::MISSING_REQUIRED_QUIZ, $result->reason);
        $this->assertSame([CompletionEvaluation::MISSING_REQUIRED_QUIZ, CompletionEvaluation::MATERIALS_BELOW_MIN], $result->unmet);
        $this->assertSame([$b->id], $result->missingRequiredQuizIds);
        $this->assertSame(0, $result->learningMaterialPercent);
    }

    public function test_evaluation_is_read_only_and_uses_bounded_queries(): void
    {
        [$enrollment, $quiz] = $this->oneQuizCourse();
        $this->submit($enrollment, $quiz, '80.00');
        $model = $enrollment->fresh();
        $before = $model->getAttributes();

        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements) {
            $statements[] = strtolower(ltrim($query->sql));
        });
        $result = $this->evaluator->evaluate($model);

        $this->assertTrue($result->eligible);
        $this->assertSame([], array_values(array_filter($statements, fn (string $sql) => ! str_starts_with($sql, 'select'))));
        $this->assertLessThanOrEqual(5, count($statements));
        $this->assertSame($before, $model->getAttributes());
        $this->assertFalse($model->isDirty());
        $this->assertSame($before, $enrollment->fresh()->getAttributes());
    }
}
