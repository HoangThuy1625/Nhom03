<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Xác thực sinh viên theo Laravel Sanctum SPA (phiên lưu trong cookie, không cấp token).
 * Thành công: { "data": { id, full_name, email } }. Lỗi validation: 422 { message, errors }.
 */
class AuthController extends Controller
{
    /**
     * POST /api/auth/register – đăng ký và đăng nhập luôn.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = new User;
        $user->full_name = $validated['full_name'];
        $user->email = $validated['email'];
        $user->password = $validated['password'];
        $user->mssv = $validated['mssv'] ?? null;
        // Hệ thống chỉ có vai trò sinh viên; không nhận role từ client.
        $user->role = 'student';
        $user->save();

        Auth::guard('web')->login($user);
        $this->regenerateSession($request);

        return (new UserResource($user))->response()->setStatusCode(201);
    }

    /**
     * POST /api/auth/login
     */
    public function login(LoginRequest $request): UserResource
    {
        $request->authenticate();
        $this->regenerateSession($request);

        return new UserResource($request->user());
    }

    /**
     * GET /api/auth/me – sinh viên đang đăng nhập.
     */
    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    /**
     * POST /api/auth/logout
     */
    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'message' => 'Đăng xuất thành công.',
        ]);
    }

    /**
     * Đổi session ID sau khi đăng nhập để chống session fixation.
     * Request không đến từ domain SPA đã khai báo (vd: gọi thẳng bằng công cụ API) sẽ không có session.
     */
    private function regenerateSession(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }
    }
}
