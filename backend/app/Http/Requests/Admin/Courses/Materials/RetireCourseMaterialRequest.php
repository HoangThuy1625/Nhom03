<?php

namespace App\Http\Requests\Admin\Courses\Materials;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/admin/courses/{course}/materials/{document}/retire – bắt buộc lý do (D1).
 * retired_at, retired_by do server đặt.
 */
class RetireCourseMaterialRequest extends FormRequest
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
            'reason.required' => 'Vui lòng nhập lý do ngừng sử dụng học liệu.',
            'reason.string' => 'Lý do ngừng sử dụng không hợp lệ.',
            'reason.max' => 'Lý do ngừng sử dụng không được vượt quá 1000 ký tự.',
        ];
    }
}
