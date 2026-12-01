<?php

namespace App\Policies;

use App\Models\Certificate;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Quyền xem chứng chỉ (P0.3-3C; ERD_DATABASE_STATUS.md mục 4.8, 7).
 *
 * - Sinh viên: chỉ chứng chỉ của CHÍNH mình (certificates.user_id). Chứng chỉ đã thu hồi vẫn xem được trạng thái
 *   (chỉ chủ sở hữu thấy trạng thái đã thu hồi) nhưng resource không trả nội dung in được.
 * - Còn lại: 404 (không tiết lộ chứng chỉ có tồn tại hay không).
 * Quản trị chứng chỉ (tra cứu/thu hồi/khôi phục – mục 4.8.1) chưa thuộc phạm vi này.
 */
class CertificatePolicy
{
    public function view(User $user, Certificate $certificate): Response
    {
        if ($user->role === 'student' && (int) $certificate->user_id === (int) $user->id) {
            return Response::allow();
        }

        return Response::denyAsNotFound('Không tìm thấy chứng chỉ.');
    }
}
