<?php

namespace App\Services\Learning;

use App\Enums\AttemptType;
use App\Enums\CertificateStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\LearningGoalStatus;
use App\Models\Certificate;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\LearningGoal;
use App\Models\Submission;
use App\Models\User;
use App\Models\VideoWatchSession;
use App\Services\Courses\EnrollmentProgressCalculator;
use App\Support\LocalCalendar;
use Illuminate\Support\Collection;

/**
 * Thống kê tiến độ học tập cá nhân (ANALYTICS-GOALS-A). CHỈ ĐỌC, chỉ dữ liệu của CHÍNH người dùng được truyền vào; không
 * gọi AI, không lưu kết quả. Tính lại từ dữ liệu hiện có mỗi lần gọi.
 *
 *  - courses         : số khóa học đã đăng ký theo trạng thái enrollment.
 *  - materials       : tổng học liệu đã hoàn thành / cần hoàn thành theo EnrollmentProgressCalculator (công thức C1).
 *  - quizzes         : số bài nộp (official + practice), điểm trung bình và cao nhất của bài official (bài tính điểm khóa
 *                      học), tổng thời gian làm bài.
 *  - certificates    : số chứng chỉ đang hiệu lực (issued).
 *  - study_time      : thời gian làm quiz + thời gian xem video được máy chủ ghi nhận (credited_seconds). Không gồm thời
 *                      gian đọc tài liệu – hệ thống không đo được.
 *  - score_history   : tối đa SCORE_HISTORY_LIMIT bài nộp gần nhất, cũ → mới (cho biểu đồ).
 *  - activity        : ACTIVITY_DAYS ngày gần nhất theo giờ Việt Nam – số bài nộp, học liệu hoàn thành, giây học.
 *  - course_progress : từng khóa học đã đăng ký – % học liệu, điểm official cao nhất, số bài nộp.
 *  - goals           : số mục tiêu theo trạng thái và số mục tiêu đang thực hiện đã quá hạn.
 *
 * Số truy vấn cố định (không phụ thuộc số khóa học/bài nộp).
 */
class StudentAnalyticsService
{
    public const SCORE_HISTORY_LIMIT = 20;

    public const ACTIVITY_DAYS = 7;

    public function __construct(private readonly EnrollmentProgressCalculator $progress) {}

