<?php

namespace App\Enums;

/**
 * Loại học liệu (documents.material_type). P0.2 chỉ dùng Document; Video thuộc P0.3.
 * Giá trị khớp ENUM trong migration – không đổi khi chưa có migration tương ứng.
 */
enum MaterialType: string
{
    case Document = 'document';
    case Video = 'video';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
