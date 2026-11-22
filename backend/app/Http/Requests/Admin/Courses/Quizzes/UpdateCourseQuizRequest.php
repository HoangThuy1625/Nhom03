<?php

namespace App\Http\Requests\Admin\Courses\Quizzes;

use App\Http\Requests\Admin\Courses\Materials\SortOrderMessages;
use App\Http\Requests\Admin\Courses\Materials\StoreCourseMaterialRequest;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/admin/courses/{course}/quizzes/{quiz} – chỉ is_required và/hoặc sort_order (ít nhất một trường).
 * Nội dung quiz, câu hỏi, document_id, scope, review_status, created_by, course_id… không được nhận.
 */
class UpdateCourseQuizRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'is_required' => ['required_without:sort_order', 'boolean'],
            'sort_order' => ['required_without:is_required', 'integer', 'min:0', 'max:'.StoreCourseMaterialRequest::MAX_SORT_ORDER],
        ];
    }

    public function messages(): array
    {
        return [
            'is_required.required_without' => 'Vui lòng gửi is_required hoặc sort_order.',
            'is_required.boolean' => 'Giá trị bắt buộc/không bắt buộc không hợp lệ.',
            'sort_order.required_without' => 'Vui lòng gửi is_required hoặc sort_order.',
        ] + SortOrderMessages::all();
    }
}
