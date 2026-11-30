<?php

namespace App\Http\Requests\Student\Quizzes;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/student/courses/{course}/quizzes/{quiz}/submissions – CHỈ kiểm tra định dạng (ERD mục 4.7 bước 1, P3-D18):
 * không đọc quiz/câu hỏi ở đây để không chạy trước nhánh tra token. Trùng question_id, câu ngoài quiz, số câu khác quiz
 * được kiểm tra SAU khi tra token (request mới → 422; replay → 409).
 *
 * Token chuyển chữ thường trước khi validate/tra/lưu (N2). Mỗi phần tử answers chỉ có question_id và selected_answer
 * (bắt buộc có khóa, cho phép null – N5). Trường điểm/đáp án/user/enrollment do client gửi không nằm trong validated()
 * nên không bao giờ được dùng.
 */
class SubmitQuizRequest extends FormRequest
{
    public const MIN_ANSWERS = 5;

    public const MAX_ANSWERS = 20;

    public const MAX_TIME_SPENT_SECONDS = 86400;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $token = $this->input('client_attempt_token');
        if (is_string($token)) {
            $this->merge(['client_attempt_token' => strtolower(trim($token))]);
        }
    }

    public function rules(): array
    {
        return [
            'client_attempt_token' => ['required', 'string', 'uuid'],
            'time_spent_seconds' => ['required', 'integer:strict', 'min:0', 'max:'.self::MAX_TIME_SPENT_SECONDS],
            'answers' => ['required', 'list', 'min:'.self::MIN_ANSWERS, 'max:'.self::MAX_ANSWERS],
            'answers.*' => ['required', 'array:question_id,selected_answer'],
            'answers.*.question_id' => ['required', 'integer:strict', 'min:1'],
            'answers.*.selected_answer' => ['present', 'nullable', 'string', 'in:A,B,C,D'],
        ];
    }

    public function messages(): array
    {
        return [
            'client_attempt_token.required' => 'Thiếu mã lượt nộp.',
            'client_attempt_token.string' => 'Mã lượt nộp không hợp lệ.',
            'client_attempt_token.uuid' => 'Mã lượt nộp không hợp lệ.',
            'time_spent_seconds.required' => 'Thiếu thời gian làm bài.',
            'time_spent_seconds.integer' => 'Thời gian làm bài phải là số giây nguyên.',
            'time_spent_seconds.min' => 'Thời gian làm bài không hợp lệ.',
            'time_spent_seconds.max' => 'Thời gian làm bài tối đa 86400 giây.',
            'answers.required' => 'Thiếu danh sách câu trả lời.',
            'answers.list' => 'Danh sách câu trả lời không hợp lệ.',
            'answers.min' => 'Bài nộp phải có từ 5 đến 20 câu trả lời.',
            'answers.max' => 'Bài nộp phải có từ 5 đến 20 câu trả lời.',
            'answers.*.required' => 'Câu trả lời không hợp lệ.',
            'answers.*.array' => 'Mỗi câu trả lời chỉ gồm question_id và selected_answer.',
            'answers.*.question_id.required' => 'Thiếu mã câu hỏi.',
            'answers.*.question_id.integer' => 'Mã câu hỏi không hợp lệ.',
            'answers.*.question_id.min' => 'Mã câu hỏi không hợp lệ.',
            'answers.*.selected_answer.present' => 'Thiếu lựa chọn (dùng null nếu bỏ qua câu hỏi).',
            'answers.*.selected_answer.string' => 'Lựa chọn phải là A, B, C, D hoặc null.',
            'answers.*.selected_answer.in' => 'Lựa chọn phải là A, B, C, D hoặc null.',
        ];
    }
}
