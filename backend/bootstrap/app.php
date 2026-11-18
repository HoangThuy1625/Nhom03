<?php

use App\Services\Documents\ExtractionShutdownGuard;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\ErrorHandler\Error\FatalError;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Lỗi fatal (vd: hết bộ nhớ khi trích xuất PDF) được report trong shutdown handler của framework,
        // handler này chạy TRƯỚC mọi shutdown function đăng ký sau. Ghi trạng thái "thất bại" ngay đầu
        // bước report, trước khi việc ghi log có thể làm cạn bộ nhớ lần nữa.
        $exceptions->report(function (FatalError $error): void {
            app(ExtractionShutdownGuard::class)->handleShutdown($error->getError());
        });
    })->create();
