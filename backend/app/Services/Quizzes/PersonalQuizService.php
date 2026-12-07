<?php

namespace App\Services\Quizzes;

use App\Enums\DocumentScope;
use App\Enums\QuizScope;
use App\Exceptions\PersonalQuizException;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\Submission;
use App\Models\User;
use App\Services\Ai\GeneratedQuizValidator;
use App\Services\Ai\OpenAiQuizGenerator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Quiz cá nhân do sinh viên yêu cầu AI tạo (ERD mục 4.4: scope personal, review_status NULL, chỉ created_by truy cập,
 * admin không xem, không gắn khóa học). Nguồn văn bản là MỘT trong hai:
 *  - tài liệu cá nhân của chính sinh viên (documents.scope = personal, chưa xóa mềm, đã trích xuất văn bản);
 *  - học liệu văn bản của khóa học sinh viên ĐÃ ghi danh, đang hiển thị với lượt đăng ký đó (cùng quy tắc retire như API
 *    học liệu) và đã có văn bản. Quiz tạo ra vẫn là quiz cá nhân: không ảnh hưởng tiến độ/điểm/chứng chỉ khóa học.
 *
 * Luồng tạo (giống lộ trình học): kiểm tra nguồn → giới hạn số quiz đang lưu → khóa theo người dùng (chống bấm hai lần)
 * → hạn mức ngày (tính cả lượt lỗi, trước khi gọi AI) → gọi AI NGOÀI transaction → kiểm tra độc lập đầu ra
 * (GeneratedQuizValidator) → transaction khóa dòng user, kiểm tra lại giới hạn, lưu quiz + câu hỏi. Lỗi bất kỳ → không lưu gì.
 */
class PersonalQuizService
{
    public const MAX_PER_USER = 30;

    public const DAILY_GENERATION_LIMIT = 10;

    public const MAX_SOURCES = 100;

    public const SOURCE_INVALID = 'Tài liệu nguồn không hợp lệ hoặc bạn không có quyền dùng tài liệu này.';

    public const CONTENT_MISSING = 'Tài liệu chưa có nội dung văn bản đã trích xuất. Hãy trích xuất nội dung trước.';

    public const NOT_FOUND = 'Không tìm thấy quiz cá nhân.';

    private const LOCK_SECONDS = 150;

    private const DAY_SECONDS = 86400;

    public function __construct(
        private readonly OpenAiQuizGenerator $generator,
        private readonly GeneratedQuizValidator $validator,
    ) {}

    public static function rateLimitKey(User $user): string
    {
        return 'personal-quiz-ai:'.$user->id;
    }

    public static function remainingGenerations(User $user): int
    {
        return max(0, RateLimiter::remaining(self::rateLimitKey($user), self::DAILY_GENERATION_LIMIT));
    }

    /**
     * Quiz cá nhân còn hiệu lực của người dùng (không gồm quiz đã xóa mềm).
     */
    public function ownedQuery(User $user): Builder
    {
        return Quiz::query()->where('scope', QuizScope::Personal->value)->where('created_by', $user->id);
    }

    public function findOwned(User $user, string $quizId): Quiz
    {
        $id = filter_var(ltrim($quizId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return ($id === false ? null : $this->ownedQuery($user)->find($id)) ?? abort(404, self::NOT_FOUND);
    }

    /**
     * Câu hỏi theo thứ tự hiển thị (questions.id tăng dần – cùng quy ước với quiz khóa học).
     *
     * @return Collection<int, Question>
     */
    public function questionsOf(Quiz $quiz): Collection
    {
        return $quiz->questions()->orderBy('id')->get();
    }

    /**
     * Thống kê bài làm của chính người dùng theo quiz: số lượt, điểm cao nhất, điểm và thời điểm lần gần nhất.
     *
     * @param  list<int>  $quizIds
     * @return array<int, array{attempts: int, best_score: float|null, last_score: float|null, last_submitted_at: string|null}>
     */
    public function statsFor(User $user, array $quizIds): array
    {
        if ($quizIds === []) {
            return [];
        }

        $stats = [];
        Submission::query()
            ->where('user_id', $user->id)->whereNull('enrollment_id')->whereIn('quiz_id', $quizIds)
            ->orderBy('submitted_at')->orderBy('id')
            ->get(['quiz_id', 'score', 'submitted_at'])
            ->each(function (Submission $submission) use (&$stats) {
                $score = round((float) $submission->score, 2);
                $current = $stats[$submission->quiz_id] ?? ['attempts' => 0, 'best_score' => null];
                $stats[$submission->quiz_id] = [
                    'attempts' => $current['attempts'] + 1,
                    'best_score' => max($current['best_score'] ?? $score, $score),
                    'last_score' => $score,
                    'last_submitted_at' => $submission->submitted_at?->toIso8601String(),
                ];
            });

        return $stats;
    }

    /**
     * Nguồn có thể dùng để tạo quiz: tài liệu cá nhân và học liệu văn bản của các khóa học đã ghi danh (chỉ những nguồn
     * đã có văn bản trích xuất). Không trả nội dung tài liệu.
     *
     * @return list<array{document_id: int, title: string, kind: string, course: array{id: int, title: string}|null}>
     */
    public function sources(User $user): array
    {
        $personal = Document::query()->personal()->where('user_id', $user->id)
            ->where('material_type', 'document')->whereNotNull('content')->where('content', '<>', '')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::MAX_SOURCES)
            ->get(['id', 'title'])
            ->map(fn (Document $document) => [
                'document_id' => (int) $document->id,
                'title' => (string) $document->title,
                'kind' => 'personal',
                'course' => null,
            ]);

        $course = Enrollment::query()->where('user_id', $user->id)->whereHas('course')
            ->with('course:id,title')->orderByDesc('enrolled_at')->orderByDesc('id')->get()
            ->flatMap(fn (Enrollment $enrollment) => $this->usableMaterials($enrollment)
                ->with('document:id,title')->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (CourseDocument $link) => [
                    'document_id' => (int) $link->document_id,
                    'title' => (string) $link->document?->title,
                    'kind' => 'course',
                    'course' => ['id' => (int) $enrollment->course_id, 'title' => (string) $enrollment->course?->title],
                ]));

        return $personal->concat($course)->take(self::MAX_SOURCES)->values()->all();
    }

