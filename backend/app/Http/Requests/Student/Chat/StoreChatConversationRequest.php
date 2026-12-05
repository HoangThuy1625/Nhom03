<?php

namespace App\Http\Requests\Student\Chat;

use App\Models\AiConversation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/student/chat/conversations (CHATBOT-MVP) – tạo hội thoại cho MỘT khóa học. Quyền (khóa học sinh viên được
 * thấy + đã ghi danh) kiểm tra ở controller/service; trường khác (user_id, document_id...) bị bỏ qua.
 */
class StoreChatConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'course_id' => ['required', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:'.AiConversation::TITLE_MAX_LENGTH],
        ];
    }

    public function messages(): array
    {
        return [
            'course_id.required' => 'Vui lòng chọn khóa học.',
            'course_id.integer' => 'Khóa học không hợp lệ.',
            'course_id.min' => 'Khóa học không hợp lệ.',
            'title.max' => 'Tiêu đề tối đa :max ký tự.',
        ];
    }
}
