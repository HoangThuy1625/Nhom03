<?php

namespace App\Support;

use Closure;

/**
 * Quy tắc mật khẩu dùng chung cho đăng ký, đặt lại mật khẩu và lệnh tạo tài khoản quản trị viên.
 * Khớp với frontend (frontend/src/utils/authValidation.js); backend là nơi kiểm tra cuối cùng.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 8;

    public const MAX_LENGTH = 64;

    /**
     * @return array<int, mixed>
     */
    public static function rules(): array
    {
        return [
            'required',
            'string',
            'min:'.self::MIN_LENGTH,
            'max:'.self::MAX_LENGTH,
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
        ];
    }

    /**
     * Thông báo lỗi tiếng Việt cho trường mật khẩu và ô xác nhận.
     *
     * @return array<string, string>
     */
    public static function messages(string $field = 'password', string $confirmation = 'password_confirmation'): array
    {
        return [
            "{$field}.required" => 'Vui lòng nhập mật khẩu.',
            "{$field}.string" => 'Mật khẩu không hợp lệ.',
            "{$field}.min" => 'Mật khẩu phải có ít nhất '.self::MIN_LENGTH.' ký tự.',
            "{$field}.max" => 'Mật khẩu không được vượt quá '.self::MAX_LENGTH.' ký tự.',
            "{$confirmation}.required" => 'Vui lòng nhập lại mật khẩu.',
            "{$confirmation}.string" => 'Mật khẩu xác nhận không hợp lệ.',
            "{$confirmation}.same" => 'Mật khẩu xác nhận không khớp.',
        ];
    }
}
