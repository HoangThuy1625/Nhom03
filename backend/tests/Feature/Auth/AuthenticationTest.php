<?php

namespace Tests\Feature\Auth;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Matkhau123';

    protected function setUp(): void
    {
        parent::setUp();

        // Giả lập request từ SPA để Sanctum bật session (EnsureFrontendRequestsAreStateful)
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/login',
        ]);
    }

    private function createStudent(): User
    {
        return User::factory()->create([
            'full_name' => 'Trần Thị Bình',
            'email' => 'binh@example.com',
            'password' => self::PASSWORD,
        ]);
    }

    public function test_student_can_login_with_valid_credentials(): void
    {
        $user = $this->createStudent();

        $this->postJson('/api/auth/login', [
            'email' => 'Binh@Example.com',
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'id' => $user->id,
                    'full_name' => 'Trần Thị Bình',
                    'email' => 'binh@example.com',
                    'role' => 'student',
                ],
            ]);

        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_remember_option_sets_remember_token(): void
    {
        $user = $this->createStudent();
        $user->forceFill(['remember_token' => null])->save();

        $this->postJson('/api/auth/login', [
            'email' => 'binh@example.com',
            'password' => self::PASSWORD,
            'remember' => true,
        ])->assertOk();

        $this->assertNotNull($user->fresh()->remember_token);
    }

    public function test_wrong_password_is_rejected_with_generic_message(): void
    {
        $this->createStudent();

        $this->postJson('/api/auth/login', ['email' => 'binh@example.com', 'password' => 'SaiMatKhau1'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Email hoặc mật khẩu không chính xác.')
            ->assertJsonMissingPath('data');

        $this->assertGuest('web');
    }

    public function test_unknown_email_gets_the_same_message_as_wrong_password(): void
    {
        $this->postJson('/api/auth/login', ['email' => 'khongco@example.com', 'password' => self::PASSWORD])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Email hoặc mật khẩu không chính xác.');
    }

    public function test_login_validation_messages(): void
    {
        $this->postJson('/api/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Vui lòng nhập email.')
            ->assertJsonPath('errors.password.0', 'Vui lòng nhập mật khẩu.');
    }

    public function test_login_is_locked_after_too_many_failed_attempts(): void
    {
        $this->createStudent();

        for ($attempt = 0; $attempt < LoginRequest::MAX_ATTEMPTS; $attempt++) {
            $this->postJson('/api/auth/login', ['email' => 'binh@example.com', 'password' => 'SaiMatKhau1'])
                ->assertUnprocessable();
        }

        // Kể cả mật khẩu đúng cũng bị chặn trong thời gian khóa
        $this->postJson('/api/auth/login', ['email' => 'binh@example.com', 'password' => self::PASSWORD])
            ->assertStatus(429)
            ->assertJsonPath('errors.email.0', fn (string $message) => str_starts_with($message, 'Bạn đã đăng nhập sai quá nhiều lần.'));

        $this->assertGuest('web');
    }

    public function test_authenticated_student_can_fetch_profile(): void
    {
        $user = $this->createStudent();

        $this->actingAs($user, 'web')
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'id' => $user->id,
                    'full_name' => 'Trần Thị Bình',
                    'email' => 'binh@example.com',
                    'role' => 'student',
                ],
            ])
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.remember_token')
            ->assertJsonMissingPath('data.data');
    }

    public function test_guest_cannot_fetch_profile(): void
    {
        $this->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_student_can_logout(): void
    {
        $user = $this->createStudent();

        $this->actingAs($user, 'web')
            ->postJson('/api/auth/logout')
            ->assertOk()
            ->assertExactJson(['message' => 'Đăng xuất thành công.']);

        $this->assertGuest('web');
    }

    public function test_guest_cannot_logout(): void
    {
        $this->postJson('/api/auth/logout')->assertUnauthorized();
    }

    public function test_legacy_endpoints_are_removed(): void
    {
        $this->postJson('/api/login', [])->assertNotFound();
        $this->postJson('/api/register', [])->assertNotFound();
        $this->getJson('/api/user')->assertNotFound();
        $this->postJson('/api/logout')->assertNotFound();
    }
}
