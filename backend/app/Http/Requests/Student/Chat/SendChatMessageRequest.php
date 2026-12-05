<?php

namespace App\Http\Requests\Student\Chat;

use App\Services\Chat\CourseChatService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/student/chat/conversations/{conversation}/messages (CHATBOT-MVP) – câu hỏi của sinh viên.
 * Chuỗi chỉ có khoảng trắng bị middleware chuẩn hóa thành null → "bắt buộc".
 */
class SendChatMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'content' => ['required', 'string', 'max:'.CourseChatService::MAX_QUESTION_CHARS],
        ];
    }

    public function messages(): array
    {
        return [
            'content.required' => 'Vui lòng nhập câu hỏi.',
            'content.string' => 'Câu hỏi không hợp lệ.',
            'content.max' => 'Câu hỏi tối đa :max ký tự.',
        ];
    }
}
