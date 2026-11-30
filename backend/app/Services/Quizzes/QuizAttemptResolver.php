<?php

namespace App\Services\Quizzes;

use App\Enums\QuizScope;
use App\Http\Controllers\Concerns\ResolvesStudentCourse;
use App\Models\CourseQuiz;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;

/**
 * Xác định quiz khóa học mà sinh viên được phép làm (request mới – ERD mục 4.7 bước 4, 4.7.1; P3-D18/D20, N3).
 *
 *  1. Khóa học tồn tại, chưa xóa mềm và sinh viên được xem (CoursePolicy::view: đang công bố, hoặc đã đăng ký – kể cả
 *     đã gỡ công bố). Dùng lại đúng ResolvesStudentCourse của các API sinh viên hiện có.
 *  2. Enrollment của CHÍNH người gọi trong khóa học.
 *  3. Quiz đang liên kết với khóa học (course_quizzes), scope course, approved, chưa xóa mềm.
 *  4. Câu hỏi của quiz theo questions.id tăng dần; số câu thực tế = quizzes.question_count và trong 5–20 (N3).
 *  5. Từng câu hỏi đủ dữ liệu để hiển thị và chấm (cùng quy tắc mục 4.5): nội dung, đúng 4 lựa chọn key A–D theo thứ
 *     tự có text, correct_answer A–D, explanation.
 *
 * Mọi trường hợp không đạt → 404 với cùng thông báo (không tiết lộ lý do). Không xác định official/practice ở đây –
 * loại lượt làm chỉ được quyết định khi nộp bài, sau khi khóa enrollment trong transaction.
 */
class QuizAttemptResolver
{
    use ResolvesStudentCourse;

    public const NOT_FOUND = 'Không tìm thấy quiz của khóa học.';

    public const MIN_QUESTIONS = 5;

    public const MAX_QUESTIONS = 20;

    private const CHOICE_KEYS = ['A', 'B', 'C', 'D'];

    /**
     * Sinh viên $student là người đang đăng nhập (CoursePolicy kiểm tra qua Gate của request hiện tại).
     */
    public function resolve(User $student, string $courseId, string $quizId): QuizAttempt
    {
        $course = $this->findVisibleCourse($courseId);
        $enrollment = $this->ownEnrollment($student, $course, self::NOT_FOUND);

        $id = filter_var(ltrim($quizId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $link = $id === false ? null : CourseQuiz::query()->where('course_id', $course->id)->where('quiz_id', $id)->first();
        $quiz = $link === null ? null : Quiz::query()
            ->whereKey($link->quiz_id)
            ->approved()
            ->where('scope', QuizScope::Course->value)
            ->first();
        if ($quiz === null || $quiz->question_count < self::MIN_QUESTIONS || $quiz->question_count > self::MAX_QUESTIONS) {
            abort(404, self::NOT_FOUND);
        }

        $questions = $quiz->questions()->orderBy('id')->get();
        if ($questions->count() !== $quiz->question_count || ! $questions->every(fn (Question $q) => $this->isUsable($q))) {
            abort(404, self::NOT_FOUND);
        }

        return new QuizAttempt($course, $enrollment, $link, $quiz, $questions);
    }

    private function isUsable(Question $question): bool
    {
        $choices = $question->choices_json;
        if (! $this->filled($question->content) || ! is_array($choices) || ! array_is_list($choices)
            || count($choices) !== count(self::CHOICE_KEYS)) {
            return false;
        }
        foreach ($choices as $index => $choice) {
            if (! is_array($choice) || ($choice['key'] ?? null) !== self::CHOICE_KEYS[$index] || ! $this->filled($choice['text'] ?? null)) {
                return false;
            }
        }

        return in_array($question->correct_answer, self::CHOICE_KEYS, true) && $this->filled($question->explanation);
    }

    private function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
