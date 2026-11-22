<?php

namespace App\Enums;

/**
 * Phạm vi quiz (quizzes.scope): quiz cá nhân hay quiz khóa học.
 * Giá trị khớp ENUM trong migration – không đổi khi chưa có migration tương ứng.
 */
enum QuizScope: string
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
