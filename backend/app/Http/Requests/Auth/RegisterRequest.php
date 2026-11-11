<?php

namespace App\Http\Requests\Auth;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    /**
     * Ai cũng được gửi yêu cầu đăng ký (route chỉ dành cho khách).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Chuẩn hóa email trước khi validate để kiểm tra trùng lặp không phân biệt hoa thường.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * Quy tắc khớp với frontend (frontend/src/utils/authValidation.js); backend là nơi kiểm tra cuối cùng.
     * Không nhận trường role: mọi tài khoản đăng ký đều là sinh viên.
     */
    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => [
                'required',
                'string',
                'min:8',
                'max:64',
                function (string $attribute, mixed $value, Closure $fail) {
                    if (is_string($value) && ! preg_match('/[A-Z]/', $value)) {
                        $fail('Mật khẩu cần có ít nhất một chữ hoa.');
                    }
                },
                function (string $attribute, mixed $value, Closure $fail) {
                    if (is_string($value) && ! preg_match('/[0-9]/', $value)) {
                        $fail('Mật khẩu cần có ít nhất một chữ số.');
                    }
                },
            ],
            // Dùng "same" thay cho "confirmed" để lỗi gắn đúng vào ô xác nhận mật khẩu trên form
            'password_confirmation' => ['required', 'string', 'same:password'],
            'mssv' => ['nullable', 'string', 'max:50', 'unique:users,mssv'],
            // Bắt buộc đồng ý điều khoản; ERD chưa có cột lưu thời điểm đồng ý nên không lưu
            'terms_accepted' => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'full_name.required' => 'Vui lòng nhập họ và tên.',
            'full_name.string' => 'Họ và tên không hợp lệ.',
            'full_name.min' => 'Họ và tên phải có ít nhất 2 ký tự.',
            'full_name.max' => 'Họ và tên không được vượt quá 100 ký tự.',
            'email.required' => 'Vui lòng nhập email.',
            'email.string' => 'Email không hợp lệ.',
            'email.email' => 'Email không đúng định dạng.',
            'email.max' => 'Email không được vượt quá 255 ký tự.',
            'email.unique' => 'Email đã được sử dụng.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.string' => 'Mật khẩu không hợp lệ.',
            'password.min' => 'Mật khẩu phải có ít nhất 8 ký tự.',
            'password.max' => 'Mật khẩu không được vượt quá 64 ký tự.',
            'password_confirmation.required' => 'Vui lòng nhập lại mật khẩu.',
            'password_confirmation.string' => 'Mật khẩu xác nhận không hợp lệ.',
            'password_confirmation.same' => 'Mật khẩu xác nhận không khớp.',
            'mssv.string' => 'Mã số sinh viên không hợp lệ.',
            'mssv.max' => 'Mã số sinh viên không được vượt quá 50 ký tự.',
            'mssv.unique' => 'Mã số sinh viên đã được sử dụng.',
            'terms_accepted.accepted' => 'Bạn cần đồng ý với điều khoản để tạo tài khoản.',
        ];
    }
}
