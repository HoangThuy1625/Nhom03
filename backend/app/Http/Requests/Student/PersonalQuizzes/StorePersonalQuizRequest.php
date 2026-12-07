<?php

namespace App\Http\Requests\Student\PersonalQuizzes;

use App\Services\Ai\GeneratedQuizValidator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/student/personal-quizzes – { document_id, course_id?, question_count }.
 * course_id NULL → tài liệu cá nhân của người gọi; có course_id → học liệu của khóa học người gọi đã ghi danh.
 * Quyền với nguồn do PersonalQuizService kiểm tra; created_by lấy từ người gọi.
 */
class StorePersonalQuizRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'document_id' => ['required', 'integer', 'min:1'],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'question_count' => ['required', 'integer', 'min:'.GeneratedQuizValidator::MIN_QUESTIONS, 'max:'.GeneratedQuizValidator::MAX_QUESTIONS],
        ];
    }

    public function messages(): array
    {
        return [
            'document_id.required' => 'Vui lòng chọn tài liệu nguồn.',
            'document_id.integer' => 'Tài liệu nguồn không hợp lệ.',
            'document_id.min' => 'Tài liệu nguồn không hợp lệ.',
            'course_id.integer' => 'Khóa học không hợp lệ.',
            'course_id.min' => 'Khóa học không hợp lệ.',
            'question_count.required' => 'Vui lòng chọn số câu hỏi.',
            'question_count.integer' => 'Số câu hỏi phải là số nguyên.',
            'question_count.min' => 'Quiz cần ít nhất :min câu hỏi.',
            'question_count.max' => 'Quiz tối đa :max câu hỏi.',
        ];
    }

    /**
     * @return array{document_id: int, course_id: int|null, question_count: int}
     */
    public function quizInput(): array
    {
        return [
            'document_id' => (int) $this->validated('document_id'),
            'course_id' => $this->validated('course_id') !== null ? (int) $this->validated('course_id') : null,
            'question_count' => (int) $this->validated('question_count'),
        ];
    }
}
