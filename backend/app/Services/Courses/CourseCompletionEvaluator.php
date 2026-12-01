<?php

namespace App\Services\Courses;

use App\Enums\AttemptType;
use App\Enums\EnrollmentStatus;
use App\Enums\QuizReviewStatus;
use App\Enums\QuizScope;
use App\Models\CourseCompletionRequirement;
use App\Models\CourseQuiz;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\Submission;
use InvalidArgumentException;

/**
 * Xét điều kiện hoàn thành khóa học của một lượt đăng ký (P0.3-3A; ERD_DATABASE_STATUS.md mục 4.8). CHỈ ĐỌC:
 * không ghi database, không đổi trạng thái enrollment, không cấp chứng chỉ (việc đó thuộc CertificateIssuer – P0.3-3B,
 * sẽ gọi evaluate() trên enrollment đã khóa trong transaction cấp).
 *
 * Điều kiện tiên quyết (không đạt → dừng sớm, không tính điểm/tiến độ):
 *  1. enrollment.status = in_progress                                   → not_in_progress
 *  2. có progress_scope_link_id                                         → missing_progress_scope
 *  3. khóa học có course_completion_requirements                        → missing_completion_requirements
 * Điều kiện xét (trả MỌI điều kiện chưa đạt, theo thứ tự ưu tiên dưới; reason = điều kiện đầu tiên):
 *  4. có ≥ 1 quiz bắt buộc hợp lệ (course_quizzes.is_required, quiz approved, scope course, chưa xóa mềm)
 *                                                                       → no_required_quiz
 *     mọi liên kết bắt buộc đều trỏ tới quiz hợp lệ                    → invalid_required_quiz (đóng an toàn: C2 đã
 *     khóa cấu trúc nên không xảy ra với dữ liệu hợp lệ; nếu xảy ra thì không cấp thay vì bỏ qua quiz đó)
 *  5. mọi quiz bắt buộc có ≥ 1 bài official của CHÍNH enrollment này    → missing_required_quiz (không coi là 0 điểm)
 *  6. final_score = trung bình cộng điểm cao nhất (official) từng quiz bắt buộc, half-up 2 chữ số ≥ min_final_score
 *                                                                       → score_below_min
 *  7. learning_material_percent theo C1 (EnrollmentProgressCalculator) – D = 0 / percent null
 *                                                                       → no_material_scope
 *     ≥ required_learning_material_percent                              → materials_below_min
 * Không tính: quiz không bắt buộc, bài practice, bài của enrollment khác. Không áp dụng ngưỡng video (P0.3-4).
 *
 * Số học: điểm là DECIMAL(5,2) trong khoảng 0–100. Mọi phép tính dùng SỐ NGUYÊN đơn vị 0,01 điểm ("hundredths"),
 * không dùng float: trung bình half-up = intdiv(2·S + n, 2·n) với S = tổng hundredths ≥ 0, n = số quiz bắt buộc.
 */
class CourseCompletionEvaluator
{
    public function __construct(
        private readonly EnrollmentProgressCalculator $progress,
    ) {}

