<?php

namespace App\Http\Requests\Admin\Courses\Materials;

/**
 * Thông báo lỗi dùng chung cho sort_order của học liệu.
 */
final class SortOrderMessages
{
    /**
     * @return array<string, string>
     */
    public static function all(): array
    {
        return [
            'sort_order.required' => 'Vui lòng nhập thứ tự hiển thị.',
            'sort_order.integer' => 'Thứ tự hiển thị phải là số nguyên.',
            'sort_order.min' => 'Thứ tự hiển thị không được nhỏ hơn 0.',
            'sort_order.max' => 'Thứ tự hiển thị không được vượt quá '.StoreCourseMaterialRequest::MAX_SORT_ORDER.'.',
        ];
    }
}
