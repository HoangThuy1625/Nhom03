<?php

namespace Database\Factories;

use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\Quiz;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CourseQuiz>
 */
class CourseQuizFactory extends Factory
{
    protected $model = CourseQuiz::class;

    public function definition(): array
    {
        return [
            'course_id' => Course::factory(),
            'quiz_id' => Quiz::factory()->approved(),
            'is_required' => false,
            'sort_order' => 0,
        ];
    }

    public function required(): static
    {
        return $this->state(fn () => ['is_required' => true]);
    }
}
