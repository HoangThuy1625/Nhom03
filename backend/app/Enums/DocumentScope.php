<?php

namespace App\Enums;

/**
 * Phạm vi tài liệu (documents.scope): tài liệu cá nhân của sinh viên hay học liệu khóa học do admin tải lên.
 * Giá trị khớp ENUM trong migration – không đổi khi chưa có migration tương ứng.
 */
enum DocumentScope: string
{
    case Personal = 'personal';
    case Course = 'course';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
