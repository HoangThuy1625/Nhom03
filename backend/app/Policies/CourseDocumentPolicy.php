<?php

namespace App\Policies;

use App\Enums\DocumentScope;
use App\Models\CourseDocument;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Quyền xem một học liệu trong khóa học (thông tin + nội dung trích xuất) – ERD_DATABASE_STATUS.md mục 4.3.1, 7.
 *
 * - Admin: mọi liên kết của khóa học chưa xóa mềm (kể cả đã ngừng sử dụng).
 * - Sinh viên: khóa học chưa xóa mềm, học liệu scope = course chưa xóa mềm, có enrollment của CHÍNH khóa học đó và
 *   `retired_at IS NULL OR enrolled_at < retired_at` (đăng ký trước thời điểm ngừng sử dụng mới được xem tiếp).
 *   Việc admin vẫn thấy liên kết không cấp quyền cho sinh viên.
 * - Còn lại: 404 (không tiết lộ học liệu có tồn tại hay không).
 *
 * Mọi thao tác ghi (tải lên, sắp xếp, ngừng sử dụng, gỡ liên kết, trích xuất) dùng CoursePolicy::manageStructure.
 */
class CourseDocumentPolicy
{
    public function view(User $user, CourseDocument $link): Response
    {
        $course = $link->course; // quan hệ mặc định bỏ khóa học đã xóa mềm
        $document = $link->document; // withTrashed

        if ($course === null || $document === null || $document->trashed() || $document->scope !== DocumentScope::Course) {
            return $this->notFound();
        }

        if ($user->role === 'admin') {
            return Response::allow();
        }

        if ($user->role !== 'student') {
            return $this->notFound();
        }

        $enrollment = $course->enrollments()->where('user_id', $user->id)->first();
        if ($enrollment === null) {
            return $this->notFound();
        }

        // Đúng điều kiện đã thống nhất: enrolled_at < retired_at (bằng nhau → không được xem)
        if ($link->retired_at === null || $enrollment->enrolled_at->lt($link->retired_at)) {
            return Response::allow();
        }

        return $this->notFound();
    }

    private function notFound(): Response
    {
        return Response::denyAsNotFound('Không tìm thấy học liệu.');
    }
}
