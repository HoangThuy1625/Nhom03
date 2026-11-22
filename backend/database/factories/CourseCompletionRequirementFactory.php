<?php

namespace Database\Factories;

use App\Models\Course;
use App\Models\CourseCompletionRequirement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CourseCompletionRequirement>
 */
class CourseCompletionRequirementFactory extends Factory
{
    protected $model = CourseCompletionRequirement::class;

    public function definition(): array
    {
        return [
            'course_id' => Course::factory(),
            'min_final_score' => 50,
            'required_learning_material_percent' => 80,
            'video_watch_threshold_percent' => 90,
        ];
    }
}
