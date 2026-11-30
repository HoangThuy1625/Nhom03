<?php

namespace Database\Factories;

use App\Enums\EnrollmentStatus;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Mốc phạm vi tiến độ progress_scope_link_id (NOT NULL từ P0.3-2) theo đúng cách service đăng ký gán: id liên kết học
 * liệu lớn nhất của khóa học tại thời điểm tạo. Khóa học chưa có liên kết nào → tạo ĐÚNG MỘT liên kết cho khóa học đó
 * (khóa học published thực tế luôn có học liệu); lần gọi sau dùng lại liên kết sẵn có, không tạo trùng.
 *
 * @extends Factory<Enrollment>
 */
class EnrollmentFactory extends Factory
{
    protected $model = Enrollment::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'course_id' => Course::factory()->published(),
            'progress_scope_link_id' => fn (array $attributes) => self::scopeLinkFor((int) $attributes['course_id']),
            'status' => EnrollmentStatus::InProgress->value,
            'enrolled_at' => now(),
            'completed_at' => null,
        ];
    }

    private static function scopeLinkFor(int $courseId): int
    {
        $existing = CourseDocument::query()->where('course_id', $courseId)->max('id');

        return $existing !== null
            ? (int) $existing
            : CourseDocument::factory()->create(['course_id' => $courseId])->id;
    }

    public function completed(): static
    {
        return $this->state(fn () => [
            'status' => EnrollmentStatus::Completed->value,
            'completed_at' => now(),
        ]);
    }
}
