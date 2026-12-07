<?php

namespace Database\Factories;

use App\Enums\LearningGoalStatus;
use App\Models\LearningGoal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Mục tiêu học tập hợp lệ – chỉ dùng trong test (ứng dụng tạo mục tiêu qua API sinh viên).
 *
 * @extends Factory<LearningGoal>
 */
class LearningGoalFactory extends Factory
{
    protected $model = LearningGoal::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'goal' => 'Hoàn thành khóa học trong tháng này',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(30)->toDateString(),
            'status' => LearningGoalStatus::InProgress->value,
        ];
    }

    public function status(LearningGoalStatus $status): static
    {
        return $this->state(fn () => ['status' => $status->value]);
    }
}
