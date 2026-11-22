<?php

namespace Tests\Feature\Courses;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Policies\CoursePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * P0.2b-2 – CoursePolicy: quyền trên từng khóa học (admin quản lý; sinh viên chỉ thấy khóa đã công bố hoặc đã đăng ký).
 */
class CoursePolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_policy_is_discovered_for_course(): void
    {
        $this->assertInstanceOf(CoursePolicy::class, Gate::getPolicyFor(Course::class));
    }

    public function test_admin_can_manage_every_course(): void
    {
        $admin = User::factory()->admin()->create();
        $course = Course::factory()->create();

        foreach (['view', 'update', 'delete', 'publish', 'unpublish', 'manageStructure', 'viewStatusHistories'] as $ability) {
            $this->assertTrue(Gate::forUser($admin)->allows($ability, $course), $ability);
        }
        $this->assertTrue(Gate::forUser($admin)->allows('viewAny', Course::class));
        $this->assertTrue(Gate::forUser($admin)->allows('create', Course::class));
    }

    public function test_student_has_no_management_ability(): void
    {
        $student = User::factory()->create();
        $course = Course::factory()->published()->create();
        Enrollment::factory()->for($student)->for($course)->create();

        foreach (['update', 'delete', 'publish', 'unpublish', 'manageStructure', 'viewStatusHistories'] as $ability) {
            $this->assertFalse(Gate::forUser($student)->allows($ability, $course), $ability);
        }
        $this->assertFalse(Gate::forUser($student)->allows('viewAny', Course::class));
        $this->assertFalse(Gate::forUser($student)->allows('create', Course::class));
    }

    public function test_student_views_published_courses_and_own_enrolled_courses_only(): void
    {
        $student = User::factory()->create();
        $published = Course::factory()->published()->create();
        $draft = Course::factory()->create();
        $unpublishedButEnrolled = Course::factory()->create();
        Enrollment::factory()->for($student)->for($unpublishedButEnrolled)->create();
        $enrolledByOther = Course::factory()->create();
        Enrollment::factory()->for($enrolledByOther)->create();

        $gate = Gate::forUser($student);
        $this->assertTrue($gate->allows('view', $published));
        $this->assertTrue($gate->allows('view', $unpublishedButEnrolled), 'Đã đăng ký vẫn xem được khi khóa học bị gỡ công bố');

        foreach ([$draft, $enrolledByOther] as $hidden) {
            $response = $gate->inspect('view', $hidden);
            $this->assertTrue($response->denied());
            $this->assertSame(404, $response->status(), 'Không tiết lộ khóa học tồn tại: 404');
        }
    }
}
