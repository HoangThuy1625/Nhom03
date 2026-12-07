<?php

namespace App\Enums;

/**
 * Trạng thái mục tiêu học tập (learning_goals.status – migration 2026_11_06_143313). Giá trị khớp ENUM trong migration.
 */
enum LearningGoalStatus: string
{
    case InProgress = 'in_progress';
    case Done = 'done';
    case Cancelled = 'cancelled';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
