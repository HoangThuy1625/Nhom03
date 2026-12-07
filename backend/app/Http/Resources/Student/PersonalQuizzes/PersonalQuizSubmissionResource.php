<?php

namespace App\Http\Resources\Student\PersonalQuizzes;

use App\Models\Submission;
use App\Models\SubmissionAnswer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Bài làm quiz cá nhân, dựng HOÀN TOÀN từ snapshot đã lưu (không đọc câu hỏi hiện tại). Không trả user_id,
 * enrollment_id, client_attempt_token. Chế độ tóm tắt (lịch sử) không kèm answers.
 *
 * @mixin Submission
 */
class PersonalQuizSubmissionResource extends JsonResource
{
    public function __construct(Submission $submission, private readonly bool $withAnswers = true)
    {
        parent::__construct($submission);
    }

    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'quiz_id' => $this->quiz_id,
            'attempt_type' => $this->attempt_type->value,
            'score' => $this->score,
            'correct_count' => $this->correct_count,
            'question_count' => $this->question_count_snapshot,
            'time_spent_seconds' => $this->time_spent_seconds,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
        ];

        if ($this->withAnswers) {
            $data['answers'] = $this->answers->map(fn (SubmissionAnswer $answer) => [
                'position' => $answer->question_position,
                'question_id' => $answer->question_id,
                'content' => $answer->question_content_snapshot,
                'choices' => $answer->choices_snapshot,
                'selected_answer' => $answer->selected_answer,
                'correct_answer' => $answer->correct_answer_snapshot,
                'is_correct' => $answer->is_correct,
                'explanation' => $answer->explanation_snapshot,
            ])->values()->all();
        }

        return $data;
    }
}
