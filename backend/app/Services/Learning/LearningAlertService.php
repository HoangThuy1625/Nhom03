<?php

namespace App\Services\Learning;

use App\Enums\AttemptType;
use App\Enums\EnrollmentStatus;
use App\Models\CourseCompletionRequirement;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\Submission;
use App\Models\User;
use App\Services\Courses\CompletionEvaluation;
use App\Services\Courses\CourseCompletionEvaluator;
use App\Services\Courses\EnrollmentProgressCalculator;
use Illuminate\Support\Collection;

/**
 * Cảnh báo học tập P0 (LEARNING-ALERTS-2) – tính theo quy tắc từ dữ liệu hiện có mỗi lần gọi. CHỈ ĐỌC: không ghi
 * database, không lưu cảnh báo, không gọi AI. Chỉ xét enrollment in_progress của CHÍNH người dùng được truyền vào.
 *
 * Không tự tính lại điều kiện hoàn thành: dùng CourseCompletionEvaluator (điều kiện chưa đạt, điểm tổng kết, quiz bắt
 * buộc hợp lệ) và EnrollmentProgressCalculator (số học liệu đã/cần hoàn thành theo C1 – tôn trọng
 * progress_scope_link_id, học liệu đã ngừng sử dụng và hoàn thành video theo thời gian xem).
 *
 *  - materials_incomplete  ⇐ evaluator MATERIALS_BELOW_MIN (tỷ lệ học liệu đã XÁC NHẬN hoàn thành < ngưỡng khóa học).
 *  - required_quiz_missing ⇐ evaluator MISSING_REQUIRED_QUIZ (quiz bắt buộc hợp lệ chưa có bài official nào).
 *  - low_score             ⇐ evaluator SCORE_BELOW_MIN (điểm tổng kết = trung bình điểm cao nhất các quiz bắt buộc
 *                            < min_final_score). Không có ngưỡng đạt riêng từng quiz.
 *  - repeated_fail         ⇐ với từng quiz bắt buộc hợp lệ (theo evaluator): HAI bài official GẦN NHẤT của chính
 *                            enrollment đều có điểm < min_final_score của khóa học (mốc tham chiếu duy nhất hệ thống
 *                            có). Bài mới nhất đạt → không cảnh báo. Không tính bài practice và quiz không bắt buộc.
 *
 * Mỗi khóa học tối đa một cảnh báo cho mỗi loại (repeated_fail gộp mọi quiz trong data.quizzes); sắp theo mức độ.
 * Enrollment bị dừng ở điều kiện tiên quyết của evaluator (thiếu điều kiện hoàn thành, thiếu mốc phạm vi…) không sinh
 * cảnh báo – không đủ căn cứ để kết luận.
 *
 * Số truy vấn: cố định (enrollment + khóa học, tiến độ theo lô, điều kiện hoàn thành, bài nộp, tên quiz) cộng phần
 * của evaluator cho MỖI enrollment (evaluator xét từng enrollment và không được sửa) – tuyến tính theo số khóa học
 * đang học, không phụ thuộc số học liệu/bài nộp.
 */
class LearningAlertService
{
    public const TYPE_MATERIALS_INCOMPLETE = 'materials_incomplete';

    public const TYPE_REQUIRED_QUIZ_MISSING = 'required_quiz_missing';

    public const TYPE_LOW_SCORE = 'low_score';

    public const TYPE_REPEATED_FAIL = 'repeated_fail';

    public const SEVERITY_HIGH = 'high';

    public const SEVERITY_MEDIUM = 'medium';

    /** Số bài official gần nhất liên tiếp không đạt để coi là "liên tục không đạt". */
    public const REPEATED_FAIL_ATTEMPTS = 2;

    /** Tổng số cảnh báo tối đa trả về (4 loại × vài khóa học là đủ cho màn hình tổng quan). */
    public const MAX_ALERTS = 20;

    /** Evaluator dừng ở điều kiện tiên quyết → không đủ căn cứ để cảnh báo. */
    private const BLOCKED_REASONS = [
        CompletionEvaluation::NOT_IN_PROGRESS,
        CompletionEvaluation::MISSING_PROGRESS_SCOPE,
        CompletionEvaluation::MISSING_COMPLETION_REQUIREMENTS,
    ];

    private const SEVERITY_RANK = [self::SEVERITY_HIGH => 0, self::SEVERITY_MEDIUM => 1];

    private const TYPE_RANK = [
        self::TYPE_REPEATED_FAIL => 0,
        self::TYPE_LOW_SCORE => 1,
        self::TYPE_REQUIRED_QUIZ_MISSING => 2,
        self::TYPE_MATERIALS_INCOMPLETE => 3,
    ];

    public function __construct(
        private readonly CourseCompletionEvaluator $evaluator,
        private readonly EnrollmentProgressCalculator $progress,
    ) {}

