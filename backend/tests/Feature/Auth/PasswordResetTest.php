<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Quên / đặt lại mật khẩu. Email KHÔNG được gửi thật: Notification::fake() chặn toàn bộ thông báo.
 */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_PASSWORD = 'Matkhau123';

    private const NEW_PASSWORD = 'MatKhauMoi456';

    private const GENERIC_MESSAGE = 'Nếu email đã được đăng ký, hướng dẫn đặt lại mật khẩu sẽ được gửi tới hộp thư của bạn trong vài phút.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/forgot-password',
        ]);

        // phpunit.xml dùng mailer 'array' (không gửi thật) → giả lập một mailer thật; thông báo vẫn bị fake
        config(['mail.default' => 'smtp', 'app.frontend_url' => 'http://localhost:5173']);
        Notification::fake();
    }

    private function createStudent(): User
    {
        return User::factory()->create(['email' => 'binh@example.com', 'password' => self::OLD_PASSWORD]);
    }

    /** Gửi yêu cầu và lấy token từ thông báo đã bị chặn. */
    private function requestToken(User $user): string
    {
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });

        return $token;
    }

    private function resetPayload(string $token, array $overrides = []): array
    {
        return array_merge([
            'token' => $token,
            'email' => 'binh@example.com',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ], $overrides);
    }

    // ---------- Gửi liên kết ----------

    public function test_registered_email_receives_reset_link_pointing_to_frontend(): void
    {
        $user = $this->createStudent();

        $this->postJson('/api/auth/forgot-password', ['email' => 'Binh@Example.com'])
            ->assertOk()
            ->assertExactJson(['message' => self::GENERIC_MESSAGE]);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $mail = $notification->toMail($user);
            $url = $mail->actionUrl;

            $this->assertStringStartsWith('http://localhost:5173/reset-password?', $url);

            // Token chỉ nằm trong fragment, không nằm trong phần được gửi lên máy chủ (path + query)
            $parts = parse_url($url);
            parse_str($parts['query'] ?? '', $query);
            parse_str($parts['fragment'] ?? '', $fragment);
            $this->assertSame(['email' => 'binh@example.com'], $query);
            $this->assertSame(['token' => $notification->token], $fragment);
            $this->assertStringNotContainsString($notification->token, strstr($url, '#', true));
            $this->assertSame('Đặt lại mật khẩu tài khoản EduAI LMS', $mail->subject);

            return true;
        });
        Notification::assertSentTimes(ResetPassword::class, 1);
    }

    public function test_unknown_email_gets_the_same_response_and_nothing_is_sent(): void
    {
        $this->createStudent();

        $this->postJson('/api/auth/forgot-password', ['email' => 'khongco@example.com'])
            ->assertOk()
            ->assertExactJson(['message' => self::GENERIC_MESSAGE]);

        Notification::assertNothingSent();
    }

    public function test_repeated_request_is_throttled_without_revealing_it(): void
    {
        $user = $this->createStudent();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertExactJson(['message' => self::GENERIC_MESSAGE]);

        Notification::assertSentTimes(ResetPassword::class, 1);
    }

    public function test_forgot_password_endpoint_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => "a{$i}@example.com"])->assertOk();
        }

        $this->postJson('/api/auth/forgot-password', ['email' => 'a9@example.com'])->assertTooManyRequests();
    }

    public function test_email_is_validated(): void
    {
        $this->postJson('/api/auth/forgot-password', ['email' => 'sai-dinh-dang'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Email không đúng định dạng.');

        $this->postJson('/api/auth/forgot-password', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'Vui lòng nhập email.');
    }

    public function test_non_delivering_mailer_is_reported_instead_of_faking_success(): void
    {
        $this->createStudent();

        foreach (['log', 'array'] as $mailer) {
            config(['mail.default' => $mailer]);

            $this->postJson('/api/auth/forgot-password', ['email' => 'binh@example.com'])
                ->assertStatus(503)
                ->assertJsonPath('code', 'mail_not_configured');
        }

        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_mail_failure_is_logged_without_email_or_token(): void
    {
        $user = $this->createStudent();
        Log::spy();

        $broker = Mockery::mock();
        $broker->shouldReceive('sendResetLink')->once()->andThrow(new RuntimeException('smtp down for binh@example.com'));
        Password::shouldReceive('broker')->andReturn($broker);

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertExactJson(['message' => self::GENERIC_MESSAGE]);

        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) {
            $logged = $message.json_encode($context);

            return ! str_contains($logged, 'binh@example.com') && ! str_contains($logged, 'smtp down');
        });
    }

    // ---------- Đặt lại mật khẩu ----------

    public function test_valid_token_resets_password(): void
    {
        $user = $this->createStudent();
        $oldRememberToken = $user->remember_token;
        $token = $this->requestToken($user);

        $this->postJson('/api/auth/reset-password', $this->resetPayload($token))
            ->assertOk()
            ->assertJsonPath('message', 'Đặt lại mật khẩu thành công. Vui lòng đăng nhập bằng mật khẩu mới.');

        $user->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->password));
        $this->assertNotSame($oldRememberToken, $user->remember_token);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());

        // Không tự đăng nhập; mật khẩu cũ hết hiệu lực, mật khẩu mới dùng được
        $this->assertGuest('web');
        $this->postJson('/api/auth/login', ['email' => 'binh@example.com', 'password' => self::OLD_PASSWORD])
            ->assertUnprocessable();
        $this->postJson('/api/auth/login', ['email' => 'binh@example.com', 'password' => self::NEW_PASSWORD])
            ->assertOk();
    }

    public function test_token_can_only_be_used_once(): void
    {
        $user = $this->createStudent();
        $token = $this->requestToken($user);

        $this->postJson('/api/auth/reset-password', $this->resetPayload($token))->assertOk();
        $this->postJson('/api/auth/reset-password', $this->resetPayload($token, [
            'password' => 'KhacNua789A',
            'password_confirmation' => 'KhacNua789A',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'reset_token_invalid');

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->refresh()->password));
    }

    public function test_invalid_token_is_rejected(): void
    {
        $user = $this->createStudent();
        $this->requestToken($user);

        $this->postJson('/api/auth/reset-password', $this->resetPayload('token-gia-mao'))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'reset_token_invalid');

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $user->refresh()->password));
    }

    public function test_expired_token_is_rejected(): void
    {
        $user = $this->createStudent();
        $token = $this->requestToken($user);

        $this->travel(config('auth.passwords.users.expire') + 1)->minutes();

        $this->postJson('/api/auth/reset-password', $this->resetPayload($token))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'reset_token_invalid');

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $user->refresh()->password));
    }

    public function test_token_for_another_email_is_rejected_with_same_message(): void
    {
        $user = $this->createStudent();
        User::factory()->create(['email' => 'khac@example.com']);
        $token = $this->requestToken($user);

        foreach (['khac@example.com', 'khongton@example.com'] as $email) {
            $this->postJson('/api/auth/reset-password', $this->resetPayload($token, ['email' => $email]))
                ->assertUnprocessable()
                ->assertJsonPath('code', 'reset_token_invalid')
                ->assertJsonPath('message', 'Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn. Vui lòng yêu cầu liên kết mới.');
        }
    }

    public function test_new_password_must_follow_password_policy(): void
    {
        $user = $this->createStudent();
        $token = $this->requestToken($user);

        $this->postJson('/api/auth/reset-password', $this->resetPayload($token, [
            'password' => 'yeu12345',
            'password_confirmation' => 'yeu12345',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.password.0', 'Mật khẩu cần có ít nhất một chữ hoa.');

        $this->postJson('/api/auth/reset-password', $this->resetPayload($token, ['password_confirmation' => 'KhongKhop1']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.password_confirmation.0', 'Mật khẩu xác nhận không khớp.');

        // Token chưa bị dùng → vẫn đặt lại được
        $this->postJson('/api/auth/reset-password', $this->resetPayload($token))->assertOk();
    }

    public function test_reset_signs_out_other_database_sessions(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->createStudent();
        $other = User::factory()->create();
        foreach ([[$user->id, 'phien-cua-binh'], [$other->id, 'phien-nguoi-khac']] as [$userId, $sessionId]) {
            DB::table('sessions')->insert([
                'id' => $sessionId, 'user_id' => $userId, 'payload' => '', 'last_activity' => time(),
            ]);
        }
        $token = $this->requestToken($user);

        $this->postJson('/api/auth/reset-password', $this->resetPayload($token))->assertOk();

        $this->assertFalse(DB::table('sessions')->where('id', 'phien-cua-binh')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'phien-nguoi-khac')->exists());
    }

    public function test_reset_password_endpoint_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/auth/reset-password', $this->resetPayload('sai'))->assertUnprocessable();
        }

        $this->postJson('/api/auth/reset-password', $this->resetPayload('sai'))->assertTooManyRequests();
    }
}
