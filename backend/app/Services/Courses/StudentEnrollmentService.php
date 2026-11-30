<?php

namespace App\Services\Courses;

use App\Enums\EnrollmentStatus;
use App\Exceptions\CourseRuleException;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Đăng ký khóa học của sinh viên (ERD_DATABASE_STATUS.md mục 4.6 – F14), idempotent.
 *
 *  1. Đã có enrollment (kể cả khóa học đã gỡ công bố) → trả enrollment hiện có, không đổi gì (HTTP 200).
 *  2. Chưa có: transaction khóa dòng `courses` TRƯỚC (CourseStructureGuard – cùng khóa với công bố/gỡ công bố và các
 *     thay đổi bị khóa ở 4.2.1), kiểm tra lại published + chưa xóa mềm và enrollment hiện có, rồi tạo (HTTP 201).
 *  3. Hai request đồng thời: UNIQUE(user_id, course_id) chặn bản ghi thứ hai → bắt lỗi, đọc lại enrollment (200).
 *
 * user_id, status, enrolled_at, completed_at luôn do server đặt. P0.3-2: progress_scope_link_id = MAX(course_documents.id)
 * của khóa học, đọc sau khi đã khóa courses (không thêm khóa mới); khóa học không có học liệu → 409, không tạo enrollment.
 */
class StudentEnrollmentService
{
    public function __construct(private readonly CourseStructureGuard $guard) {}

    /**
     * @return array{Enrollment, bool} [enrollment, có vừa tạo mới hay không]
     */
    public function enroll(User $student, Course $course): array
    {
        $existing = $this->existing($student, $course);
        if ($existing !== null) {
            return [$existing, false];
        }

        try {
            return DB::transaction(function () use ($student, $course): array {
                $locked = $this->guard->lockCourse($course);

                $existing = $this->existing($student, $locked);
                if ($existing !== null) {
                    return [$existing, false];
                }
                if (! $locked->isPublished()) {
                    abort(404, 'Không tìm thấy khóa học.');
                }

                // Mốc phạm vi tiến độ (P0.3-2, mục 4.3.2): đọc SAU khi khóa courses – thêm học liệu cũng khóa courses
                // trước khi tạo course_documents, nên id lớn nhất ở đây đúng thứ tự commit. Không có → không tạo.
                $scopeLinkId = CourseDocument::query()->where('course_id', $locked->id)->max('id');
                if ($scopeLinkId === null) {
                    throw CourseRuleException::noProgressScope();
                }

                $enrollment = new Enrollment;
                $enrollment->forceFill([
                    'user_id' => $student->id,
                    'course_id' => $locked->id,
                    'progress_scope_link_id' => (int) $scopeLinkId,
                    'status' => EnrollmentStatus::InProgress,
                    'enrolled_at' => now(),
                    'completed_at' => null,
                ])->save();

                return [$enrollment, true];
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Request song song đã tạo enrollment giữa lúc kiểm tra và lúc ghi: đọc lại bản ghi đó
            return [$this->existing($student, $course) ?? throw $exception, false];
        }
    }

    private function existing(User $student, Course $course): ?Enrollment
    {
        return Enrollment::query()->where('user_id', $student->id)->where('course_id', $course->id)->first();
    }
}
