<?php

use App\Http\Controllers\Api\Admin\AdminAccessController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\DocumentExtractionController;
use App\Http\Controllers\Api\PasswordResetController;
use Illuminate\Support\Facades\Route;

// Xác thực sinh viên và quản trị viên (Sanctum SPA cookie). Tiền tố /api do bootstrap/app.php cấu hình.
Route::prefix('auth')->name('auth.')->group(function () {
    // Khách: giới hạn tần suất theo IP; đăng nhập sai còn bị khóa theo email + IP trong LoginRequest
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('/register', [AuthController::class, 'register'])->name('register');
        Route::post('/login', [AuthController::class, 'login'])->name('login');
    });

    // Quên / đặt lại mật khẩu: giới hạn chặt hơn; Password Broker còn chặn gửi lại cho cùng email trong 60 giây
    Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])
        ->middleware('throttle:5,1')->name('password.email');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:10,1')->name('password.update');

    // Yêu cầu đã đăng nhập
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    });
});

// Tài liệu học tập cá nhân của sinh viên đang đăng nhập (quyền sở hữu kiểm tra trong DocumentController).
// Chỉ vai trò student: học liệu khóa học của quản trị viên sẽ có API quản trị riêng.
Route::middleware(['auth:sanctum', 'role:student'])->prefix('documents')->name('documents.')->group(function () {
    Route::get('/', [DocumentController::class, 'index'])->name('index');
    Route::post('/', [DocumentController::class, 'store'])->middleware('throttle:20,1')->name('store');
    Route::get('/{document}', [DocumentController::class, 'show'])->whereNumber('document')->name('show');
    Route::delete('/{document}', [DocumentController::class, 'destroy'])->whereNumber('document')->name('destroy');

    // Sprint 3 – trích xuất và xem nội dung văn bản
    Route::post('/{document}/extract', [DocumentExtractionController::class, 'store'])
        ->whereNumber('document')->middleware('throttle:10,1')->name('extract');
    Route::get('/{document}/content', [DocumentExtractionController::class, 'show'])
        ->whereNumber('document')->middleware('throttle:60,1')->name('content');
});

// Khu vực quản trị: chỉ vai trò admin (kiểm tra ở backend bằng middleware role, không dựa vào frontend)
Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/access', AdminAccessController::class)->name('access');
});
