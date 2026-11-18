<?php

namespace App\Providers;

use App\Services\Documents\ExtractionShutdownGuard;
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
        //
    }
}
