<?php

namespace App\Http\Resources\Admin;

use App\Models\Question;
use App\Models\Quiz;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Quiz AI của khóa học cho ADMIN (xem trước để duyệt). Câu hỏi kèm đáp án đúng và giải thích CHỈ có ở API quản trị
 * (route role:admin) – API sinh viên dùng resource riêng không có hai trường này.
 *
 * @mixin Quiz
 */
class AdminAiQuizResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $link = $this->relationLoaded('courseQuiz') ? $this->courseQuiz : null;

        return [
            'id' => $this->id,
            'title' => $this->title,
            'document_id' => $this->document_id,
            'source_title' => $this->relationLoaded('document') ? $this->document?->title : null,
            'question_count' => $this->question_count,
            'ai_model' => $this->ai_model,
            'generated_at' => $this->generated_at?->toIso8601String(),
            'review_status' => $this->review_status?->value,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'review_note' => $this->review_note,
            'linked_course_id' => $link?->course_id,
            'is_required' => $link?->is_required,
            'questions' => $this->whenLoaded('questions', fn () => $this->questions->sortBy('id')->values()->map(
                fn (Question $question, int $index) => [
                    'id' => $question->id,
                    'position' => $index + 1,
                    'content' => $question->content,
                    'choices' => $question->choices_json,
                    'correct_answer' => $question->correct_answer,
                    'explanation' => $question->explanation,
                ],
            )->all()),
        ];
    }
}
