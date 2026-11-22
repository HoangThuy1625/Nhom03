<?php

namespace App\Http\Requests\Admin\Courses;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/admin/courses. Chỉ nhận title, subject, description, level (khớp cột courses).
 * created_by, status, published_at, deleted_at… không bao giờ lấy từ client: chỉ validated() được dùng.
 */
class StoreCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'level' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return CourseValidationMessages::content();
    }
}
