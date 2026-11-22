<?php

namespace App\Services\Courses;

use App\Enums\DocumentScope;
use App\Enums\QuizScope;
use App\Models\Course;
use App\Models\CourseCompletionRequirement;
use App\Models\Question;
use App\Models\Quiz;
use Illuminate\Database\Eloquent\Builder;

/**
 * Điều kiện công bố khóa học – đúng 9 điều kiện của ERD_DATABASE_STATUS.md mục 4.2 (không có tham số bỏ qua).
 * Điều kiện 1 (chưa xóa mềm) do việc tìm/khóa khóa học bảo đảm; điều kiện 2 (đang draft) do service trả 409.
 * Hàm này kiểm tra điều kiện 3–9 và trả về MỌI điều kiện chưa đạt.
 */
class CoursePublicationChecker
{
    public const MIN_REQUIRED_QUESTIONS = 5;

    public const MAX_REQUIRED_QUESTIONS = 20;

    private const CHOICE_KEYS = ['A', 'B', 'C', 'D'];

    /**
     * @return list<array{code: string, message: string, quiz_id?: int}>
     */
    public function failures(Course $course): array
    {
        $failures = [];

        // 3. Tiêu đề và môn học hợp lệ
        if (! $this->validText($course->title)) {
            $failures[] = $this->failure('title_invalid', 'Tiêu đề khóa học không hợp lệ.');
        }
        if (! $this->validText($course->subject)) {
            $failures[] = $this->failure('subject_invalid', 'Môn học của khóa học không hợp lệ.');
        }

        // 4. Có điều kiện hoàn thành hợp lệ
        $requirement = $course->completionRequirement()->first();
        if ($requirement === null) {
            $failures[] = $this->failure('completion_requirements_missing', 'Chưa cấu hình điều kiện hoàn thành.');
        } elseif (! $this->validRequirement($requirement)) {
            $failures[] = $this->failure('completion_requirements_invalid', 'Điều kiện hoàn thành không hợp lệ.');
        }

        // 5. Có ít nhất một học liệu đang dùng (chưa ngừng sử dụng, scope course, chưa xóa mềm)
        if (! $this->activeMaterials($course)->exists()) {
            $failures[] = $this->failure('no_active_material', 'Khóa học chưa có học liệu đang sử dụng.');
        }

        // 6. Có ít nhất một quiz bắt buộc; 7–9. mọi quiz bắt buộc đều hợp lệ
        $required = $course->courseQuizzes()->where('is_required', true)->with(['quiz.questions'])->orderBy('id')->get();
        if ($required->isEmpty()) {
            $failures[] = $this->failure('no_required_quiz', 'Khóa học chưa có quiz bắt buộc.');
        }
        foreach ($required as $link) {
            array_push($failures, ...($link->quiz === null
                ? [$this->failure('required_quiz_not_approved', 'Quiz bắt buộc chưa được duyệt hoặc không còn hiệu lực.', (int) $link->quiz_id)]
                : $this->requiredQuizFailures($course, $link->quiz)));
        }

        return $failures;
    }

    /**
     * Học liệu đang dùng của khóa học.
     */
    public function activeMaterials(Course $course): Builder
    {
        return $course->courseDocuments()->active()->whereHas('document', fn (Builder $q) => $q
            ->whereNull($q->getModel()->qualifyColumn('deleted_at'))
            ->where($q->getModel()->qualifyColumn('scope'), DocumentScope::Course->value))
            ->getQuery();
    }

