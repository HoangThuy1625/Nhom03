<?php

namespace App\Http\Requests\Admin\Courses;

use App\Enums\CourseStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /api/admin/courses?status=&q=&page=&per_page= (khóa học đã xóa mềm không hiển thị – F9).
 */
class ListCoursesRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 10;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(CourseStatus::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function messages(): array
    {
        return [
            'status.enum' => 'Trạng thái khóa học không hợp lệ.',
            'q.max' => 'Từ khóa tìm kiếm không được vượt quá 100 ký tự.',
            'page.integer' => 'Số trang không hợp lệ.',
            'page.min' => 'Số trang không hợp lệ.',
            'per_page.integer' => 'Số khóa học mỗi trang không hợp lệ.',
            'per_page.min' => 'Số khóa học mỗi trang không hợp lệ.',
            'per_page.max' => 'Mỗi trang hiển thị tối đa 50 khóa học.',
        ];
    }
}
