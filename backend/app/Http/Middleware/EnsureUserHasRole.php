<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chỉ cho phép người dùng có vai trò được liệt kê, ví dụ: ->middleware(['auth:sanctum', 'role:admin']).
 * Đặt SAU auth:sanctum: chưa đăng nhập → 401 do auth xử lý; đã đăng nhập nhưng sai vai trò → 403.
 * Vai trò luôn đọc từ bản ghi trong database (users.role), không tin dữ liệu client gửi.
 */
class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Vui lòng đăng nhập.', 'code' => 'unauthenticated'], 401);
        }

        if (! in_array($user->role, $roles, true)) {
            return response()->json([
                'message' => 'Bạn không có quyền truy cập chức năng này.',
                'code' => 'forbidden',
            ], 403);
        }

        return $next($request);
    }
}
