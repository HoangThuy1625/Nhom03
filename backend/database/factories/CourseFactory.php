<?php

namespace Database\Factories;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Course>
 */
class CourseFactory extends Factory
{
    protected $model = Course::class;

    public function definition(): array
    {
        return [
            'created_by' => User::factory()->admin(),
            'title' => 'Khóa học '.fake()->words(3, true),
            'description' => fake()->sentence(),
            'subject' => fake()->randomElement(['Toán rời rạc', 'Cơ sở dữ liệu', 'Lập trình web']),
            'level' => null,
            'status' => CourseStatus::Draft->value,
            'published_at' => null,
        ];
    }

    public function published(): static
    {
        return $this->state(fn () => [
            'status' => CourseStatus::Published->value,
            'published_at' => now(),
        ]);
    }
}