    /**
     * @return list<array{type: string, severity: string, course: array{id: int, title: string}, message: string, data: array<string, mixed>, action: array<string, mixed>|null}>
     */
    public function forStudent(User $user): array
    {
        $enrollments = Enrollment::query()
            ->where('user_id', $user->id)
            ->where('status', EnrollmentStatus::InProgress->value)
            ->with('course:id,title,deleted_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (Enrollment $enrollment) => $enrollment->course !== null && ! $enrollment->course->trashed())
            ->values();

        if ($enrollments->isEmpty()) {
            return [];
        }

        $progress = $this->progress->forEnrollments($enrollments);
        $requirements = CourseCompletionRequirement::query()
            ->whereIn('course_id', $enrollments->pluck('course_id')->unique()->all())
            ->get()
            ->keyBy('course_id');

        /** @var array<int, CompletionEvaluation> $evaluations */
        $evaluations = [];
        foreach ($enrollments as $enrollment) {
            $evaluations[$enrollment->id] = $this->evaluator->evaluate($enrollment);
        }

        $failingQuizzes = $this->repeatedFailures($user, $enrollments, $evaluations, $requirements);

        $quizIds = [];
        foreach ($evaluations as $enrollmentId => $evaluation) {
            array_push($quizIds, ...$evaluation->missingRequiredQuizIds, ...array_keys($failingQuizzes[$enrollmentId] ?? []));
        }
        $quizTitles = $quizIds === []
            ? collect()
            : Quiz::query()->withTrashed()->whereIn('id', array_unique($quizIds))->pluck('title', 'id');

        $alerts = [];
        foreach ($enrollments as $enrollment) {
            $evaluation = $evaluations[$enrollment->id];
            $requirement = $requirements->get($enrollment->course_id);
            if ($requirement === null || in_array($evaluation->reason, self::BLOCKED_REASONS, true)) {
                continue;
            }
            $course = ['id' => (int) $enrollment->course_id, 'title' => (string) $enrollment->course->title];
            $minScore = self::formatScore($requirement->min_final_score);

            if (isset($failingQuizzes[$enrollment->id])) {
                $quizzes = [];
                foreach ($failingQuizzes[$enrollment->id] as $quizId => $scores) {
                    $quizzes[] = [
                        'id' => $quizId,
                        'title' => (string) ($quizTitles[$quizId] ?? ''),
                        'recent_scores' => $scores,
                    ];
                }
                $alerts[] = $this->alert(self::TYPE_REPEATED_FAIL, self::SEVERITY_HIGH, $course,
                    count($quizzes) === 1
                        ? "Hai lần làm gần nhất của quiz bắt buộc \"{$quizzes[0]['title']}\" đều dưới mức điểm tối thiểu {$minScore} của khóa học. Hãy ôn lại học liệu trước khi làm lại."
                        : 'Có '.count($quizzes)." quiz bắt buộc mà hai lần làm gần nhất đều dưới mức điểm tối thiểu {$minScore} của khóa học. Hãy ôn lại học liệu trước khi làm lại.",
                    ['min_final_score' => $minScore, 'attempts_considered' => self::REPEATED_FAIL_ATTEMPTS, 'quizzes' => $quizzes],
                    ['type' => 'open_quiz', 'course_id' => $course['id'], 'quiz_id' => $quizzes[0]['id']],
                );
            }

            if (in_array(CompletionEvaluation::SCORE_BELOW_MIN, $evaluation->unmet, true)) {
                $alerts[] = $this->alert(self::TYPE_LOW_SCORE, self::SEVERITY_HIGH, $course,
                    "Điểm tổng kết hiện tại của bạn là {$evaluation->finalScore}, thấp hơn mức tối thiểu {$minScore} để hoàn thành khóa học. Điểm tổng kết là trung bình điểm cao nhất của các quiz bắt buộc; bạn có thể làm lại quiz để cải thiện.",
                    ['final_score' => $evaluation->finalScore, 'min_final_score' => $minScore],
                    ['type' => 'open_course', 'course_id' => $course['id']],
                );
            }

            if (in_array(CompletionEvaluation::MISSING_REQUIRED_QUIZ, $evaluation->unmet, true)) {
                $missing = array_map(fn (int $quizId) => ['id' => $quizId, 'title' => (string) ($quizTitles[$quizId] ?? '')],
                    $evaluation->missingRequiredQuizIds);
                $alerts[] = $this->alert(self::TYPE_REQUIRED_QUIZ_MISSING, self::SEVERITY_MEDIUM, $course,
                    count($missing) === 1
                        ? "Bạn chưa làm quiz bắt buộc \"{$missing[0]['title']}\". Cần có kết quả của mọi quiz bắt buộc để hoàn thành khóa học."
                        : 'Bạn còn '.count($missing).' quiz bắt buộc chưa làm. Cần có kết quả của mọi quiz bắt buộc để hoàn thành khóa học.',
                    ['quizzes' => $missing],
                    ['type' => 'open_quiz', 'course_id' => $course['id'], 'quiz_id' => $missing[0]['id']],
                );
            }

            if (in_array(CompletionEvaluation::MATERIALS_BELOW_MIN, $evaluation->unmet, true)) {
                $summary = $progress[$enrollment->id];
                $required = (int) $requirement->required_learning_material_percent;
                $alerts[] = $this->alert(self::TYPE_MATERIALS_INCOMPLETE, self::SEVERITY_MEDIUM, $course,
                    "Bạn đã hoàn thành {$summary['completed_count']}/{$summary['total_count']} học liệu ({$summary['percent']}%); khóa học yêu cầu tối thiểu {$required}%. Học liệu tài liệu được tính khi bạn bấm xác nhận hoàn thành, video được tính theo thời gian xem.",
                    [
                        'completed_count' => $summary['completed_count'],
                        'total_count' => $summary['total_count'],
                        'percent' => $summary['percent'],
                        'required_percent' => $required,
                    ],
                    ['type' => 'open_course', 'course_id' => $course['id']],
                );
            }
        }

        usort($alerts, fn (array $a, array $b) => [self::SEVERITY_RANK[$a['severity']], self::TYPE_RANK[$a['type']]]
            <=> [self::SEVERITY_RANK[$b['severity']], self::TYPE_RANK[$b['type']]]);

        return array_slice($alerts, 0, self::MAX_ALERTS);
    }

    /**
     * Quiz bắt buộc (hợp lệ theo evaluator) mà N bài official gần nhất của enrollment đều < min_final_score.
     * Một truy vấn cho mọi enrollment; chỉ bài của chính người dùng và chính enrollment.
     *
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  array<int, CompletionEvaluation>  $evaluations
     * @param  Collection<int, CourseCompletionRequirement>  $requirements
     * @return array<int, array<int, list<string>>> enrollment_id => quiz_id => điểm các bài gần nhất (mới trước)
     */
    private function repeatedFailures(User $user, Collection $enrollments, array $evaluations, Collection $requirements): array
    {
        $requiredByEnrollment = [];
        foreach ($evaluations as $enrollmentId => $evaluation) {
            if ($evaluation->requiredQuizIds !== []) {
                $requiredByEnrollment[$enrollmentId] = $evaluation->requiredQuizIds;
            }
        }
        if ($requiredByEnrollment === []) {
            return [];
        }

        $rows = Submission::query()
            ->where('user_id', $user->id)
            ->where('attempt_type', AttemptType::Official->value)
            ->whereIn('enrollment_id', array_keys($requiredByEnrollment))
            ->whereIn('quiz_id', array_unique(array_merge(...array_values($requiredByEnrollment))))
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->toBase()
            ->get(['enrollment_id', 'quiz_id', 'score']);

        $recent = [];
        foreach ($rows as $row) {
            $enrollmentId = (int) $row->enrollment_id;
            $quizId = (int) $row->quiz_id;
            if (! in_array($quizId, $requiredByEnrollment[$enrollmentId], true)
                || count($recent[$enrollmentId][$quizId] ?? []) >= self::REPEATED_FAIL_ATTEMPTS) {
                continue;
            }
            $recent[$enrollmentId][$quizId][] = self::toHundredths($row->score);
        }

        $courseOf = $enrollments->pluck('course_id', 'id');
        $failing = [];
        foreach ($recent as $enrollmentId => $byQuiz) {
            $requirement = $requirements->get($courseOf[$enrollmentId] ?? null);
            if ($requirement === null) {
                continue;
            }
            $min = self::toHundredths($requirement->min_final_score);
            foreach ($byQuiz as $quizId => $scores) {
                if (count($scores) === self::REPEATED_FAIL_ATTEMPTS && max($scores) < $min) {
                    $failing[$enrollmentId][$quizId] = array_map(fn (int $s) => self::formatHundredths($s), $scores);
                }
            }
            if (isset($failing[$enrollmentId])) {
                ksort($failing[$enrollmentId]); // thứ tự ổn định theo quiz id, không phụ thuộc thời điểm nộp
            }
        }

        return $failing;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $action
     * @return array{type: string, severity: string, course: array{id: int, title: string}, message: string, data: array<string, mixed>, action: array<string, mixed>|null}
     */
    private function alert(string $type, string $severity, array $course, string $message, array $data, ?array $action): array
    {
        return compact('type', 'severity', 'course', 'message', 'data', 'action');
    }

    /**
     * DECIMAL(5,2) (chuỗi "85.50" trên MySQL/cast; int/float trên SQLite) → số nguyên đơn vị 0,01, không so sánh float.
     */
    private static function toHundredths(mixed $value): int
    {
        if (is_int($value)) {
            return $value * 100;
        }
        if (is_string($value) && preg_match('/^(\d+)(?:\.(\d{1,2})\d*)?$/', trim($value), $m) === 1) {
            return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
        }

        return (int) round((float) $value * 100);
    }

    private static function formatHundredths(int $hundredths): string
    {
        return sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100);
    }

    private static function formatScore(mixed $value): string
    {
        return self::formatHundredths(self::toHundredths($value));
    }
}
