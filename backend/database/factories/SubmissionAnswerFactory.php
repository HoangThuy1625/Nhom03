<?php

namespace Database\Factories;

use App\Models\Question;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Câu trả lời kèm snapshot hợp lệ với schema M2 – chỉ dùng trong test. Mặc định là câu trả lời đúng ('A' = 'A');
 * wrong()/skipped() cho câu sai/bỏ qua. Snapshot không tự đồng bộ với câu hỏi thật – test cần khớp thì truyền giá trị.
 *
 * @extends Factory<SubmissionAnswer>
 */
class SubmissionAnswerFactory extends Factory
{
    protected $model = SubmissionAnswer::class;

    public function definition(): array
    {
        return [
            'submission_id' => Submission::factory(),
            'question_id' => Question::factory(),
            'question_position' => 1,
            'question_content_snapshot' => fake()->sentence().'?',
            'choices_snapshot' => [
                ['key' => 'A', 'text' => 'Lựa chọn A'],
                ['key' => 'B', 'text' => 'Lựa chọn B'],
                ['key' => 'C', 'text' => 'Lựa chọn C'],
                ['key' => 'D', 'text' => 'Lựa chọn D'],
            ],
            'explanation_snapshot' => 'Giải thích đáp án.',
            'selected_answer' => 'A',
            'is_correct' => true,
            'correct_answer_snapshot' => 'A',
        ];
    }

    public function wrong(): static
    {
        return $this->state(fn () => ['selected_answer' => 'B', 'is_correct' => false]);
    }

    public function skipped(): static
    {
        return $this->state(fn () => ['selected_answer' => null, 'is_correct' => false]);
    }
}
