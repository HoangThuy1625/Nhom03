<?php

namespace App\Http\Requests\Admin\Courses\Materials;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/admin/courses/{course}/materials/attach – gắn học liệu đã có vào khóa học.
 * Chỉ nhận document_id và sort_order; course_id lấy từ route, mọi trường hệ thống của tài liệu giữ nguyên ở server.
 */
class AttachCourseMaterialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'document_id' => ['required', 'integer', 'min:1'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:'.StoreCourseMaterialRequest::MAX_SORT_ORDER],
        ];
    }

    public function messages(): array
    {
        return [
            'document_id.required' => 'Vui lòng chọn học liệu cần gắn.',
            'document_id.integer' => 'Mã học liệu không hợp lệ.',
            'document_id.min' => 'Mã học liệu không hợp lệ.',
        ] + SortOrderMessages::all();
    }
}
