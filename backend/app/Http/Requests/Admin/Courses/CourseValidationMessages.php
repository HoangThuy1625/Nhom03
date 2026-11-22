<?php

namespace App\Http\Requests\Admin\Courses;

/**
 * Thông báo lỗi dùng chung cho các trường nội dung khóa học.
 */
final class CourseValidationMessages
{
    /**
     * @return array<string, string>
     */
    public static function content(): array
    {
        return [
            'title.required' => 'Vui lòng nhập tiêu đề khóa học.',
            'title.string' => 'Tiêu đề khóa học không hợp lệ.',
            'title.max' => 'Tiêu đề khóa học không được vượt quá 255 ký tự.',
            'subject.required' => 'Vui lòng nhập môn học.',
            'subject.string' => 'Môn học không hợp lệ.',
            'subject.max' => 'Tên môn học không được vượt quá 255 ký tự.',
            'description.string' => 'Mô tả khóa học không hợp lệ.',
            'description.max' => 'Mô tả khóa học không được vượt quá 5000 ký tự.',
            'level.string' => 'Trình độ không hợp lệ.',
            'level.max' => 'Trình độ không được vượt quá 100 ký tự.',
        ];
    }
}
