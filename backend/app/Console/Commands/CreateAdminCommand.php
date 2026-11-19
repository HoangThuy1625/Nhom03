<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\PasswordPolicy;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;

/**
 * Tạo tài khoản quản trị viên mới (cách DUY NHẤT để có tài khoản admin; đăng ký công khai luôn là sinh viên).
 *
 *   php artisan app:create-admin
 *   php artisan app:create-admin --name="Nguyễn Văn A" --email=admin@example.com
 *
 * - Mật khẩu chỉ nhập qua ô ẩn trong terminal (không có tham số dòng lệnh để tránh lộ trong lịch sử shell),
 *   được hash bằng cơ chế Laravel; không in ra màn hình, không ghi log.
 * - Email đã tồn tại → dừng, KHÔNG nâng quyền tài khoản hiện có. Chạy lại an toàn, không tạo trùng.
 */
class CreateAdminCommand extends Command
{
    protected $signature = 'app:create-admin
        {--name= : Họ và tên quản trị viên}
        {--email= : Email đăng nhập của quản trị viên}';

    protected $description = 'Tạo tài khoản quản trị viên mới (không thay đổi tài khoản đã tồn tại)';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Lệnh cần chạy ở chế độ tương tác để nhập mật khẩu an toàn (không dùng --no-interaction).');

            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?? $this->ask('Họ và tên quản trị viên')));
        $email = mb_strtolower(trim((string) ($this->option('email') ?? $this->ask('Email đăng nhập'))));

        $identity = Validator::make(
            ['full_name' => $name, 'email' => $email],
            [
                'full_name' => ['required', 'string', 'min:2', 'max:100'],
                'email' => ['required', 'string', 'email', 'max:255'],
            ],
            [
                'full_name.required' => 'Vui lòng nhập họ và tên.',
                'full_name.min' => 'Họ và tên phải có ít nhất 2 ký tự.',
                'full_name.max' => 'Họ và tên không được vượt quá 100 ký tự.',
                'email.required' => 'Vui lòng nhập email.',
                'email.email' => 'Email không đúng định dạng.',
                'email.max' => 'Email không được vượt quá 255 ký tự.',
            ],
        );

        if ($identity->fails()) {
            return $this->failWith($identity->errors()->all());
        }

        // Kiểm tra trước khi hỏi mật khẩu; ràng buộc UNIQUE của database vẫn là lớp chặn cuối cùng
        if (User::query()->where('email', $email)->exists()) {
            return $this->failWith(['Email đã tồn tại. Lệnh không thay đổi hay nâng quyền tài khoản hiện có.']);
        }

        $password = (string) $this->secret('Mật khẩu (8–64 ký tự, có chữ hoa và chữ số)');
        $confirmation = (string) $this->secret('Nhập lại mật khẩu');

        $passwordCheck = Validator::make(
            ['password' => $password, 'password_confirmation' => $confirmation],
            [
                'password' => PasswordPolicy::rules(),
                'password_confirmation' => ['required', 'string', 'same:password'],
            ],
            PasswordPolicy::messages(),
        );

        if ($passwordCheck->fails()) {
            return $this->failWith($passwordCheck->errors()->all());
        }

        $user = new User;
        $user->full_name = $name;
        $user->email = $email;
        $user->password = $password; // cast 'hashed' của model băm mật khẩu khi lưu
        $user->role = 'admin';

        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            // Một tiến trình khác vừa tạo cùng email giữa lúc kiểm tra và lúc lưu
            return $this->failWith(['Email đã tồn tại. Lệnh không thay đổi hay nâng quyền tài khoản hiện có.']);
        }

        $this->info("Đã tạo tài khoản quản trị viên: {$user->email} (ID {$user->id}).");

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $messages
     */
    private function failWith(array $messages): int
    {
        foreach ($messages as $message) {
            $this->error($message);
        }
        $this->line('Không có tài khoản nào được tạo.');

        return self::FAILURE;
    }
}
