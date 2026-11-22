<?php

namespace App\Http\Requests\Student\Courses;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/student/courses?q=&subject=&page=&per_page= và GET /api/student/my-courses?page=&per_page=.
 * Không nhận status/published_at/created_by: danh mục luôn chỉ gồm khóa học published, chưa xóa mềm.
 */
class ListStudentCoursesRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 10;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'subject' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function messages(): array
    {
        return [
            'q.max' => 'Từ khóa tìm kiếm không được vượt quá 100 ký tự.',
            'subject.max' => 'Tên môn học không được vượt quá 255 ký tự.',
            'page.integer' => 'Số trang không hợp lệ.',
            'page.min' => 'Số trang không hợp lệ.',
            'per_page.integer' => 'Số khóa học mỗi trang không hợp lệ.',
            'per_page.min' => 'Số khóa học mỗi trang không hợp lệ.',
            'per_page.max' => 'Mỗi trang hiển thị tối đa 50 khóa học.',
        ];
    }
}
