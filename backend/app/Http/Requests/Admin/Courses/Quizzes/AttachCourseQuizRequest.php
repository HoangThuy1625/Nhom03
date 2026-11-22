<?php

namespace App\Http\Requests\Admin\Courses\Quizzes;

use App\Http\Requests\Admin\Courses\Materials\SortOrderMessages;
use App\Http\Requests\Admin\Courses\Materials\StoreCourseMaterialRequest;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/admin/courses/{course}/quizzes – gắn quiz đã có vào khóa học.
 * Chỉ nhận quiz_id, is_required (mặc định false – đúng DEFAULT của schema), sort_order. course_id lấy từ route; mọi
 * trường của quiz (scope, document_id, review_status, created_by, question_count…) không được nhận.
 */
class AttachCourseQuizRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'quiz_id' => ['required', 'integer', 'min:1'],
            'is_required' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:'.StoreCourseMaterialRequest::MAX_SORT_ORDER],
        ];
    }

    public function messages(): array
    {
        return [
            'quiz_id.required' => 'Vui lòng chọn quiz cần gắn.',
            'quiz_id.integer' => 'Mã quiz không hợp lệ.',
            'quiz_id.min' => 'Mã quiz không hợp lệ.',
            'is_required.boolean' => 'Giá trị bắt buộc/không bắt buộc không hợp lệ.',
        ] + SortOrderMessages::all();
    }
}
