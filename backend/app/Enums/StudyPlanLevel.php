<?php

namespace App\Enums;

/**
 * Trình độ xuất phát của lộ trình học (study_plans.level – cột VARCHAR, giá trị do ứng dụng kiểm soát).
 */
enum StudyPlanLevel: string
{
    case Beginner = 'beginner';
    case Intermediate = 'intermediate';
    case Advanced = 'advanced';

    public function label(): string
    {
        return match ($this) {
            self::Beginner => 'Mới bắt đầu',
            self::Intermediate => 'Đã có kiến thức cơ bản',
            self::Advanced => 'Muốn nâng cao',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
