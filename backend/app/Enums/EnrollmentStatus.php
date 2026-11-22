<?php

namespace App\Enums;

/**
 * Trạng thái lượt đăng ký (enrollments.status); completed chỉ do logic hoàn thành (P0.3) đặt.
 * Giá trị khớp ENUM trong migration – không đổi khi chưa có migration tương ứng.
 */
enum EnrollmentStatus: string
{
    case InProgress = 'in_progress';
    case Completed = 'completed';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
