<?php

namespace App\Http\Resources\Student;

use App\Models\Question;
use App\Services\Quizzes\QuizAttempt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Đề quiz cho sinh viên trước khi nộp (ERD mục 4.7.1 – API lấy đề). Chọn trường TƯỜNG MINH: không có correct_answer,
 * explanation, document_id, ai_model, dữ liệu duyệt hay dữ liệu cá nhân. position = thứ tự theo questions.id (1…n).
 *
 * @property-read QuizAttempt $resource
 */
class StudentQuizAttemptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $attempt = $this->resource;

        return [
            'id' => $attempt->quiz->id,
            'title' => $attempt->quiz->title,
            'question_count' => $attempt->quiz->question_count,
            'is_required' => $attempt->link->is_required,
            'questions' => $attempt->questions->values()->map(fn (Question $question, int $index) => [
                'id' => $question->id,
                'position' => $index + 1,
                'content' => $question->content,
                'choices' => array_map(
                    fn (array $choice) => ['key' => $choice['key'], 'text' => $choice['text']],
                    $question->choices_json,
                ),
            ])->all(),
        ];
    }
}
