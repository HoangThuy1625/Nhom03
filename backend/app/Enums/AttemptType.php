<?php

namespace App\Enums;

/**
 * Loại lượt làm quiz khóa học (submissions.attempt_type – migration 2026_11_29_000002, ERD mục 4.7 R7).
 * Backend tự xác định khi nộp bài (enrollment in_progress → official, completed → practice); không nhận từ client.
 * Giá trị khớp ENUM trong migration – không đổi khi chưa có migration tương ứng.
 */
enum AttemptType: string
{
    case Official = 'official';
    case Practice = 'practice';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
