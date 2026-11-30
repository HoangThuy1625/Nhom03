<?php

namespace App\Http\Requests\Admin\Courses\Quizzes;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/admin/courses/{course}/ai-quizzes/{quiz}/reject – lý do từ chối bắt buộc (CHECK chk_quizzes_reject_note).
 */
class RejectCourseQuizRequest extends FormRequest
{
    public const MAX_NOTE = 1000;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'review_note' => ['required', 'string', 'max:'.self::MAX_NOTE],
        ];
    }

    public function messages(): array
    {
        return [
            'review_note.required' => 'Vui lòng nhập lý do từ chối.',
            'review_note.string' => 'Lý do từ chối không hợp lệ.',
            'review_note.max' => 'Lý do từ chối tối đa 1000 ký tự.',
        ];
    }
}
