<?php

namespace App\Services\Learning;

use App\Enums\AttemptType;
use App\Enums\DocumentScope;
use App\Enums\QuizScope;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use App\Models\User;
use App\Services\Courses\EnrollmentProgressCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Hồ sơ học tập dùng để cá nhân hóa lộ trình (ROADMAP-B). CHỈ ĐỌC, chỉ dữ liệu của CHÍNH sinh viên.
 *
 *  - Theo khóa học (sinh viên đã ghi danh): học liệu được phép xem kèm trạng thái hoàn thành, quiz đã duyệt của khóa
 *    học kèm điểm official cao nhất / số lần làm, và các câu hỏi sinh viên trả lời sai gần đây (nội dung snapshot đã cắt
 *    ngắn). Học liệu/quiz có nhãn tham chiếu M1…, Q1… để AI gắn nhiệm vụ với học liệu thật.
 *  - Theo môn tự do: chỉ tóm tắt các khóa học đã ghi danh (tên, % học liệu, điểm cao nhất).
 *
 * Không gửi nội dung tài liệu, tên/email hay dữ liệu của người khác cho AI.
 */
class LearnerProfileBuilder
{
    public const MAX_MATERIALS = 40;

    public const MAX_QUIZZES = 20;

    public const MAX_WEAK_QUESTIONS = 10;

    public const WEAK_QUESTION_CHARS = 200;

    public const MAX_OVERVIEW_COURSES = 10;

    public function __construct(private readonly EnrollmentProgressCalculator $progress) {}

