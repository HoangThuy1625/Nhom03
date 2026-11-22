<?php

namespace Tests\Feature\Admin\Courses;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseStatusHistory;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P0.2b-2 – API quản lý khóa học của admin: phân quyền, IDOR/404, CRUD, validation, chống gán hàng loạt, quyền riêng tư.
 */
class AdminCourseApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/admin']);
        $this->admin = User::factory()->admin()->create(['full_name' => 'Quản trị viên', 'email' => 'qtv@example.com']);
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function courseEndpoints(): array
    {
        return [
            'chi tiết' => ['getJson', '/api/admin/courses/%d', []],
            'sửa' => ['patchJson', '/api/admin/courses/%d', ['title' => 'Mới']],
            'xóa' => ['deleteJson', '/api/admin/courses/%d', []],
            'điều kiện hoàn thành' => ['putJson', '/api/admin/courses/%d/completion-requirements', [
                'min_final_score' => 60, 'required_learning_material_percent' => 80, 'video_watch_threshold_percent' => 90,
            ]],
            'công bố' => ['postJson', '/api/admin/courses/%d/publish', []],
            'gỡ công bố' => ['postJson', '/api/admin/courses/%d/unpublish', ['reason' => 'Lý do']],
            'lịch sử trạng thái' => ['getJson', '/api/admin/courses/%d/status-histories', []],
        ];
    }

    // ---------- Phân quyền ----------

    #[DataProvider('courseEndpoints')]
    public function test_guest_gets_401(string $method, string $uri, array $payload): void
    {
        $course = Course::factory()->create();

        $this->{$method}(sprintf($uri, $course->id), $payload)->assertUnauthorized();
        $this->getJson('/api/admin/courses')->assertUnauthorized();
        $this->postJson('/api/admin/courses', ['title' => 'x', 'subject' => 'y'])->assertUnauthorized();
    }

    #[DataProvider('courseEndpoints')]
    public function test_student_gets_same_403_for_existing_and_missing_courses(string $method, string $uri, array $payload): void
    {
        $student = User::factory()->create();
        $course = Course::factory()->published()->create();

        // Cùng 403 dù khóa học có tồn tại hay không: không lộ ID nào có thật
        foreach ([$course->id, 999999] as $id) {
            $this->actingAs($student, 'web')->{$method}(sprintf($uri, $id), $payload)
                ->assertForbidden()
                ->assertJsonPath('code', 'forbidden');
        }
        $this->assertSame(CourseStatus::Published, $course->fresh()->status);
        $this->assertFalse($course->fresh()->trashed());
    }

    public function test_student_cannot_list_or_create_courses(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student, 'web')->getJson('/api/admin/courses')->assertForbidden();
        $this->actingAs($student, 'web')->postJson('/api/admin/courses', ['title' => 'x', 'subject' => 'y'])->assertForbidden();
        $this->assertSame(0, Course::count());
    }

    #[DataProvider('courseEndpoints')]
    public function test_missing_soft_deleted_and_out_of_range_ids_return_404(string $method, string $uri, array $payload): void
    {
        $trashed = Course::factory()->create();
        $trashed->delete();

        foreach ([999999, $trashed->id, '99999999999999999999'] as $id) {
            $this->actingAs($this->admin, 'web')->{$method}(str_replace('%d', (string) $id, $uri), $payload)
                ->assertNotFound()
                ->assertJsonPath('message', 'Không tìm thấy khóa học.');
        }
        $this->actingAs($this->admin, 'web')->getJson('/api/admin/courses/abc')->assertNotFound();
    }

    // ---------- Tạo ----------

    public function test_admin_creates_draft_course_with_created_by_from_session_and_history(): void
    {
        $other = User::factory()->admin()->create();

        $response = $this->actingAs($this->admin, 'web')->postJson('/api/admin/courses', [
            'title' => 'Cơ sở dữ liệu nâng cao',
            'subject' => 'Cơ sở dữ liệu',
            'description' => 'Mô tả',
            'level' => 'Nâng cao',
            // Các trường cấm: phải bị bỏ qua
            'created_by' => $other->id,
            'status' => 'published',
            'published_at' => '2026-01-01 00:00:00',
            'deleted_at' => '2026-01-01 00:00:00',
            'user_id' => $other->id,
            'role' => 'admin',
            'cover_image_path' => 'x.png',
        ])->assertCreated();

        $response->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.published_at', null)
            ->assertJsonPath('data.created_by.id', $this->admin->id)
            ->assertJsonPath('data.enrollments_count', 0)
            ->assertJsonMissingPath('data.cover_image_path');

        $course = Course::firstOrFail();
        $this->assertSame($this->admin->id, $course->created_by);
        $this->assertSame(CourseStatus::Draft, $course->status);
        $this->assertNull($course->published_at);
        $this->assertNull($course->deleted_at);
        $this->assertNull($course->cover_image_path);

        $history = CourseStatusHistory::sole();
        $this->assertNull($history->from_status);
        $this->assertSame(CourseStatus::Draft, $history->to_status);
        $this->assertSame($this->admin->id, $history->performed_by);
    }

    public function test_create_validation(): void
    {
        $as = $this->actingAs($this->admin, 'web');

        $as->postJson('/api/admin/courses', [])->assertUnprocessable()->assertJsonValidationErrors(['title', 'subject']);
        $as->postJson('/api/admin/courses', ['title' => '   ', 'subject' => ''])->assertUnprocessable()
            ->assertJsonValidationErrors(['title' => 'Vui lòng nhập tiêu đề khóa học.', 'subject' => 'Vui lòng nhập môn học.']);
        $as->postJson('/api/admin/courses', [
            'title' => str_repeat('a', 256), 'subject' => str_repeat('b', 256),
            'description' => str_repeat('c', 5001), 'level' => str_repeat('d', 101),
        ])->assertUnprocessable()->assertJsonValidationErrors(['title', 'subject', 'description', 'level']);
        $as->postJson('/api/admin/courses', ['title' => ['mảng'], 'subject' => 123])->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'subject']);

        $as->postJson('/api/admin/courses', [
            'title' => str_repeat('a', 255), 'subject' => str_repeat('b', 255),
            'description' => str_repeat('c', 5000), 'level' => str_repeat('d', 100),
        ])->assertCreated();
        $this->assertSame(1, Course::count());
        $this->assertSame(1, CourseStatusHistory::count());
    }

    // ---------- Danh sách / chi tiết ----------

    public function test_list_filters_paginates_and_hides_soft_deleted(): void
    {
        $draft = Course::factory()->create(['title' => 'Giải tích', 'subject' => 'Toán']);
        $published = Course::factory()->published()->create(['title' => 'Lập trình web', 'subject' => 'Tin học']);
        Course::factory()->create(['title' => 'Đã xóa'])->delete();
        Enrollment::factory()->count(2)->for($published)->create();

        $as = $this->actingAs($this->admin, 'web');
        $all = $as->getJson('/api/admin/courses')->assertOk();
        $this->assertEqualsCanonicalizing([$draft->id, $published->id], array_column($all->json('data'), 'id'));
        $this->assertSame(2, $all->json('meta.total'));

        $as->getJson('/api/admin/courses?status=published')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $published->id)
            ->assertJsonPath('data.0.enrollments_count', 2);
        $as->getJson('/api/admin/courses?q=Toán')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $draft->id);
        $as->getJson('/api/admin/courses?per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.last_page', 2);
        $as->getJson('/api/admin/courses?status=archived&per_page=51')->assertUnprocessable()
            ->assertJsonValidationErrors(['status', 'per_page']);
    }

    public function test_show_contains_publication_check_and_only_enrollment_count(): void
    {
        $student = User::factory()->create(['full_name' => 'Nguyễn Sinh Viên', 'email' => 'sinhvien@example.com']);
        $course = Course::factory()->published()->create();
        Enrollment::factory()->for($student)->for($course)->create();

        $response = $this->actingAs($this->admin, 'web')->getJson("/api/admin/courses/{$course->id}")->assertOk();

        $response->assertJsonPath('data.id', $course->id)
            ->assertJsonPath('data.enrollments_count', 1)
            ->assertJsonPath('data.publication.publishable', false)
            ->assertJsonPath('data.completion_requirement', null);
        $this->assertNotEmpty($response->json('data.publication.failed_conditions'));

        // Quyền riêng tư (R5): không có dữ liệu cá nhân, tiến độ, điểm, bài làm của sinh viên
        $body = $response->getContent();
        foreach (['Nguyễn Sinh Viên', 'sinhvien@example.com', '"enrollments":', 'enrolled_at', 'submissions', '"score"', '"progress'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body);
        }
    }

    public function test_list_does_not_expose_student_data(): void
    {
        $student = User::factory()->create(['full_name' => 'Trần Riêng Tư', 'email' => 'rieng.tu@example.com']);
        Enrollment::factory()->for($student)->create();

        $body = $this->actingAs($this->admin, 'web')->getJson('/api/admin/courses')->assertOk()->getContent();

        foreach (['Trần Riêng Tư', 'rieng.tu@example.com', 'enrolled_at', '"enrollments":'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body);
        }
    }

    // ---------- Sửa ----------

    public function test_update_changes_content_but_never_status_published_at_or_creator(): void
    {
        $course = Course::factory()->create(['title' => 'Cũ']);
        $other = User::factory()->admin()->create();

        $this->actingAs($this->admin, 'web')->patchJson("/api/admin/courses/{$course->id}", [
            'title' => 'Mới',
            'level' => null,
            'status' => 'published',
            'published_at' => now()->toIso8601String(),
            'created_by' => $other->id,
            'deleted_at' => now()->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.title', 'Mới')->assertJsonPath('data.status', 'draft');

        $fresh = $course->fresh();
        $this->assertSame('Mới', $fresh->title);
        $this->assertSame(CourseStatus::Draft, $fresh->status);
        $this->assertNull($fresh->published_at);
        $this->assertSame($course->created_by, $fresh->created_by);
        $this->assertFalse($fresh->trashed());
        $this->assertSame(0, CourseStatusHistory::count(), 'Sửa nội dung không ghi lịch sử trạng thái');
    }

    public function test_update_validation_only_checks_sent_fields(): void
    {
        $course = Course::factory()->create(['title' => 'Giữ nguyên', 'subject' => 'Toán']);
        $as = $this->actingAs($this->admin, 'web');

        $as->patchJson("/api/admin/courses/{$course->id}", ['title' => ''])->assertUnprocessable()->assertJsonValidationErrors('title');
        $as->patchJson("/api/admin/courses/{$course->id}", ['subject' => str_repeat('x', 256)])->assertUnprocessable()->assertJsonValidationErrors('subject');
        $as->patchJson("/api/admin/courses/{$course->id}", ['description' => 'Chỉ đổi mô tả'])->assertOk()
            ->assertJsonPath('data.title', 'Giữ nguyên')->assertJsonPath('data.description', 'Chỉ đổi mô tả');
    }

    // ---------- Xóa mềm ----------

    public function test_delete_soft_deletes_course_without_enrollments(): void
    {
        $course = Course::factory()->published()->create();

        $this->actingAs($this->admin, 'web')->deleteJson("/api/admin/courses/{$course->id}")
            ->assertOk()->assertExactJson(['message' => 'Đã xóa khóa học.']);

        $this->assertTrue(Course::withTrashed()->find($course->id)->trashed());
        $this->actingAs($this->admin, 'web')->getJson("/api/admin/courses/{$course->id}")->assertNotFound();
    }

    public function test_delete_is_refused_when_course_has_enrollments(): void
    {
        $course = Course::factory()->published()->create();
        Enrollment::factory()->for($course)->create();

        $this->actingAs($this->admin, 'web')->deleteJson("/api/admin/courses/{$course->id}")
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Khóa học đã có sinh viên đăng ký nên không thể xóa.', 'code' => 'course_has_enrollments']);

        $this->assertFalse($course->fresh()->trashed());
    }

    public function test_there_is_no_restore_or_history_mutation_api(): void
    {
        $course = Course::factory()->create();
        $course->delete();
        $as = $this->actingAs($this->admin, 'web');

        $as->postJson("/api/admin/courses/{$course->id}/restore")->assertNotFound();
        $as->deleteJson("/api/admin/courses/{$course->id}/status-histories")->assertMethodNotAllowed();
        $as->putJson("/api/admin/courses/{$course->id}/status-histories")->assertMethodNotAllowed();
    }
}
