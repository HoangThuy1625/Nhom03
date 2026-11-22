<?php

namespace App\Http\Requests\Admin\Courses\Materials;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/admin/courses/{course}/materials/{document} – chỉ đổi thứ tự hiển thị (sort_order).
 * Các trường khác (retired_*, course_id, document_id…) không được nhận.
 */
class UpdateCourseMaterialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sort_order' => ['required', 'integer', 'min:0', 'max:'.StoreCourseMaterialRequest::MAX_SORT_ORDER],
        ];
    }

    public function messages(): array
    {
        return SortOrderMessages::all();
    }
}
