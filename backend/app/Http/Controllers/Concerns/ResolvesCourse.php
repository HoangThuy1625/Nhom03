<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Course;

/**
 * Tìm khóa học (chưa xóa mềm) theo ID dạng chuỗi trong controller, SAU middleware role.
 *
 * Không dùng route-model binding: binding chạy trước middleware role, khiến người sai vai trò nhận 404/403 khác nhau
 * tùy ID có tồn tại hay không. ID vượt giới hạn số nguyên của PHP không thể là khóa chính hợp lệ nên trả 404 ngay.
 */
trait ResolvesCourse
{
    protected function findCourse(string $courseId): Course
    {
        $id = filter_var(ltrim($courseId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $course = $id === false ? null : Course::query()->find($id);

        return $course ?? abort(404, 'Không tìm thấy khóa học.');
    }
}
