<?php

namespace App\Http\Resources\Student;

use App\Models\Submission;
use App\Models\SubmissionAnswer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * SubmissionResult (ERD mục 4.7.1): dựng HOÀN TOÀN từ dữ liệu đã lưu (snapshot), không đọc questions/quizzes hiện tại.
 * Sau khi nộp mới hiển thị lựa chọn, đáp án đúng, đúng/sai và giải thích (D4). Không trả user_id, enrollment_id,
 * client_attempt_token; không có quiz_title (N10). Cần nạp sẵn quan hệ enrollment và answers.
 *
 * @mixin Submission
 */
class StudentSubmissionResultResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'course_id' => $this->enrollment->course_id,
            'quiz_id' => $this->quiz_id,
            'attempt_type' => $this->attempt_type->value,
            'score' => $this->score,
            'correct_count' => $this->correct_count,
            'question_count' => $this->question_count_snapshot,
            'time_spent_seconds' => $this->time_spent_seconds,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'answers' => $this->answers->map(fn (SubmissionAnswer $answer) => [
                'position' => $answer->question_position,
                'question_id' => $answer->question_id,
                'content' => $answer->question_content_snapshot,
                'choices' => $answer->choices_snapshot,
                'selected_answer' => $answer->selected_answer,
                'correct_answer' => $answer->correct_answer_snapshot,
                'is_correct' => $answer->is_correct,
                'explanation' => $answer->explanation_snapshot,
            ])->values()->all(),
        ];
    }
}