    /**
     * @return array<string, mixed>
     */
    public function forStudent(User $user): array
    {
        $enrollments = Enrollment::query()
            ->where('user_id', $user->id)
            ->with('course:id,title')
            ->orderByDesc('enrolled_at')->orderByDesc('id')
            ->get();
        $progress = $this->progress->forEnrollments($enrollments);

        $submissionStats = Submission::query()
            ->where('user_id', $user->id)
            ->selectRaw('attempt_type, COUNT(*) AS attempts, AVG(score) AS avg_score, MAX(score) AS max_score, SUM(time_spent_seconds) AS seconds')
            ->groupBy('attempt_type')
            ->get()
            ->keyBy(fn (Submission $row) => $row->attempt_type->value);

        $bestByEnrollment = Submission::query()
            ->where('user_id', $user->id)
            ->where('attempt_type', AttemptType::Official->value)
            ->selectRaw('enrollment_id, MAX(score) AS best_score, COUNT(*) AS attempts')
            ->groupBy('enrollment_id')
            ->get()
            ->keyBy('enrollment_id');

        $videoSeconds = (int) VideoWatchSession::query()
            ->whereIn('enrollment_id', $enrollments->modelKeys())
            ->sum('credited_seconds');

        $official = $submissionStats->get(AttemptType::Official->value);
        $practice = $submissionStats->get(AttemptType::Practice->value);
        $quizSeconds = (int) ($official?->seconds ?? 0) + (int) ($practice?->seconds ?? 0);

        return [
            'courses' => [
                'enrolled' => $enrollments->count(),
                'in_progress' => $enrollments->where('status', EnrollmentStatus::InProgress)->count(),
                'completed' => $enrollments->where('status', EnrollmentStatus::Completed)->count(),
            ],
            'materials' => [
                'completed' => array_sum(array_column($progress, 'completed_count')),
                'total' => array_sum(array_column($progress, 'total_count')),
            ],
            'quizzes' => [
                'attempts' => (int) ($official?->attempts ?? 0) + (int) ($practice?->attempts ?? 0),
                'official_attempts' => (int) ($official?->attempts ?? 0),
                'practice_attempts' => (int) ($practice?->attempts ?? 0),
                'average_score' => $official ? round((float) $official->avg_score, 2) : null,
                'best_score' => $official ? round((float) $official->max_score, 2) : null,
            ],
            'certificates' => [
                'issued' => Certificate::query()->where('user_id', $user->id)
                    ->where('status', CertificateStatus::Issued->value)->count(),
            ],
            'study_time' => [
                'quiz_seconds' => $quizSeconds,
                'video_seconds' => $videoSeconds,
                'total_seconds' => $quizSeconds + $videoSeconds,
            ],
            'score_history' => $this->scoreHistory($user),
            'activity' => $this->activity($user, $enrollments),
            'course_progress' => $enrollments->map(fn (Enrollment $enrollment) => [
                'course' => ['id' => $enrollment->course_id, 'title' => $enrollment->course?->title],
                'status' => $enrollment->status->value,
                'material_percent' => $progress[$enrollment->id]['percent'] ?? null,
                'materials_completed' => $progress[$enrollment->id]['completed_count'] ?? 0,
                'materials_total' => $progress[$enrollment->id]['total_count'] ?? 0,
                'best_score' => ($best = $bestByEnrollment->get($enrollment->id)) ? round((float) $best->best_score, 2) : null,
                'official_attempts' => (int) ($best?->attempts ?? 0),
                'enrolled_at' => $enrollment->enrolled_at?->toIso8601String(),
                'completed_at' => $enrollment->completed_at?->toIso8601String(),
            ])->values()->all(),
            'goals' => $this->goals($user),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function scoreHistory(User $user): array
    {
        return Submission::query()
            ->where('user_id', $user->id)
            ->with(['quiz:id,title', 'enrollment:id,course_id', 'enrollment.course:id,title'])
            ->orderByDesc('submitted_at')->orderByDesc('id')
            ->limit(self::SCORE_HISTORY_LIMIT)
            ->get()
            ->reverse()
            ->map(fn (Submission $submission) => [
                'id' => $submission->id,
                'submitted_at' => $submission->submitted_at?->toIso8601String(),
                'score' => round((float) $submission->score, 2),
                'attempt_type' => $submission->attempt_type->value,
                'quiz' => ['id' => $submission->quiz_id, 'title' => $submission->quiz?->title],
                'course' => $submission->enrollment
                    ? ['id' => $submission->enrollment->course_id, 'title' => $submission->enrollment->course?->title]
                    : null,
            ])
            ->values()->all();
    }

    /**
     * @param  Collection<int, Enrollment>  $enrollments
     * @return list<array{date: string, quiz_attempts: int, materials_completed: int, study_seconds: int}>
     */
    private function activity(User $user, Collection $enrollments): array
    {
        $today = LocalCalendar::today();
        $firstDay = $today->subDays(self::ACTIVITY_DAYS - 1);
        $fromUtc = $firstDay->utc();

        $days = [];
        for ($i = 0; $i < self::ACTIVITY_DAYS; $i++) {
            $days[$firstDay->addDays($i)->toDateString()] = ['quiz_attempts' => 0, 'materials_completed' => 0, 'study_seconds' => 0];
        }

        Submission::query()->where('user_id', $user->id)->where('submitted_at', '>=', $fromUtc)
            ->get(['submitted_at', 'time_spent_seconds'])
            ->each(function (Submission $submission) use (&$days) {
                $day = LocalCalendar::dateOf($submission->submitted_at);
                if (isset($days[$day])) {
                    $days[$day]['quiz_attempts']++;
                    $days[$day]['study_seconds'] += (int) $submission->time_spent_seconds;
                }
            });

        $enrollmentIds = $enrollments->modelKeys();
        if ($enrollmentIds !== []) {
            EnrollmentDocumentProgress::query()->whereIn('enrollment_id', $enrollmentIds)
                ->where('is_completed', true)->where('completed_at', '>=', $fromUtc)
                ->get(['completed_at'])
                ->each(function (EnrollmentDocumentProgress $row) use (&$days) {
                    $day = LocalCalendar::dateOf($row->completed_at);
                    if (isset($days[$day])) {
                        $days[$day]['materials_completed']++;
                    }
                });

            VideoWatchSession::query()->whereIn('enrollment_id', $enrollmentIds)->where('started_at', '>=', $fromUtc)
                ->get(['started_at', 'credited_seconds'])
                ->each(function (VideoWatchSession $session) use (&$days) {
                    $day = LocalCalendar::dateOf($session->started_at);
                    if (isset($days[$day])) {
                        $days[$day]['study_seconds'] += (int) $session->credited_seconds;
                    }
                });
        }

        return collect($days)->map(fn (array $values, string $date) => ['date' => $date] + $values)->values()->all();
    }

    /**
     * @return array{in_progress: int, done: int, cancelled: int, overdue: int}
     */
    private function goals(User $user): array
    {
        $counts = LearningGoal::query()->where('user_id', $user->id)
            ->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return [
            'in_progress' => (int) ($counts[LearningGoalStatus::InProgress->value] ?? 0),
            'done' => (int) ($counts[LearningGoalStatus::Done->value] ?? 0),
            'cancelled' => (int) ($counts[LearningGoalStatus::Cancelled->value] ?? 0),
            'overdue' => LearningGoal::query()->where('user_id', $user->id)
                ->where('status', LearningGoalStatus::InProgress->value)
                ->where('end_date', '<', LocalCalendar::today()->toDateString())
                ->count(),
        ];
    }
}
