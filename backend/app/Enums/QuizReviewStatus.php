<?php

namespace App\Enums;

/**
 * Trạng thái duyệt quiz khóa học (quizzes.review_status); NULL với quiz cá nhân. Một chiều: pending → approved | rejected.
 * Giá trị khớp ENUM trong migration – không đổi khi chưa có migration tương ứng.
 */
enum QuizReviewStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
