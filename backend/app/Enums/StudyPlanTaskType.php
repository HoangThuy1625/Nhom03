<?php

namespace App\Enums;

/**
 * Loại nhiệm vụ trong lộ trình học do AI đề xuất (lưu trong study_plans.plan_json).
 */
enum StudyPlanTaskType: string
{
    case Study = 'study';
    case Practice = 'practice';
    case Review = 'review';
    case Quiz = 'quiz';
    case Project = 'project';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
