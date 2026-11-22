<?php

namespace App\Enums;

/**
 * Trạng thái khóa học (courses.status).
 * Giá trị khớp ENUM trong migration – không đổi khi chưa có migration tương ứng.
 */
enum CourseStatus: string
{
    case Draft = 'draft';
    case Published = 'published';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
