<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Tìm khóa học sinh viên được thấy (CoursePolicy::view: đang công bố, hoặc đã đăng ký – kể cả đã gỡ công bố;
 * còn lại 404) và enrollment của CHÍNH sinh viên đó. Không dùng route binding (chạy trước middleware role).
 */
trait ResolvesStudentCourse
{
    use ResolvesCourse;

    protected function findVisibleCourse(string $courseId): Course
    {
        $course = $this->findCourse($courseId);
        Gate::authorize('view', $course);

        return $course;
    }

    /**
     * Enrollment của người gọi trong khóa học; không có → 404 với thông báo $notFound (không tiết lộ tài nguyên).
     */
    protected function ownEnrollment(User $student, Course $course, string $notFound): Enrollment
    {
        return $course->enrollments()->where('user_id', $student->id)->first() ?? abort(404, $notFound);
    }
}
