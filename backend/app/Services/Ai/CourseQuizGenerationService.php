<?php

namespace App\Services\Ai;

use App\Enums\QuizReviewStatus;
use App\Enums\QuizScope;
use App\Exceptions\CourseRuleException;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;
use App\Services\Courses\CoursePublicationChecker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * AI tạo quiz cho khóa học từ học liệu đã trích xuất (AI-MVP), và duyệt/từ chối quiz đó.
 *
 *  1. Học liệu phải là học liệu ĐANG DÙNG của chính khóa học (cùng định nghĩa điều kiện công bố) và đã có văn bản trích xuất.
 *  2. Gọi AI NGOÀI transaction (có thể mất vài chục giây), kiểm tra độc lập đầu ra (GeneratedQuizValidator).
 *  3. Chỉ khi hợp lệ: một transaction tạo quiz (scope course, generated_by_ai, ai_model, generated_at,
 *     review_status = pending) + đủ câu hỏi. Lỗi bất kỳ → không lưu gì.
 *  4. Quiz mới CHƯA gắn vào khóa học và CHƯA dùng được: sinh viên chỉ thấy quiz approved đã gắn (QuizAttemptResolver);
 *     quiz bắt buộc phải approved (CoursePublicationChecker). Gắn quiz dùng API sẵn có (CourseQuizService::attach).
 *
 * Duyệt/từ chối chỉ áp dụng cho quiz đang pending, khóa dòng quiz trong transaction; từ chối bắt buộc có lý do.
 */
class CourseQuizGenerationService
{
    public const DOCUMENT_INVALID = 'Học liệu không phải học liệu đang dùng của khóa học này.';

    public const CONTENT_MISSING = 'Học liệu chưa có nội dung văn bản đã trích xuất. Hãy trích xuất nội dung trước.';

    public const VIDEO_SOURCE = 'Học liệu video không có nội dung văn bản nên không dùng để tạo quiz bằng AI.';

    public function __construct(
        private readonly OpenAiQuizGenerator $generator,
        private readonly GeneratedQuizValidator $validator,
        private readonly CoursePublicationChecker $checker,
    ) {}

    public function generate(Course $course, User $admin, int $documentId, int $questionCount): Quiz
    {
        $link = $this->checker->activeMaterials($course)->where('document_id', $documentId)->first();
        if ($link === null) {
            throw ValidationException::withMessages(['document_id' => self::DOCUMENT_INVALID]);
        }
        $document = Document::query()->select(['id', 'title', 'material_type', 'content'])->find($documentId);
        // P0.5 V-2: video không có văn bản – từ chối rõ ràng trước khi gọi AI
        if ($document?->isVideo()) {
            throw ValidationException::withMessages(['document_id' => self::VIDEO_SOURCE]);
        }
        $content = $document === null ? '' : OpenAiQuizGenerator::prepareContent((string) $document->content);
        if ($content === '') {
            throw ValidationException::withMessages(['document_id' => self::CONTENT_MISSING]);
        }

        $result = $this->generator->generate($document->title, $content, $questionCount);
        $quiz = $this->validator->validate($result['payload'], 'Quiz: '.$document->title);

        return DB::transaction(function () use ($admin, $documentId, $quiz, $result): Quiz {
            $created = new Quiz;
            $created->forceFill([
                'document_id' => $documentId,
                'created_by' => $admin->id,
                'scope' => QuizScope::Course,
                'title' => $quiz['title'],
                'question_count' => count($quiz['questions']),
                'generated_by_ai' => true,
                'ai_model' => mb_substr($result['model'], 0, 100),
                'generated_at' => now(),
                'review_status' => QuizReviewStatus::Pending,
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

            return $created->load('questions');
        });
    }

    public function approve(Course $course, Quiz $quiz, User $admin): Quiz
    {
        return $this->review($course, $quiz, $admin, QuizReviewStatus::Approved, null);
    }

    public function reject(Course $course, Quiz $quiz, User $admin, string $note): Quiz
    {
        return $this->review($course, $quiz, $admin, QuizReviewStatus::Rejected, $note);
    }

    /**
     * Quiz AI thuộc khóa học: scope course, nguồn là một học liệu (mọi liên kết, kể cả đã ngừng sử dụng) của khóa học.
     */
    public function quizzesOf(Course $course): Builder
    {
        return Quiz::query()
            ->where('scope', QuizScope::Course->value)
            ->where('generated_by_ai', true)
            ->whereIn('document_id', CourseDocument::query()->where('course_id', $course->id)->select('document_id'));
    }

    private function review(Course $course, Quiz $quiz, User $admin, QuizReviewStatus $status, ?string $note): Quiz
    {
        return DB::transaction(function () use ($course, $quiz, $admin, $status, $note): Quiz {
            $locked = $this->quizzesOf($course)->whereKey($quiz->id)->lockForUpdate()->first()
                ?? abort(404, 'Không tìm thấy quiz AI của khóa học.');
            if ($locked->review_status !== QuizReviewStatus::Pending) {
                throw CourseRuleException::quizNotPending();
            }

            $locked->forceFill([
                'review_status' => $status,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'review_note' => $note,
            ])->save();

            return $locked->load('questions');
        });
    }
}
