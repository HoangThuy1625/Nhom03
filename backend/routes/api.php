<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\DocumentExtractionController;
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

// Tài liệu học tập của sinh viên đang đăng nhập (quyền sở hữu kiểm tra trong DocumentController)
Route::middleware('auth:sanctum')->prefix('documents')->name('documents.')->group(function () {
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
