<?php

namespace App\Http\Requests\Admin\Courses\Quizzes;

use App\Services\Ai\GeneratedQuizValidator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/admin/courses/{course}/ai-quizzes – AI tạo quiz từ một học liệu của khóa học.
 * Chỉ nhận document_id và question_count (5–20); mọi trường khác của quiz do server đặt.
 */
class GenerateCourseQuizRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'document_id' => ['required', 'integer', 'min:1'],
            'question_count' => ['required', 'integer', 'min:'.GeneratedQuizValidator::MIN_QUESTIONS, 'max:'.GeneratedQuizValidator::MAX_QUESTIONS],
        ];
    }

    public function messages(): array
    {
        return [
            'document_id.required' => 'Vui lòng chọn học liệu.',
            'document_id.integer' => 'Học liệu không hợp lệ.',
            'document_id.min' => 'Học liệu không hợp lệ.',
            'question_count.required' => 'Vui lòng nhập số câu hỏi.',
            'question_count.integer' => 'Số câu hỏi phải là số nguyên.',
            'question_count.min' => 'Số câu hỏi từ 5 đến 20.',
            'question_count.max' => 'Số câu hỏi từ 5 đến 20.',
        ];
    }
}
