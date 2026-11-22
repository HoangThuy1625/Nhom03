<?php

namespace App\Policies;

use App\Models\Course;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Quyền trên từng khóa học (ERD_DATABASE_STATUS.md mục 7). Middleware role:admin / role:student vẫn là lớp chặn
 * đầu tiên theo nhóm route; policy kiểm tra trên từng bản ghi.
 *
 * Khóa học không được phép thấy luôn trả 404 (denyAsNotFound) để không tiết lộ sự tồn tại (IDOR).
 * Không có quyền nào cho admin xem danh sách/tiến độ/điểm/bài làm của từng sinh viên.
 */
class CoursePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isAdmin($user);
    }

    /**
     * Admin: mọi khóa học chưa xóa mềm. Sinh viên: khóa học đang công bố, hoặc khóa học mình đã đăng ký
     * (ở mọi trạng thái, kể cả đã gỡ công bố – mục 4.1). Còn lại: 404.
     */
    public function view(User $user, Course $course): Response
    {
        if ($this->isAdmin($user)) {
            return Response::allow();
        }

        if ($user->role === 'student'
            && ($course->isPublished() || $course->enrollments()->where('user_id', $user->id)->exists())) {
            return Response::allow();
        }

        return Response::denyAsNotFound('Không tìm thấy khóa học.');
    }

    public function create(User $user): bool
    {
        return $this->isAdmin($user);
    }

    public function update(User $user, Course $course): bool
    {
        return $this->isAdmin($user);
    }

    public function delete(User $user, Course $course): bool
    {
        return $this->isAdmin($user);
    }

    public function publish(User $user, Course $course): bool
    {
        return $this->isAdmin($user);
    }

    public function unpublish(User $user, Course $course): bool
    {
        return $this->isAdmin($user);
    }

    /**
     * Cấu hình điều kiện hoàn thành, học liệu, quiz của khóa học (thay đổi cấu trúc).
     */
    public function manageStructure(User $user, Course $course): bool
    {
        return $this->isAdmin($user);
    }

    public function viewStatusHistories(User $user, Course $course): bool
    {
        return $this->isAdmin($user);
    }

    private function isAdmin(User $user): bool
    {
        return $user->role === 'admin';
    }
}