    public function evaluate(Enrollment $enrollment): CompletionEvaluation
    {
        if ($enrollment->status !== EnrollmentStatus::InProgress) {
            return CompletionEvaluation::blocked(CompletionEvaluation::NOT_IN_PROGRESS);
        }
        if (empty($enrollment->progress_scope_link_id)) {
            return CompletionEvaluation::blocked(CompletionEvaluation::MISSING_PROGRESS_SCOPE);
        }

        $requirement = CourseCompletionRequirement::query()->where('course_id', $enrollment->course_id)->first();
        if ($requirement === null) {
            return CompletionEvaluation::blocked(CompletionEvaluation::MISSING_COMPLETION_REQUIREMENTS);
        }

        $unmet = [];

        // 4. Quiz bắt buộc của khóa học (một truy vấn, kèm quiz kể cả đã xóa mềm để phát hiện liên kết không hợp lệ)
        $requiredLinks = CourseQuiz::query()->where('course_id', $enrollment->course_id)->where('is_required', true)
            ->with('quiz')->orderBy('quiz_id')->get();
        $requiredQuizIds = [];
        $hasInvalidLink = false;
        foreach ($requiredLinks as $link) {
            if ($this->validRequiredQuiz($link->quiz)) {
                $requiredQuizIds[] = (int) $link->quiz_id;
            } else {
                $hasInvalidLink = true;
            }
        }
        if ($requiredQuizIds === [] && ! $hasInvalidLink) {
            $unmet[] = CompletionEvaluation::NO_REQUIRED_QUIZ;
        } elseif ($hasInvalidLink) {
            $unmet[] = CompletionEvaluation::INVALID_REQUIRED_QUIZ;
        }

        // 5–6. Điểm cao nhất (official, của chính enrollment) từng quiz bắt buộc hợp lệ
        $best = $this->bestOfficialScores($enrollment, $requiredQuizIds);
        $missing = array_values(array_filter($requiredQuizIds, fn (int $quizId) => ! array_key_exists($quizId, $best)));
        if ($missing !== []) {
            $unmet[] = CompletionEvaluation::MISSING_REQUIRED_QUIZ;
        }

        $finalScore = null;
        if ($requiredQuizIds !== [] && ! $hasInvalidLink && $missing === []) {
            $finalHundredths = self::halfUpAverage(array_values($best));
            $finalScore = self::formatHundredths($finalHundredths);
            if ($finalHundredths < self::toHundredths($requirement->min_final_score)) {
                $unmet[] = CompletionEvaluation::SCORE_BELOW_MIN;
            }
        }

        // 7. Tỷ lệ học liệu – dùng lại công thức C1, không tự tính lại
        $percent = $this->progress->forEnrollment($enrollment)['percent'];
        if ($percent === null) {
            $unmet[] = CompletionEvaluation::NO_MATERIAL_SCOPE;
        } elseif ($percent < (int) $requirement->required_learning_material_percent) {
            $unmet[] = CompletionEvaluation::MATERIALS_BELOW_MIN;
        }

        return CompletionEvaluation::evaluated($unmet, $finalScore, $percent, $requiredQuizIds, $missing);
    }

    private function validRequiredQuiz(?Quiz $quiz): bool
    {
        return $quiz !== null
            && ! $quiz->trashed()
            && $quiz->scope === QuizScope::Course
            && $quiz->review_status === QuizReviewStatus::Approved;
    }

    /**
     * Điểm cao nhất (hundredths) theo quiz_id; chỉ quiz có ít nhất một bài official của enrollment này.
     *
     * @param  list<int>  $quizIds
     * @return array<int, int>
     */
    private function bestOfficialScores(Enrollment $enrollment, array $quizIds): array
    {
        if ($quizIds === []) {
            return [];
        }

        $rows = Submission::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('user_id', $enrollment->user_id)
            ->where('attempt_type', AttemptType::Official->value)
            ->whereIn('quiz_id', $quizIds)
            ->groupBy('quiz_id')
            ->toBase()
            ->selectRaw('quiz_id, MAX(score) AS best_score')
            ->get();

        $best = [];
        foreach ($rows as $row) {
            $best[(int) $row->quiz_id] = self::toHundredths($row->best_score);
        }

        return $best;
    }

    /**
     * Trung bình cộng half-up tới 0,01 trên số nguyên không âm: round_half_up(S / n) = floor((2S + n) / 2n).
     *
     * @param  list<int>  $hundredths
     */
    private static function halfUpAverage(array $hundredths): int
    {
        $count = count($hundredths);

        return intdiv(2 * array_sum($hundredths) + $count, 2 * $count);
    }

    /**
     * DECIMAL(5,2) → số nguyên đơn vị 0,01. MySQL/cast decimal:2 trả chuỗi ("85.50") → tách phần nguyên/phần thập
     * phân, không qua float. Một số driver (SQLite) trả int/float cho MAX(): giá trị gốc có ≤ 2 chữ số thập phân trong
     * 0–100 nên sai số nhị phân ≪ 0,005 và round(x × 100) cho đúng số nguyên.
     */
    private static function toHundredths(mixed $value): int
    {
        if (is_int($value)) {
            return $value * 100;
        }
        if (is_float($value)) {
            return (int) round($value * 100);
        }
        if (is_string($value) && preg_match('/^(\d+)(?:\.(\d{1,2})0*)?$/', trim($value), $m) === 1) {
            return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
        }

        throw new InvalidArgumentException('Điểm không đúng định dạng DECIMAL(5,2).');
    }

    private static function formatHundredths(int $hundredths): string
    {
        return sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100);
    }
}
