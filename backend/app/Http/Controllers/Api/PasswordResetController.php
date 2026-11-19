<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

/**
 * Quên mật khẩu / đặt lại mật khẩu bằng Password Broker của Laravel (bảng password_reset_tokens,
 * token lưu dạng hash, hết hạn sau auth.passwords.users.expire phút, giới hạn gửi lại theo throttle).
 *
 * Không tiết lộ email có tồn tại hay không: POST /forgot-password luôn trả cùng một thông báo.
 * Không ghi token hay mật khẩu vào log.
 */
class PasswordResetController extends Controller
{
    /** Mailer không gửi thư thật: 'log' ghi cả liên kết chứa token vào file log, 'array' chỉ giữ trong bộ nhớ */
    private const NON_DELIVERING_MAILERS = ['log', 'array'];

    /**
     * POST /api/auth/forgot-password { email }
     */
    public function sendLink(ForgotPasswordRequest $request): JsonResponse
    {
        if (in_array(config('mail.default'), self::NON_DELIVERING_MAILERS, true)) {
            return response()->json([
                'message' => 'Chức năng gửi email đặt lại mật khẩu chưa được cấu hình. Vui lòng liên hệ quản trị viên.',
                'code' => 'mail_not_configured',
            ], 503);
        }

        try {
            // Kết quả (đã gửi / không có tài khoản / gửi quá nhanh) cố ý không phản ánh vào phản hồi
            Password::broker()->sendResetLink(['email' => $request->validated('email')]);
        } catch (Throwable $exception) {
            // Không ghi email, token hay nội dung thư; chỉ ghi loại lỗi để quản trị viên kiểm tra cấu hình mail
            Log::error('Gửi email đặt lại mật khẩu thất bại.', ['exception' => $exception::class]);
        }

        return response()->json([
            'message' => 'Nếu email đã được đăng ký, hướng dẫn đặt lại mật khẩu sẽ được gửi tới hộp thư của bạn trong vài phút.',
        ]);
    }

    /**
     * POST /api/auth/reset-password { token, email, password, password_confirmation }
     */
    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $status = Password::broker()->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password): void {
                $user->forceFill(['password' => $password])
                    ->setRememberToken(Str::random(60));
                $user->save();

                // Đăng xuất mọi phiên đang mở của tài khoản (session driver database)
                if (config('session.driver') === 'database') {
                    DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
                }

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            // Token sai, hết hạn, đã dùng hoặc email không khớp: cùng một thông báo
            return response()->json([
                'message' => 'Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn. Vui lòng yêu cầu liên kết mới.',
                'code' => 'reset_token_invalid',
            ], 422);
        }

        return response()->json([
            'message' => 'Đặt lại mật khẩu thành công. Vui lòng đăng nhập bằng mật khẩu mới.',
        ]);
    }
}
