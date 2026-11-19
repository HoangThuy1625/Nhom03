<?php

namespace App\Providers;

use App\Services\Documents\ExtractionShutdownGuard;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Một guard cho mỗi tiến trình để callback lỗi fatal (bootstrap/app.php) tìm đúng lần trích xuất đang chạy
        $this->app->singleton(ExtractionShutdownGuard::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Liên kết trong email đặt lại mật khẩu trỏ tới trang Vue /reset-password (không có route web Laravel).
        // Token nằm trong fragment (#token=...): trình duyệt không gửi fragment lên máy chủ, nên token không
        // xuất hiện trong HTTP request, access log của máy chủ frontend hay header Referer.
        ResetPassword::createUrlUsing(function (object $notifiable, string $token): string {
            return rtrim((string) config('app.frontend_url'), '/').'/reset-password?'
                .http_build_query(['email' => $notifiable->getEmailForPasswordReset()], '', '&', PHP_QUERY_RFC3986)
                .'#'.http_build_query(['token' => $token], '', '&', PHP_QUERY_RFC3986);
        });

        ResetPassword::toMailUsing(function (object $notifiable, string $token): MailMessage {
            $minutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

            return (new MailMessage)
                ->subject('Đặt lại mật khẩu tài khoản EduAI LMS')
                ->greeting('Xin chào!')
                ->line('Bạn nhận được email này vì có yêu cầu đặt lại mật khẩu cho tài khoản EduAI LMS của bạn.')
                ->action('Đặt lại mật khẩu', call_user_func(ResetPassword::$createUrlCallback, $notifiable, $token))
                ->line("Liên kết sẽ hết hạn sau {$minutes} phút và chỉ dùng được một lần.")
                ->line('Nếu bạn không yêu cầu đặt lại mật khẩu, hãy bỏ qua email này; mật khẩu hiện tại vẫn giữ nguyên.')
                ->salutation('EduAI LMS');
        });
    }
}
