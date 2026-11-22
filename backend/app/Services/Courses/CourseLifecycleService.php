<?php

namespace App\Services\Courses;

use App\Enums\CourseStatus;
use App\Exceptions\CourseRuleException;
use App\Models\Course;
use App\Models\CourseCompletionRequirement;
use App\Models\CourseStatusHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Vòng đời khóa học do admin thực hiện (ERD_DATABASE_STATUS.md mục 4.1, 4.2, 4.2.1).
 *
 * Mọi thao tác ghi chạy trong một transaction và khóa dòng `courses` trước (CourseStructureGuard).
 * Thay đổi trạng thái và lịch sử trạng thái được ghi CÙNG transaction: lỗi ở bất kỳ bước nào → không có gì được lưu.
 */
class CourseLifecycleService
{
    public function __construct(
        private readonly CourseStructureGuard $guard,
        private readonly CoursePublicationChecker $checker,
    ) {}

    /**
     * Tạo khóa học draft; created_by là admin đang đăng nhập; ghi lịch sử NULL → draft.
     *
     * @param  array{title: string, subject: string, description?: ?string, level?: ?string}  $data
     */
    public function create(User $admin, array $data): Course
    {
        return DB::transaction(function () use ($admin, $data): Course {
            $course = new Course($data);
            $course->forceFill(['created_by' => $admin->id, 'status' => CourseStatus::Draft, 'published_at' => null])->save();
            $this->recordStatus($course, $admin, null, CourseStatus::Draft);

            return $course;
        });
    }

    /**
     * Sửa thông tin nội dung (title, description, subject, level) – được phép cả sau enrollment đầu tiên.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Course $course, array $data): Course
    {
        return DB::transaction(function () use ($course, $data): Course {
            $locked = $this->guard->lockCourse($course);
            $locked->fill($data)->save();

            return $locked;
        });
    }

    /**
     * Xóa mềm – chỉ khi chưa có enrollment nào (không phải thay đổi trạng thái nên không ghi lịch sử trạng thái).
     */
    public function delete(Course $course): void
    {
        DB::transaction(function () use ($course): void {
            $locked = $this->guard->lockCourse($course);
            if ($this->guard->hasEnrollments($locked)) {
                throw CourseRuleException::hasEnrollments();
            }
            $locked->delete();
        });
    }

    /**
     * Tạo hoặc sửa điều kiện hoàn thành – bị khóa từ enrollment đầu tiên (C2).
     *
     * @param  array{min_final_score: mixed, required_learning_material_percent: int, video_watch_threshold_percent: int}  $data
     */
    public function saveCompletionRequirements(Course $course, array $data): CourseCompletionRequirement
    {
        return DB::transaction(function () use ($course, $data): CourseCompletionRequirement {
            $locked = $this->guard->lockCourse($course);
            $this->guard->assertStructureUnlocked($locked);

            return $locked->completionRequirement()->updateOrCreate([], $data);
        });
    }

    /**
     * draft → published khi đạt mọi điều kiện (mục 4.2); không có cơ chế bỏ qua.
     */
    public function publish(Course $course, User $admin): Course
    {
        return DB::transaction(function () use ($course, $admin): Course {
            $locked = $this->guard->lockCourse($course);
            if ($locked->status === CourseStatus::Published) {
                throw CourseRuleException::alreadyPublished();
            }

            $failures = $this->checker->failures($locked);
            if ($failures !== []) {
                throw CourseRuleException::notPublishable($failures);
            }

            $locked->forceFill(['status' => CourseStatus::Published, 'published_at' => now()])->save();
            $this->recordStatus($locked, $admin, CourseStatus::Draft, CourseStatus::Published);

            return $locked;
        });
    }

    /**
     * published → draft, bắt buộc lý do. Sinh viên đã đăng ký vẫn truy cập; published_at giữ lần công bố gần nhất.
     */
    public function unpublish(Course $course, User $admin, string $reason): Course
    {
        return DB::transaction(function () use ($course, $admin, $reason): Course {
            $locked = $this->guard->lockCourse($course);
            if ($locked->status !== CourseStatus::Published) {
                throw CourseRuleException::notPublished();
            }

            $locked->forceFill(['status' => CourseStatus::Draft])->save();
            $this->recordStatus($locked, $admin, CourseStatus::Published, CourseStatus::Draft, $reason);

            return $locked;
        });
    }

    /**
     * Lịch sử trạng thái – chỉ ghi thêm, gọi bên trong transaction của thao tác đổi trạng thái.
     */
    private function recordStatus(Course $course, User $admin, ?CourseStatus $from, CourseStatus $to, ?string $reason = null): void
    {
        (new CourseStatusHistory)->forceFill([
            'course_id' => $course->id,
            'performed_by' => $admin->id,
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'performed_at' => now(),
        ])->save();
    }
}
