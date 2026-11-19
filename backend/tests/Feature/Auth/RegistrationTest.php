<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Giả lập request từ SPA để Sanctum bật session (EnsureFrontendRequestsAreStateful)
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/register',
        ]);
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'full_name' => 'Nguyễn Văn An',
            'email' => 'an@example.com',
            'password' => 'Matkhau123',
            'password_confirmation' => 'Matkhau123',
            'terms_accepted' => true,
        ], $overrides);
    }

    public function test_student_can_register_and_is_logged_in(): void
    {
        $response = $this->postJson('/api/auth/register', $this->validPayload());

        $response->assertCreated()
            ->assertExactJson([
                'data' => [
                    'id' => 1,
                    'full_name' => 'Nguyễn Văn An',
                    'email' => 'an@example.com',
                    'role' => 'student',
                ],
            ]);

        $user = User::firstWhere('email', 'an@example.com');
        $this->assertSame('student', $user->role);
        $this->assertTrue(Hash::check('Matkhau123', $user->password));
        $this->assertNotSame('Matkhau123', $user->password);
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_client_cannot_choose_role(): void
    {
        $this->postJson('/api/auth/register', $this->validPayload(['role' => 'admin']))->assertCreated();

        $this->assertSame('student', User::firstWhere('email', 'an@example.com')->role);
    }

    public function test_email_must_be_unique_case_insensitively(): void
    {
        User::factory()->create(['email' => 'an@example.com']);

        $this->postJson('/api/auth/register', $this->validPayload(['email' => 'AN@Example.com']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Email đã được sử dụng.');

        $this->assertSame(1, User::count());
        $this->assertGuest('web');
    }

    public function test_full_name_is_required(): void
    {
        $this->postJson('/api/auth/register', $this->validPayload(['full_name' => '']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.full_name.0', 'Vui lòng nhập họ và tên.');

        $this->assertSame(0, User::count());
    }

    public function test_legacy_name_field_is_not_accepted_as_full_name(): void
    {
        $payload = $this->validPayload(['name' => 'Nguyễn Văn An']);
        unset($payload['full_name']);

        $this->postJson('/api/auth/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['full_name']);
    }

    public static function invalidPasswordProvider(): array
    {
        return [
            'quá ngắn' => ['Abc1', 'Abc1', 'password', 'Mật khẩu phải có ít nhất 8 ký tự.'],
            'thiếu chữ hoa' => ['abcdefg1', 'abcdefg1', 'password', 'Mật khẩu cần có ít nhất một chữ hoa.'],
            'thiếu chữ số' => ['Abcdefgh', 'Abcdefgh', 'password', 'Mật khẩu cần có ít nhất một chữ số.'],
            'quá dài' => ['A1'.str_repeat('a', 63), 'A1'.str_repeat('a', 63), 'password', 'Mật khẩu không được vượt quá 64 ký tự.'],
            'xác nhận không khớp' => ['Matkhau123', 'Matkhau124', 'password_confirmation', 'Mật khẩu xác nhận không khớp.'],
            'thiếu xác nhận' => ['Matkhau123', '', 'password_confirmation', 'Vui lòng nhập lại mật khẩu.'],
        ];
    }

    #[DataProvider('invalidPasswordProvider')]
    public function test_password_rules(string $password, string $confirmation, string $field, string $message): void
    {
        $this->postJson('/api/auth/register', $this->validPayload([
            'password' => $password,
            'password_confirmation' => $confirmation,
        ]))
            ->assertUnprocessable()
            ->assertJsonPath("errors.{$field}.0", $message);

        $this->assertSame(0, User::count());
    }

    public function test_terms_must_be_accepted(): void
    {
        $this->postJson('/api/auth/register', $this->validPayload(['terms_accepted' => false]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.terms_accepted.0', 'Bạn cần đồng ý với điều khoản để tạo tài khoản.');

        $payload = $this->validPayload();
        unset($payload['terms_accepted']);

        $this->postJson('/api/auth/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['terms_accepted']);

        $this->assertSame(0, User::count());
    }

    public function test_invalid_email_format(): void
    {
        $this->postJson('/api/auth/register', $this->validPayload(['email' => 'an@']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Email không đúng định dạng.');
    }
}
