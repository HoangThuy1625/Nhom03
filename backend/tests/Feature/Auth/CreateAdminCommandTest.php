<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'QuanTri2026';

    private const NAME_QUESTION = 'Họ và tên quản trị viên';

    private const EMAIL_QUESTION = 'Email đăng nhập';

    private const PASSWORD_QUESTION = 'Mật khẩu (8–64 ký tự, có chữ hoa và chữ số)';

    private const CONFIRM_QUESTION = 'Nhập lại mật khẩu';

    public function test_creates_admin_with_hashed_password(): void
    {
        $this->artisan('app:create-admin')
            ->expectsQuestion(self::NAME_QUESTION, 'Nguyễn Quản Trị')
            ->expectsQuestion(self::EMAIL_QUESTION, ' Admin@Example.com ')
            ->expectsQuestion(self::PASSWORD_QUESTION, self::PASSWORD)
            ->expectsQuestion(self::CONFIRM_QUESTION, self::PASSWORD)
            ->expectsOutputToContain('Đã tạo tài khoản quản trị viên: admin@example.com')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertSuccessful();

        $admin = User::firstWhere('email', 'admin@example.com');
        $this->assertNotNull($admin);
        $this->assertSame('admin', $admin->role);
        $this->assertSame('Nguyễn Quản Trị', $admin->full_name);
        $this->assertNotSame(self::PASSWORD, $admin->password);
        $this->assertTrue(Hash::check(self::PASSWORD, $admin->password));
    }

    public function test_accepts_name_and_email_options(): void
    {
        $this->artisan('app:create-admin', ['--name' => 'Quản Trị Viên', '--email' => 'qtv@example.com'])
            ->expectsQuestion(self::PASSWORD_QUESTION, self::PASSWORD)
            ->expectsQuestion(self::CONFIRM_QUESTION, self::PASSWORD)
            ->assertSuccessful();

        $this->assertSame('admin', User::firstWhere('email', 'qtv@example.com')->role);
    }

    public function test_existing_email_is_rejected_and_student_is_not_promoted(): void
    {
        $student = User::factory()->create(['email' => 'sv@example.com']);
        $originalPassword = $student->password;

        // Dừng ngay sau khi nhập email: không hỏi mật khẩu
        $this->artisan('app:create-admin')
            ->expectsQuestion(self::NAME_QUESTION, 'Kẻ Mạo Danh')
            ->expectsQuestion(self::EMAIL_QUESTION, 'SV@example.com')
            ->expectsOutputToContain('Email đã tồn tại')
            ->assertFailed();

        $student->refresh();
        $this->assertSame('student', $student->role);
        $this->assertSame($originalPassword, $student->password);
        $this->assertSame(1, User::count());
    }

    public function test_running_twice_does_not_create_duplicates(): void
    {
        foreach ([0, 1] as $attempt) {
            $command = $this->artisan('app:create-admin', ['--name' => 'Quản Trị', '--email' => 'admin@example.com']);
            if ($attempt === 0) {
                $command->expectsQuestion(self::PASSWORD_QUESTION, self::PASSWORD)
                    ->expectsQuestion(self::CONFIRM_QUESTION, self::PASSWORD)
                    ->assertSuccessful();
            } else {
                $command->expectsOutputToContain('Email đã tồn tại')->assertFailed();
            }
        }

        $this->assertSame(1, User::where('email', 'admin@example.com')->count());
    }

    public function test_invalid_email_is_rejected(): void
    {
        $this->artisan('app:create-admin', ['--name' => 'Quản Trị', '--email' => 'khong-phai-email'])
            ->expectsOutputToContain('Email không đúng định dạng.')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_weak_password_is_rejected(): void
    {
        $this->artisan('app:create-admin', ['--name' => 'Quản Trị', '--email' => 'admin@example.com'])
            ->expectsQuestion(self::PASSWORD_QUESTION, 'yeu12345')
            ->expectsQuestion(self::CONFIRM_QUESTION, 'yeu12345')
            ->expectsOutputToContain('Mật khẩu cần có ít nhất một chữ hoa.')
            ->doesntExpectOutputToContain('yeu12345')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_password_confirmation_must_match(): void
    {
        $this->artisan('app:create-admin', ['--name' => 'Quản Trị', '--email' => 'admin@example.com'])
            ->expectsQuestion(self::PASSWORD_QUESTION, self::PASSWORD)
            ->expectsQuestion(self::CONFIRM_QUESTION, 'QuanTri2027')
            ->expectsOutputToContain('Mật khẩu xác nhận không khớp.')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_refuses_non_interactive_mode(): void
    {
        $this->artisan('app:create-admin', [
            '--name' => 'Quản Trị',
            '--email' => 'admin@example.com',
            '--no-interaction' => true,
        ])
            ->expectsOutputToContain('chế độ tương tác')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }
}
