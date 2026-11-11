<?php

use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;

// Xác thực sinh viên (Sanctum SPA cookie). Tiền tố /api do bootstrap/app.php cấu hình.
Route::prefix('auth')->name('auth.')->group(function () {
    // Khách: giới hạn tần suất theo IP; đăng nhập sai còn bị khóa theo email + IP trong LoginRequest
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('/register', [AuthController::class, 'register'])->name('register');
        Route::post('/login', [AuthController::class, 'login'])->name('login');
    });

    // Yêu cầu đã đăng nhập
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    });
});
