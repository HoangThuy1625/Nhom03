<?php

namespace App\Http\Resources\Student\PersonalQuizzes;

use App\Models\Question;
use App\Models\Quiz;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * Quiz cá nhân của chính sinh viên. Chọn trường TƯỜNG MINH: không có created_by, dữ liệu duyệt; câu hỏi (chế độ đề)
 * KHÔNG kèm correct_answer/explanation – chỉ hiển thị sau khi nộp, từ snapshot bài làm.
 *
 * stats: {attempts, best_score, last_score, last_submitted_at} của chính người gọi (do controller tính sẵn).
 *
 * @mixin Quiz
 */
class PersonalQuizResource extends JsonResource
{
    /**
     * @param  array{attempts: int, best_score: float|null, last_score: float|null, last_submitted_at: string|null}|null  $stats
     * @param  Collection<int, Question>|null  $questions  có → chế độ đề (làm bài)
     */
    public function __construct(Quiz $quiz, private readonly ?array $stats = null, private readonly ?Collection $questions = null)
    {
        parent::__construct($quiz);
    }

    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'title' => $this->title,
            'question_count' => $this->question_count,
            'source' => [
                'document_id' => $this->document_id,
                'title' => $this->document?->title,
                'available' => $this->document !== null && ! $this->document->trashed(),
            ],
            'ai_model' => $this->ai_model,
            'created_at' => $this->created_at?->toIso8601String(),
            'stats' => [
                'attempts' => $this->stats['attempts'] ?? 0,
                'best_score' => $this->stats['best_score'] ?? null,
                'last_score' => $this->stats['last_score'] ?? null,
                'last_submitted_at' => $this->stats['last_submitted_at'] ?? null,
            ],
        ];

        if ($this->questions !== null) {
            $data['questions'] = $this->questions->values()->map(fn (Question $question, int $index) => [
                'id' => $question->id,
                'position' => $index + 1,
                'content' => $question->content,
                'choices' => array_map(
                    fn (array $choice) => ['key' => $choice['key'], 'text' => $choice['text']],
                    $question->choices_json,
                ),
            ])->all();
        }

        return $data;
    }
}
