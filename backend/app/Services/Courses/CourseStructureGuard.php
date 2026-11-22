<?php

namespace App\Services\Courses;

use App\Exceptions\CourseRuleException;
use App\Models\Course;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Quy ước khóa dòng cho mọi thay đổi cấu trúc khóa học (ERD_DATABASE_STATUS.md mục 4.2.1, C2):
 *  1. Luôn khóa dòng `courses` TRƯỚC (SELECT … FOR UPDATE), sau đó mới đọc/ghi bảng con
 *     (course_documents, course_quizzes, course_completion_requirements, enrollments…).
 *  2. Kiểm tra "đã có enrollment" và ghi thay đổi trong CÙNG transaction đang giữ khóa.
 * Đăng ký khóa học (P0.2b-5) cũng phải khóa cùng dòng `courses` nên không thể chen giữa kiểm tra và ghi.
 */
class CourseStructureGuard
{
    /**
     * Khóa dòng khóa học (chưa xóa mềm) trong transaction hiện tại; không còn thì 404.
     */
    public function lockCourse(Course $course): Course
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('lockCourse() phải được gọi bên trong transaction.');
        }

        return Course::query()->whereKey($course->getKey())->lockForUpdate()->first()
            ?? abort(404, 'Không tìm thấy khóa học.');
    }

    /**
     * Khóa học đã có lượt đăng ký nào chưa (gọi trên bản ghi đã khóa).
     */
    public function hasEnrollments(Course $lockedCourse): bool
    {
        return $lockedCourse->enrollments()->exists();
    }

    /**
     * Từ enrollment đầu tiên, cấu trúc ảnh hưởng điều kiện cấp chứng chỉ bị khóa: 422 course_structure_locked.
     */
    public function assertStructureUnlocked(Course $lockedCourse): void
    {
        if ($this->hasEnrollments($lockedCourse)) {
            throw CourseRuleException::structureLocked();
        }
    }
}