    /**
     * @param  array{document_id: int, course_id: int|null, question_count: int}  $input
     */
    public function generate(User $user, array $input): Quiz
    {
        $document = $this->resolveSource($user, $input['document_id'], $input['course_id']);
        $content = OpenAiQuizGenerator::prepareContent((string) $document->content);
        if ($content === '') {
            throw ValidationException::withMessages(['document_id' => self::CONTENT_MISSING]);
        }
        $this->ensureBelowLimit($user);

        $lock = Cache::lock('personal-quiz-generate:'.$user->id, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw PersonalQuizException::generationInProgress();
        }

        try {
            $key = self::rateLimitKey($user);
            if (RateLimiter::tooManyAttempts($key, self::DAILY_GENERATION_LIMIT)) {
                throw PersonalQuizException::dailyLimit(self::DAILY_GENERATION_LIMIT);
            }
            RateLimiter::hit($key, self::DAY_SECONDS);

            $result = $this->generator->generate((string) $document->title, $content, $input['question_count']);
            $quiz = $this->validator->validate($result['payload'], Str::limit('Quiz: '.$document->title, 250, ''));

            return DB::transaction(function () use ($user, $document, $quiz, $result): Quiz {
                DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
                $this->ensureBelowLimit($user);

                $created = new Quiz;
                $created->forceFill([
                    'document_id' => $document->id,
                    'created_by' => $user->id,
                    'scope' => QuizScope::Personal,
                    'title' => $quiz['title'],
                    'question_count' => count($quiz['questions']),
                    'generated_by_ai' => true,
                    'ai_model' => mb_substr($result['model'], 0, 100),
                    'generated_at' => now(),
                    'review_status' => null,
                ])->save();

                foreach ($quiz['questions'] as $question) {
                    (new Question)->forceFill([
                        'quiz_id' => $created->id,
                        'content' => $question['content'],
                        'choices_json' => $question['choices'],
                        'correct_answer' => $question['correct_answer'],
                        'explanation' => $question['explanation'],
                    ])->save();
                }

                return $created;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Xóa mềm: bài làm và câu trả lời đã lưu được giữ nguyên (không xóa dây chuyền lịch sử – ERD).
     */
    public function delete(Quiz $quiz): void
    {
        $quiz->delete();
    }

    /**
     * Nguồn hợp lệ của người gọi, kèm nội dung văn bản. Mọi trường hợp không hợp lệ dùng chung một thông báo (không tiết
     * lộ tài liệu của người khác hay của khóa học chưa ghi danh).
     */
    private function resolveSource(User $user, int $documentId, ?int $courseId): Document
    {
        if ($courseId === null) {
            $document = Document::query()->personal()->where('user_id', $user->id)->find($documentId);
        } else {
            $enrollment = Enrollment::query()->where('user_id', $user->id)->where('course_id', $courseId)
                ->whereHas('course')->first();
            $linked = $enrollment !== null
                && $this->usableMaterials($enrollment)->where('document_id', $documentId)->exists();
            $document = $linked ? Document::query()->find($documentId) : null;
        }

        if ($document === null) {
            throw ValidationException::withMessages(['document_id' => self::SOURCE_INVALID]);
        }
        if ($document->isVideo()) {
            throw ValidationException::withMessages(['document_id' => self::CONTENT_MISSING]);
        }

        return $document;
    }

    /**
     * Học liệu văn bản đang hiển thị với lượt đăng ký (cùng điều kiện danh sách học liệu của sinh viên) và đã có văn bản.
     */
    private function usableMaterials(Enrollment $enrollment): Builder
    {
        return CourseDocument::query()
            ->where('course_id', $enrollment->course_id)
            ->visibleToEnrollment($enrollment)
            ->whereHas('document', fn (Builder $q) => $q
                ->whereNull($q->getModel()->qualifyColumn('deleted_at'))
                ->where($q->getModel()->qualifyColumn('scope'), DocumentScope::Course->value)
                ->where($q->getModel()->qualifyColumn('material_type'), 'document')
                ->whereNotNull($q->getModel()->qualifyColumn('content'))
                ->where($q->getModel()->qualifyColumn('content'), '<>', ''));
    }

    private function ensureBelowLimit(User $user): void
    {
        if ($this->ownedQuery($user)->count() >= self::MAX_PER_USER) {
            throw PersonalQuizException::limitReached(self::MAX_PER_USER);
        }
    }
}
