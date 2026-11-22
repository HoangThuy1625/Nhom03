<?php

namespace Database\Factories;

use App\Models\Question;
use App\Models\Quiz;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Question>
 */
class QuestionFactory extends Factory
{
    protected $model = Question::class;

    public function definition(): array
    {
        return [
            'quiz_id' => Quiz::factory(),
            'content' => fake()->sentence().'?',
            'choices_json' => [
                ['key' => 'A', 'text' => 'Lựa chọn A'],
                ['key' => 'B', 'text' => 'Lựa chọn B'],
                ['key' => 'C', 'text' => 'Lựa chọn C'],
                ['key' => 'D', 'text' => 'Lựa chọn D'],
            ],
            'correct_answer' => 'A',
            'explanation' => 'Giải thích đáp án.',
        ];
    }
}