    /**
     * @return array<string, mixed>
     */
    public function forCourse(User $user, Enrollment $enrollment): array
    {
        $course = $enrollment->course;
        $progress = $this->progress->forEnrollment($enrollment);

        $completedIds = EnrollmentDocumentProgress::query()
            ->where('enrollment_id', $enrollment->id)->where('is_completed', true)
            ->pluck('document_id')->map(fn ($id) => (int) $id)->flip();

        $materials = CourseDocument::query()
            ->where('course_id', $course->id)
            ->visibleToEnrollment($enrollment)
            ->whereHas('document', fn (Builder $q) => $q
                ->whereNull($q->getModel()->qualifyColumn('deleted_at'))
                ->where($q->getModel()->qualifyColumn('scope'), DocumentScope::Course->value))
            ->with('document:id,title,material_type')
            ->orderBy('sort_order')->orderBy('id')
            ->limit(self::MAX_MATERIALS)
            ->get()
            ->values()
            ->map(fn (CourseDocument $link, int $i) => [
                'ref' => 'M'.($i + 1),
                'document_id' => (int) $link->document_id,
                'title' => Str::limit((string) $link->document?->title, 150, '…'),
                'material_type' => $link->document?->material_type?->value ?? 'document',
                'completed' => $completedIds->has((int) $link->document_id),
            ])->all();

        $scores = Submission::query()
            ->where('user_id', $user->id)->where('enrollment_id', $enrollment->id)
            ->selectRaw('quiz_id, COUNT(*) AS attempts, MAX(CASE WHEN attempt_type = ? THEN score END) AS best_official, MAX(score) AS best_any',
                [AttemptType::Official->value])
            ->groupBy('quiz_id')
            ->get()->keyBy('quiz_id');

        $quizzes = CourseQuiz::query()
            ->where('course_id', $course->id)
            ->whereHas('quiz', fn (Builder $q) => $q->withoutTrashed()->approved()->where('scope', QuizScope::Course->value))
            ->with('quiz:id,title')
            ->orderBy('sort_order')->orderBy('id')
            ->limit(self::MAX_QUIZZES)
            ->get()
            ->values()
            ->map(function (CourseQuiz $link, int $i) use ($scores) {
                $row = $scores->get($link->quiz_id);

                return [
                    'ref' => 'Q'.($i + 1),
                    'quiz_id' => (int) $link->quiz_id,
                    'title' => Str::limit((string) $link->quiz?->title, 150, '…'),
                    'is_required' => (bool) $link->is_required,
                    'best_score' => $row && $row->best_official !== null ? round((float) $row->best_official, 2) : null,
                    'attempts' => (int) ($row?->attempts ?? 0),
                ];
            })->all();

        $weakQuestions = SubmissionAnswer::query()
            ->join('submissions', 'submissions.id', '=', 'submission_answers.submission_id')
            ->where('submissions.user_id', $user->id)
            ->where('submissions.enrollment_id', $enrollment->id)
            ->where('submission_answers.is_correct', false)
            ->orderByDesc('submissions.submitted_at')->orderByDesc('submission_answers.id')
            ->limit(self::MAX_WEAK_QUESTIONS * 3)
            ->get(['submission_answers.question_id', 'submission_answers.question_content_snapshot'])
            ->unique('question_id')
            ->take(self::MAX_WEAK_QUESTIONS)
            ->map(fn (SubmissionAnswer $answer) => Str::limit(
                trim((string) preg_replace('/\s+/u', ' ', (string) $answer->question_content_snapshot)), self::WEAK_QUESTION_CHARS, '…'))
            ->values()->all();

        return [
            'mode' => 'course',
            'course' => [
                'id' => (int) $course->id,
                'title' => Str::limit((string) $course->title, 200, '…'),
                'description' => Str::limit(trim((string) $course->description), 600, '…'),
            ],
            'enrollment_status' => $enrollment->status->value,
            'material_percent' => $progress['percent'],
            'materials_completed' => $progress['completed_count'],
            'materials_total' => $progress['total_count'],
            'materials' => $materials,
            'quizzes' => $quizzes,
            'weak_questions' => $weakQuestions,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function forSubject(User $user): array
    {
        $enrollments = Enrollment::query()
            ->where('user_id', $user->id)
            ->whereHas('course')
            ->with('course:id,title')
            ->orderByDesc('enrolled_at')->orderByDesc('id')
            ->limit(self::MAX_OVERVIEW_COURSES)
            ->get();
        $progress = $this->progress->forEnrollments($enrollments);

        $best = Submission::query()
            ->where('user_id', $user->id)
            ->where('attempt_type', AttemptType::Official->value)
            ->whereIn('enrollment_id', $enrollments->modelKeys())
            ->selectRaw('enrollment_id, MAX(score) AS best_score')
            ->groupBy('enrollment_id')
            ->pluck('best_score', 'enrollment_id');

        return [
            'mode' => 'subject',
            'courses' => $enrollments->map(fn (Enrollment $enrollment) => [
                'title' => Str::limit((string) $enrollment->course?->title, 150, '…'),
                'status' => $enrollment->status->value,
                'material_percent' => $progress[$enrollment->id]['percent'] ?? null,
                'best_score' => isset($best[$enrollment->id]) ? round((float) $best[$enrollment->id], 2) : null,
            ])->values()->all(),
        ];
    }

    /**
     * Phần hồ sơ hiển thị lại cho sinh viên ("lộ trình dựa trên…") – không chứa nhãn tham chiếu nội bộ.
     *
     * @param  array<string, mixed>  $profile
     * @return array<string, mixed>
     */
    public static function basis(array $profile): array
    {
        if ($profile['mode'] === 'course') {
            return [
                'mode' => 'course',
                'course_title' => $profile['course']['title'],
                'material_percent' => $profile['material_percent'],
                'materials_completed' => $profile['materials_completed'],
                'materials_total' => $profile['materials_total'],
                'quizzes' => array_map(fn (array $quiz) => [
                    'title' => $quiz['title'], 'best_score' => $quiz['best_score'], 'attempts' => $quiz['attempts'],
                ], $profile['quizzes']),
                'weak_question_count' => count($profile['weak_questions']),
            ];
        }

        return ['mode' => 'subject', 'courses_considered' => count($profile['courses'])];
    }
}
