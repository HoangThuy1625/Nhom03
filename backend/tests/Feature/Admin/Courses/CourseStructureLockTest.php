<?php

namespace Tests\Feature\Admin\Courses;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseCompletionRequirement;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsPublishableCourse;
use Tests\TestCase;

/**
 * P0.2b-2 – khóa cấu trúc từ enrollment đầu tiên (C2, ERD_DATABASE_STATUS.md mục 4.2.1) cho phạm vi của bước này:
 * điều kiện hoàn thành bị khóa; thông tin nội dung và gỡ công bố vẫn được phép.
 * (Khóa is_required/quiz/học liệu thuộc P0.2b-3/4. Race condition kiểm chứng trên MySQL – F8.)
 */
class CourseStructureLockTest extends TestCase
{
    use BuildsPublishableCourse, RefreshDatabase;

    private User $admin;

    private const VALID = ['min_final_score' => 65.5, 'required_learning_material_percent' => 75, 'video_watch_threshold_percent' => 85];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/admin']);
        $this->admin = User::factory()->admin()->create();
    }

    private function putRequirements(Course $course, array $payload): TestResponse
    {
        return $this->actingAs($this->admin, 'web')->putJson("/api/admin/courses/{$course->id}/completion-requirements", $payload);
    }

    public function test_requirements_are_created_then_updated_before_any_enrollment(): void
    {
        $course = Course::factory()->create();

        // Lần đầu tạo bản ghi → 201; các lần sau cập nhật cùng bản ghi → 200
        $this->putRequirements($course, self::VALID)->assertCreated()
            ->assertJsonPath('data.min_final_score', '65.50')
            ->assertJsonPath('data.required_learning_material_percent', 75)
            ->assertJsonPath('data.video_watch_threshold_percent', 85);

        $this->putRequirements($course, ['min_final_score' => 0, 'required_learning_material_percent' => 0, 'video_watch_threshold_percent' => 1])->assertOk();
        $this->putRequirements($course, ['min_final_score' => 100, 'required_learning_material_percent' => 100, 'video_watch_threshold_percent' => 100])->assertOk();

        $requirement = CourseCompletionRequirement::sole();
        $this->assertSame($course->id, $requirement->course_id);
        $this->assertSame('100.00', $requirement->min_final_score);
    }

    public function test_requirement_validation(): void
    {
        $course = Course::factory()->create();

        $this->putRequirements($course, [])->assertUnprocessable()
            ->assertJsonValidationErrors(['min_final_score', 'required_learning_material_percent', 'video_watch_threshold_percent']);
        $this->putRequirements($course, ['min_final_score' => 100.01, 'required_learning_material_percent' => 101, 'video_watch_threshold_percent' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors(['min_final_score', 'required_learning_material_percent', 'video_watch_threshold_percent']);
        $this->putRequirements($course, ['min_final_score' => -1, 'required_learning_material_percent' => -1, 'video_watch_threshold_percent' => 101])
            ->assertUnprocessable()->assertJsonValidationErrors(['min_final_score', 'required_learning_material_percent', 'video_watch_threshold_percent']);
        $this->putRequirements($course, ['min_final_score' => 50.123, 'required_learning_material_percent' => 50.5, 'video_watch_threshold_percent' => 'abc'])
            ->assertUnprocessable()->assertJsonValidationErrors(['min_final_score', 'required_learning_material_percent', 'video_watch_threshold_percent']);

        $this->assertSame(0, CourseCompletionRequirement::count());
    }

    public function test_requirements_are_locked_after_first_enrollment(): void
    {
        ['course' => $course] = $this->publishableCourse($this->admin);
        $before = $course->completionRequirement->only(['min_final_score', 'required_learning_material_percent', 'video_watch_threshold_percent']);
        Enrollment::factory()->for($course)->create();

        $this->putRequirements($course, self::VALID)->assertUnprocessable()->assertExactJson([
            'message' => 'Khóa học đã có sinh viên đăng ký nên không thể thay đổi cấu trúc này.',
            'code' => 'course_structure_locked',
        ]);

        $this->assertSame($before, $course->completionRequirement()->first()->only(array_keys($before)));
        $this->assertSame(1, CourseCompletionRequirement::count(), 'Không xóa/tạo lại điều kiện hoàn thành');
    }

    public function test_lock_applies_even_after_unpublish_and_even_if_requirements_never_existed(): void
    {
        $course = Course::factory()->create();
        Enrollment::factory()->for($course)->create();

        $this->putRequirements($course, self::VALID)->assertUnprocessable()->assertJsonPath('code', 'course_structure_locked');
        $this->assertSame(0, CourseCompletionRequirement::count());
    }

    public function test_content_update_and_unpublish_remain_allowed_after_enrollment(): void
    {
        ['course' => $course] = $this->publishableCourse($this->admin);
        $this->actingAs($this->admin, 'web')->postJson("/api/admin/courses/{$course->id}/publish")->assertOk();
        Enrollment::factory()->for($course)->create();
        $as = $this->actingAs($this->admin, 'web');

        $as->patchJson("/api/admin/courses/{$course->id}", ['title' => 'Tiêu đề mới', 'description' => 'Mô tả mới', 'level' => 'Cơ bản'])
            ->assertOk()->assertJsonPath('data.title', 'Tiêu đề mới');
        $as->postJson("/api/admin/courses/{$course->id}/unpublish", ['reason' => 'Bảo trì'])->assertOk();

        $this->assertSame(CourseStatus::Draft, $course->fresh()->status);
    }
}
