<?php

namespace App\Http\Requests\Admin\Courses;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/admin/courses/{course}: chỉ các trường nội dung; trường nào gửi lên thì phải hợp lệ.
 * Không đổi được status/published_at/created_by (chỉ đổi trạng thái qua publish/unpublish).
 */
class UpdateCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'subject' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'level' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return CourseValidationMessages::content();
    }
}