    /**
     * Điều kiện 7–9 cho MỘT quiz nếu là quiz bắt buộc của khóa học. Dùng chung cho kiểm tra công bố và cho API quản lý
     * quiz khóa học (P0.2b-4: gắn quiz bắt buộc, chuyển is_required false → true) – một bộ quy tắc duy nhất.
     *
     * @return list<array{code: string, message: string, quiz_id: int}>
     */
    public function requiredQuizFailures(Course $course, Quiz $quiz): array
    {
        $quizId = (int) $quiz->id;
        $failures = [];

        // 7. scope course, do AI tạo, đã duyệt, chưa xóa mềm
        if ($quiz->trashed() || $quiz->scope !== QuizScope::Course || ! $quiz->generated_by_ai || ! $quiz->isApproved()) {
            $failures[] = $this->failure('required_quiz_not_approved', 'Quiz bắt buộc chưa được duyệt hoặc không còn hiệu lực.', $quizId);
        }

        // 8. 5 ≤ question_count ≤ 20 (backend tự kiểm tra, không dựa vào CHECK MySQL) và
        //    validCount === question_count === actualQuestionCount: MỌI câu hỏi đều hợp lệ, một câu lỗi → quiz không đạt
        $questions = $quiz->questions;
        $questionCount = (int) $quiz->question_count;
        $actualQuestionCount = $questions->count();
        $validCount = $questions->filter(fn (Question $q) => $this->validQuestion($q))->count();
        if ($questionCount < self::MIN_REQUIRED_QUESTIONS
            || $questionCount > self::MAX_REQUIRED_QUESTIONS
            || $actualQuestionCount !== $questionCount
            || $validCount !== $actualQuestionCount) {
            $failures[] = $this->failure('required_quiz_invalid_questions', 'Quiz bắt buộc chưa đủ câu hỏi hợp lệ.', $quizId);
        }

        // 9. Tài liệu nguồn thuộc học liệu đang dùng của CHÍNH khóa học này, chưa xóa mềm
        if (! $this->activeMaterials($course)->where('document_id', $quiz->document_id)->exists()) {
            $failures[] = $this->failure('required_quiz_source_not_in_course', 'Tài liệu nguồn của quiz bắt buộc không còn là học liệu của khóa học.', $quizId);
        }

        return $failures;
    }

    /**
     * Một câu hỏi hợp lệ (ERD_DATABASE_STATUS.md mục 4.5): nội dung không rỗng; choices_json là mảng đúng 4 phần tử
     * với key A, B, C, D đúng thứ tự; text từng lựa chọn không rỗng và không trùng nhau (sau khi chuẩn hóa khoảng trắng,
     * không phân biệt hoa thường); correct_answer đúng một trong A–D (chữ hoa); explanation không rỗng.
     */
    private function validQuestion(Question $question): bool
    {
        if (! $this->filled($question->content)) {
            return false;
        }

        $choices = $question->choices_json;
        if (! is_array($choices) || ! array_is_list($choices) || count($choices) !== count(self::CHOICE_KEYS)) {
            return false;
        }
        $texts = [];
        foreach ($choices as $index => $choice) {
            if (! is_array($choice) || ($choice['key'] ?? null) !== self::CHOICE_KEYS[$index] || ! $this->filled($choice['text'] ?? null)) {
                return false;
            }
            $texts[] = mb_strtolower($this->normalizeWhitespace($choice['text']));
        }

        return count(array_unique($texts)) === count(self::CHOICE_KEYS)
            && in_array($question->correct_answer, self::CHOICE_KEYS, true)
            && $this->filled($question->explanation);
    }

    private function filled(mixed $value): bool
    {
        return is_string($value) && $this->normalizeWhitespace($value) !== '';
    }

    private function normalizeWhitespace(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private function validRequirement(CourseCompletionRequirement $requirement): bool
    {
        $score = (float) $requirement->min_final_score;

        return $score >= 0 && $score <= 100
            && $requirement->required_learning_material_percent >= 0 && $requirement->required_learning_material_percent <= 100
            && $requirement->video_watch_threshold_percent >= 1 && $requirement->video_watch_threshold_percent <= 100;
    }

    private function validText(?string $value): bool
    {
        return $value !== null && trim($value) !== '' && mb_strlen($value) <= 255;
    }

    /**
     * @return array{code: string, message: string, quiz_id?: int}
     */
    private function failure(string $code, string $message, ?int $quizId = null): array
    {
        return $quizId === null
            ? ['code' => $code, 'message' => $message]
            : ['code' => $code, 'message' => $message, 'quiz_id' => $quizId];
    }
}
