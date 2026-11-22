<?php

namespace App\Http\Requests\Admin\Courses;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/admin/courses/{course}/unpublish – gỡ công bố bắt buộc lý do (R4).
 */
class UnpublishCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Vui lòng nhập lý do gỡ công bố.',
            'reason.string' => 'Lý do gỡ công bố không hợp lệ.',
            'reason.max' => 'Lý do gỡ công bố không được vượt quá 1000 ký tự.',
        ];
    }
}
