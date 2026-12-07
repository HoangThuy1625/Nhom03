<?php

namespace Database\Factories;

use App\Enums\StudyPlanLevel;
use App\Models\StudyPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Lộ trình học hợp lệ – chỉ dùng trong test (ứng dụng tạo lộ trình qua AI).
 *
 * @extends Factory<StudyPlan>
 */
class StudyPlanFactory extends Factory
{
    protected $model = StudyPlan::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'subject' => 'Cơ sở dữ liệu',
            'duration_weeks' => 4,
            'level' => StudyPlanLevel::Beginner->value,
            'plan_json' => [
                'version' => StudyPlan::PLAN_VERSION,
                'inputs' => ['course_id' => null, 'course_title' => null, 'hours_per_week' => 6, 'focus' => null],
                'basis' => ['mode' => 'subject'],
                'overview' => 'Lộ trình mẫu.',
                'stages' => [[
                    'id' => 's1', 'title' => 'Nền tảng', 'week_start' => 1, 'week_end' => 2, 'objective' => 'Nắm khái niệm.',
                    'tasks' => [
                        ['id' => 's1t1', 'title' => 'Đọc tài liệu', 'description' => '', 'type' => 'study', 'minutes' => 60,
                            'ref' => null, 'done' => false, 'done_at' => null],
                        ['id' => 's1t2', 'title' => 'Làm bài tập', 'description' => '', 'type' => 'practice', 'minutes' => 45,
                            'ref' => null, 'done' => false, 'done_at' => null],
                    ],
                ]],
                'tips' => [],
                'model' => 'factory',
                'generated_at' => now()->toIso8601String(),
            ],
        ];
    }
}
