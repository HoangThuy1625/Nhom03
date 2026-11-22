<?php

namespace Tests\Feature\Courses;

use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Enrollment;
use App\Models\User;
use App\Policies\CourseDocumentPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * P0.2b-3 – quyền xem học liệu khóa học (CourseDocumentPolicy::view), ERD_DATABASE_STATUS.md mục 4.3.1, 7.
 * Quy tắc sinh viên: có enrollment của CHÍNH khóa học và `retired_at IS NULL OR enrolled_at < retired_at`.
 * (API sinh viên thuộc P0.2b-5; ở đây kiểm chứng quy tắc phân quyền mà các API đó sẽ dùng.)
 */
class CourseDocumentPolicyTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    private Carbon $retiredAt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->course = Course::factory()->published()->create();
        $this->retiredAt = Carbon::parse('2026-11-10 12:00:00');
    }

    private function studentEnrolledAt(mixed $at, ?Course $course = null): User
    {
        return Enrollment::factory()->for($course ?? $this->course)->create(['enrolled_at' => $at])->user;
    }

    private function retiredLink(): CourseDocument
    {
        return CourseDocument::factory()->for($this->course)->retired(at: $this->retiredAt)->create();
    }

    private function assertNotFound(User $user, CourseDocument $link, string $message): void
    {
        $response = Gate::forUser($user)->inspect('view', $link);
        $this->assertTrue($response->denied(), $message);
        $this->assertSame(404, $response->status(), $message.' – phải là 404, không tiết lộ học liệu');
    }

    public function test_policy_is_discovered_for_course_document(): void
    {
        $this->assertInstanceOf(CourseDocumentPolicy::class, Gate::getPolicyFor(CourseDocument::class));
    }

    public function test_student_enrolled_before_retirement_keeps_access(): void
    {
        $link = $this->retiredLink();
        $student = $this->studentEnrolledAt($this->retiredAt->copy()->subSecond());

        $this->assertTrue(Gate::forUser($student)->allows('view', $link));
    }

    public function test_student_enrolled_at_or_after_retirement_has_no_access(): void
    {
        $link = $this->retiredLink();

        $this->assertNotFound($this->studentEnrolledAt($this->retiredAt->copy()->addSecond()), $link, 'Đăng ký sau thời điểm ngừng sử dụng');
        $this->assertNotFound($this->studentEnrolledAt($this->retiredAt->copy()), $link, 'enrolled_at = retired_at (không thỏa enrolled_at < retired_at)');
    }

    public function test_enrolled_student_sees_active_material_even_after_unpublish(): void
    {
        $link = CourseDocument::factory()->for($this->course)->create();
        $student = $this->studentEnrolledAt(now());
        $this->course->forceFill(['status' => 'draft'])->save();

        $this->assertTrue(Gate::forUser($student)->allows('view', $link->fresh()));
    }

    public function test_student_without_enrollment_or_enrolled_elsewhere_has_no_access(): void
    {
        $link = CourseDocument::factory()->for($this->course)->create();
        $elsewhere = $this->studentEnrolledAt(now()->subYear(), Course::factory()->published()->create());

        $this->assertNotFound(User::factory()->create(), $link, 'Chưa đăng ký, dù khóa học đang công bố');
        $this->assertNotFound($elsewhere, $link, 'Đăng ký khóa học khác');
    }

    public function test_soft_deleted_document_or_course_is_hidden_from_everyone(): void
    {
        $admin = User::factory()->admin()->create();
        $student = $this->studentEnrolledAt(now()->subDay());
        $link = CourseDocument::factory()->for($this->course)->create();
        $this->assertTrue(Gate::forUser($admin)->allows('view', $link));

        $link->document->delete();
        $this->assertNotFound($student, $link->fresh(), 'Học liệu đã xóa mềm');
        $this->assertNotFound($admin, $link->fresh(), 'Học liệu đã xóa mềm (admin)');

        $other = CourseDocument::factory()->for($deleted = Course::factory()->create())->create();
        $deleted->delete();
        $this->assertNotFound($admin, $other->fresh(), 'Khóa học đã xóa mềm');
    }

    public function test_admin_sees_retired_material(): void
    {
        $this->assertTrue(Gate::forUser(User::factory()->admin()->create())->allows('view', $this->retiredLink()));
    }
}
