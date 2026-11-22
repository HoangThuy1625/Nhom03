<?php

namespace Database\Factories;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseStatusHistory;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CourseStatusHistory>
 */
class CourseStatusHistoryFactory extends Factory
{
    protected $model = CourseStatusHistory::class;

    public function definition(): array
    {
        return [
            'course_id' => Course::factory(),
            'performed_by' => User::factory()->admin(),
            'from_status' => null,
            'to_status' => CourseStatus::Draft->value,
            'reason' => null,
            'performed_at' => now(),
        ];
    }
}
