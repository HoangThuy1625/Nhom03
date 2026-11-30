<?php

namespace Tests\Feature\Student;

use App\Enums\EnrollmentStatus;
use App\Models\Course;
use App\Models\CourseCompletionRequirement;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;
use App\Services\Courses\CourseStructureGuard;
use App\Services\Courses\StudentEnrollmentService;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * P0.2b-5 – khóa học, đăng ký, khóa học của tôi và danh sách quiz cho sinh viên
 * (ERD_DATABASE_STATUS.md mục 4.1, 4.4, 4.6, 7; F14).
 */
class StudentCourseApiTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/courses']);
        $this->student = User::factory()->create();
    }

    /**
     * Đổi người dùng giữa các request: guard sanctum giữ người dùng đã xác thực trước đó.
     */
    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function enroll(Course $course, array $payload = [], ?User $user = null): TestResponse
    {
        return $this->as($user ?? $this->student)->postJson("/api/student/courses/{$course->id}/enroll", $payload);
    }

    /**
     * Khóa học đã công bố có học liệu – điều kiện để đăng ký qua API từ P0.3-2 (cần mốc phạm vi tiến độ).
     */
    private function enrollableCourse(): Course
    {
        $course = Course::factory()->published()->create();
        CourseDocument::factory()->for($course)->create();

        return $course;
    }

    private function unpublish(Course $course): void
    {
        $course->forceFill(['status' => 'draft'])->save();
    }

    private function assertNoPrivateData(TestResponse $response): void
    {
        $body = $response->getContent();
        foreach (['created_by', 'cover_image_path', 'enrollments_count', 'user_id', 'email', 'full_name', 'correct_answer',
            'explanation', 'choices_json', 'file_path', 'ai_model', 'review_status', 'reviewed_by', 'document_id'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    // ---------- F1. Xác thực và vai trò ----------

    /**
     * @return array<string, array{string, string}>
     */
    public static function endpoints(): array
    {
        return [
            'danh mục' => ['getJson', '/api/student/courses'],
            'chi tiết' => ['getJson', '/api/student/courses/{course}'],
            'đăng ký' => ['postJson', '/api/student/courses/{course}/enroll'],
            'khóa học của tôi' => ['getJson', '/api/student/my-courses'],
            'quiz' => ['getJson', '/api/student/courses/{course}/quizzes'],
            'học liệu' => ['getJson', '/api/student/courses/{course}/materials'],
            'chi tiết học liệu' => ['getJson', '/api/student/courses/{course}/materials/1'],
            'nội dung học liệu' => ['getJson', '/api/student/courses/{course}/materials/1/content'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_guest_gets_401_and_admin_gets_403(string $method, string $uri): void
    {
        $course = Course::factory()->published()->create();
        $uri = str_replace('{course}', (string) $course->id, $uri);

        $this->{$method}($uri)->assertUnauthorized();
        $this->as(User::factory()->admin()->create())->{$method}($uri)->assertForbidden();

        $this->assertSame(0, Enrollment::count());
    }

    public function test_student_cannot_change_courses_or_quizzes_through_student_api(): void
    {
        $course = Course::factory()->published()->create();
        Enrollment::factory()->for($this->student)->for($course)->create();
        $as = $this->as($this->student);

        foreach (["/api/student/courses/{$course->id}", "/api/student/courses/{$course->id}/quizzes", "/api/student/courses/{$course->id}/materials"] as $uri) {
            $as->putJson($uri, ['title' => 'x'])->assertStatus(405);
            $as->patchJson($uri, ['title' => 'x'])->assertStatus(405);
            $as->deleteJson($uri)->assertStatus(405);
        }
        $as->postJson("/api/student/courses/{$course->id}/quizzes", ['quiz_id' => 1])->assertStatus(405);
        $as->deleteJson("/api/student/courses/{$course->id}/enroll")->assertStatus(405); // không có API hủy đăng ký
        $this->assertSame(1, Enrollment::count());
    }

    // ---------- F2. Danh mục và chi tiết ----------

    public function test_catalog_lists_only_published_not_deleted_courses_with_pagination(): void
    {
        $published = Course::factory()->published()->create(['title' => 'Cơ sở dữ liệu', 'subject' => 'Tin học', 'published_at' => now()->subDay()]);
        $newer = Course::factory()->published()->create(['title' => 'Lập trình web', 'subject' => 'Tin học', 'published_at' => now()]);
        CourseCompletionRequirement::factory()->for($published)->create(['min_final_score' => 70]);
        Course::factory()->create(['title' => 'Bản nháp']);
        $unpublished = Course::factory()->published()->create(['title' => 'Đã gỡ công bố']);
        $this->unpublish($unpublished);
        Course::factory()->published()->create(['title' => 'Đã xóa'])->delete();
        Enrollment::factory()->for($this->student)->for($published)->create();
        Enrollment::factory()->count(3)->for($newer)->create(); // sinh viên khác

        // Tham số status/created_by từ client bị bỏ qua: vẫn chỉ khóa học published
        $this->as($this->student)->getJson('/api/student/courses?status=draft&created_by=1')->assertOk()->assertJsonPath('meta.total', 2);

        $response = $this->as($this->student)->getJson('/api/student/courses')->assertOk();

        $this->assertSame([$newer->id, $published->id], array_column($response->json('data'), 'id'));
        $response->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.1.completion_requirement.min_final_score', '70.00')
            ->assertJsonPath('data.1.enrollment.status', 'in_progress')
            ->assertJsonPath('data.0.enrollment', null)
            ->assertJsonPath('data.0.is_published', true);
        $this->assertNoPrivateData($response);

        $this->as($this->student)->getJson('/api/student/courses?per_page=1&page=2')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $published->id)->assertJsonPath('meta.last_page', 2);
        $this->as($this->student)->getJson('/api/student/courses?q=web')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $newer->id);
        $this->as($this->student)->getJson('/api/student/courses?per_page=51')->assertUnprocessable()->assertJsonValidationErrors(['per_page']);
    }

    public function test_course_detail_visibility(): void
    {
        $published = Course::factory()->published()->create();
        CourseCompletionRequirement::factory()->for($published)->create();
        $draft = Course::factory()->create();
        $trashed = Course::factory()->published()->create();
        $trashed->delete();
        $unpublishedEnrolled = Course::factory()->published()->create();
        $mine = Enrollment::factory()->for($this->student)->for($unpublishedEnrolled)->create();
        $this->unpublish($unpublishedEnrolled);
        $unpublishedOther = Course::factory()->published()->create();
        Enrollment::factory()->for($unpublishedOther)->create(); // của sinh viên khác
        $this->unpublish($unpublishedOther);

        $this->as($this->student)->getJson("/api/student/courses/{$published->id}")->assertOk()
            ->assertJsonPath('data.id', $published->id)
            ->assertJsonPath('data.completion_requirement.required_learning_material_percent', 80)
            ->assertJsonPath('data.enrollment', null);
        $this->as($this->student)->getJson("/api/student/courses/{$unpublishedEnrolled->id}")->assertOk()
            ->assertJsonPath('data.is_published', false)
            ->assertJsonPath('data.enrollment.id', $mine->id);

        foreach ([$draft->id, $trashed->id, $unpublishedOther->id, 999999, '99999999999999999999'] as $id) {
            $this->as($this->student)->getJson("/api/student/courses/{$id}")->assertNotFound()
                ->assertJsonPath('message', 'Không tìm thấy khóa học.');
        }
        $this->as($this->student)->getJson('/api/student/courses/abc')->assertNotFound();
    }

    // ---------- F3. Đăng ký ----------

    public function test_enroll_creates_enrollment_from_server_side_data_only(): void
    {
        $course = $this->enrollableCourse();
        $other = User::factory()->create();
        $otherCourse = Course::factory()->published()->create();
        $this->freezeTime();

        $response = $this->enroll($course, [
            'user_id' => $other->id,
            'course_id' => $otherCourse->id,
            'status' => 'completed',
            'enrolled_at' => '2000-01-01T00:00:00Z',
            'completed_at' => '2000-01-02T00:00:00Z',
        ])->assertCreated()
            ->assertJsonPath('data.course_id', $course->id)
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.completed_at', null)
            ->assertJsonPath('data.course.id', $course->id);
        $this->assertNoPrivateData($response);

        $enrollment = Enrollment::sole();
        $this->assertSame([$this->student->id, $course->id, EnrollmentStatus::InProgress, null],
            [$enrollment->user_id, $enrollment->course_id, $enrollment->status, $enrollment->completed_at]);
        $this->assertSame(now()->getTimestamp(), $enrollment->enrolled_at->getTimestamp());
    }

    public function test_repeated_enroll_returns_existing_enrollment_with_200_and_changes_nothing(): void
    {
        $course = $this->enrollableCourse();
        $first = $this->enroll($course)->assertCreated()->json('data');
        $completed = Course::factory()->published()->create();
        $done = Enrollment::factory()->completed()->for($this->student)->for($completed)
            ->create(['enrolled_at' => Carbon::parse('2026-01-01 08:00:00')]);
        $doneBefore = $done->fresh()->toArray();
        $this->travel(5)->minutes();

        $this->enroll($course, ['status' => 'completed'])->assertOk()->assertJsonPath('data', $first);
        $this->enroll($completed)->assertOk()->assertJsonPath('data.id', $done->id)->assertJsonPath('data.status', 'completed');

        $this->assertSame(2, Enrollment::count(), 'Không tạo enrollment thứ hai');
        $this->assertSame($doneBefore, $done->fresh()->toArray(), 'Không reset trạng thái/thời gian');
    }

    public function test_enrolled_student_keeps_enrollment_after_unpublish_and_new_students_cannot_enroll(): void
    {
        $course = $this->enrollableCourse();
        $enrollment = $this->enroll($course)->assertCreated()->json('data');
        $this->unpublish($course);
        $newcomer = User::factory()->create();

        $this->enroll($course)->assertOk()->assertJsonPath('data.id', $enrollment['id']);
        $this->enroll($course, user: $newcomer)->assertNotFound()->assertJsonPath('message', 'Không tìm thấy khóa học.');

        $this->assertSame(1, Enrollment::count());
        $this->assertSame(0, Enrollment::query()->where('user_id', $newcomer->id)->count());
    }

    public function test_cannot_enroll_in_draft_deleted_or_missing_course(): void
    {
        $draft = Course::factory()->create();
        $trashed = Course::factory()->published()->create();
        $trashed->delete();

        foreach ([$draft->id, $trashed->id, 999999] as $id) {
            $this->as($this->student)->postJson("/api/student/courses/{$id}/enroll")->assertNotFound();
        }
        $this->assertSame(0, Enrollment::count());
    }

    public function test_enroll_rechecks_published_inside_the_locked_transaction(): void
    {
        // Mô phỏng: controller đã kiểm quyền khi khóa học còn published, admin gỡ công bố trước khi service khóa dòng
        $course = Course::factory()->published()->create();
        $authorizedSnapshot = $course->fresh();
        $this->unpublish($course);

        try {
            app(StudentEnrollmentService::class)->enroll($this->student, $authorizedSnapshot);
            $this->fail('Phải từ chối đăng ký khóa học đã gỡ công bố');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertSame(0, Enrollment::count());
    }

    public function test_unique_constraint_blocks_duplicate_enrollment(): void
    {
        // Lớp chặn cuối khi hai request đồng thời (mục 4.6). Nhánh "bắt lỗi UNIQUE → đọc lại" cần hai kết nối MySQL thật
        // (SQLite :memory: trong transaction của RefreshDatabase không mô phỏng được) – kiểm chứng ở F8.
        $course = $this->enrollableCourse();
        $this->enroll($course)->assertCreated();

        $this->expectException(UniqueConstraintViolationException::class);
        Enrollment::factory()->for($this->student)->for($course)->create();
    }

    // ---------- P0.3-2: mốc phạm vi tiến độ (progress_scope_link_id, ERD mục 4.3.2) ----------

    public function test_enroll_assigns_progress_scope_to_highest_link_id_including_retired_links(): void
    {
        $course = Course::factory()->published()->create();
        $first = CourseDocument::factory()->for($course)->create();
        $retiredLast = CourseDocument::factory()->for($course)->retired()->create(); // mọi liên kết, kể cả đã ngừng sử dụng
        CourseDocument::factory()->for(Course::factory()->published()->create())->create(); // khóa học khác, id lớn hơn

        $this->enroll($course, ['progress_scope_link_id' => $first->id])->assertCreated()
            ->assertJsonMissingPath('data.progress_scope_link_id'); // không nhận từ client, không trả ra

        $this->assertSame($retiredLast->id, Enrollment::sole()->progress_scope_link_id);
    }

    public function test_materials_added_after_enrollment_do_not_change_the_scope(): void
    {
        $course = $this->enrollableCourse();
        $this->enroll($course)->assertCreated();
        $scope = Enrollment::sole()->progress_scope_link_id;

        $later = CourseDocument::factory()->for($course)->create();
        $this->enroll($course)->assertOk(); // đăng ký lại (idempotent) không đổi mốc
        $newcomer = User::factory()->create();
        $this->enroll($course, user: $newcomer)->assertCreated();

        $this->assertSame($scope, Enrollment::query()->where('user_id', $this->student->id)->value('progress_scope_link_id'));
        $this->assertSame($later->id, Enrollment::query()->where('user_id', $newcomer->id)->value('progress_scope_link_id'));
        $this->assertGreaterThan($scope, $later->id);
    }

    public function test_enroll_refuses_course_without_any_material_and_creates_nothing(): void
    {
        $course = Course::factory()->published()->create();

        $this->enroll($course)->assertStatus(409)
            ->assertJsonPath('code', 'course_no_materials')
            ->assertJsonPath('message', 'Khóa học chưa có học liệu nên chưa thể đăng ký.');
        $this->assertSame(0, Enrollment::count());
    }

    public function test_concurrent_enroll_committed_before_the_lock_is_returned_with_its_own_scope(): void
    {
        // Mô phỏng request song song: trong lúc request này chờ khóa courses, request kia đã tạo enrollment (mốc = L1) và
        // admin vừa thêm học liệu L2. Sau khi khóa, service đọc lại thấy enrollment đó → trả 200, KHÔNG tạo bản ghi thứ hai
        // và KHÔNG gán lại mốc theo MAX hiện tại (L2). Nhánh bắt lỗi UNIQUE cần hai kết nối MySQL thật (ghi chú ở test trên).
        $course = Course::factory()->published()->create();
        $l1 = CourseDocument::factory()->for($course)->create();
        $race = (object) ['competitor' => null];
        $this->app->instance(CourseStructureGuard::class, new class($course, $this->student, $l1, $race) extends CourseStructureGuard
        {
            public function __construct(private Course $target, private User $student, private CourseDocument $l1, private object $race) {}

            public function lockCourse(Course $course): Course
            {
                if ($this->race->competitor === null && $course->is($this->target)) {
                    CourseDocument::factory()->for($this->target)->create(); // L2 thêm trong lúc chờ khóa
                    $this->race->competitor = DB::table('enrollments')->insertGetId([
                        'user_id' => $this->student->id, 'course_id' => $this->target->id,
                        'progress_scope_link_id' => $this->l1->id, 'status' => 'in_progress',
                        'enrolled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }

                return parent::lockCourse($course);
            }
        });

        $this->enroll($course)->assertOk()->assertJsonPath('data.id', $race->competitor);
        $this->assertNotNull($race->competitor, 'Request song song phải đã chạy trong lúc chờ khóa');

        $this->assertSame(1, Enrollment::count(), 'Không tạo enrollment thứ hai');
        $this->assertSame($l1->id, Enrollment::sole()->progress_scope_link_id, 'Giữ mốc của enrollment đã có, không dùng MAX hiện tại');
        $this->assertSame(2, CourseDocument::query()->where('course_id', $course->id)->count());
    }

    public function test_scope_cannot_be_mass_assigned_and_no_write_path_can_skip_it(): void
    {
        // Không gán hàng loạt được (Enrollment::$fillable = []): client/code khác không đặt mốc qua fill()/create()
        $this->assertThrows(fn () => new Enrollment(['progress_scope_link_id' => 1]), MassAssignmentException::class);

        // Mọi đường ghi khác service (vd. INSERT trực tiếp) đều bị database chặn khi thiếu mốc (NOT NULL từ migration A)
        $course = $this->enrollableCourse();
        $this->assertThrows(fn () => DB::table('enrollments')->insert([
            'user_id' => $this->student->id, 'course_id' => $course->id, 'status' => 'in_progress', 'enrolled_at' => now(),
        ]), QueryException::class);
        $this->assertSame(0, Enrollment::count());
    }

    public function test_enrollment_factory_reuses_existing_link_and_creates_at_most_one(): void
    {
        $course = Course::factory()->published()->create();
        $a = Enrollment::factory()->for($course)->create();
        $b = Enrollment::factory()->for($course)->create();
        $this->assertSame(1, CourseDocument::query()->where('course_id', $course->id)->count());
        $this->assertSame($a->progress_scope_link_id, $b->progress_scope_link_id);

        $withMaterial = Course::factory()->published()->create();
        $link = CourseDocument::factory()->for($withMaterial)->create();
        $this->assertSame($link->id, Enrollment::factory()->for($withMaterial)->create()->progress_scope_link_id);
        $this->assertSame(1, CourseDocument::query()->where('course_id', $withMaterial->id)->count());
    }

    // ---------- F4. Khóa học của tôi ----------

    public function test_my_courses_lists_only_own_enrollments_including_unpublished_and_is_read_only(): void
    {
        $a = Course::factory()->published()->create();
        $b = Course::factory()->published()->create();
        $notMine = Course::factory()->published()->create();
        $older = Enrollment::factory()->for($this->student)->for($a)->create(['enrolled_at' => now()->subDays(2)]);
        $newer = Enrollment::factory()->for($this->student)->for($b)->create(['enrolled_at' => now()->subDay()]);
        Enrollment::factory()->for($notMine)->create();
        $this->unpublish($b);
        $before = Enrollment::query()->orderBy('id')->get()->toArray();

        $response = $this->as($this->student)->getJson('/api/student/my-courses')->assertOk();

        $this->assertSame([$newer->id, $older->id], array_column($response->json('data'), 'id'));
        $response->assertJsonPath('data.0.course.id', $b->id)->assertJsonPath('data.0.course.is_published', false)
            ->assertJsonPath('meta.total', 2);
        $this->assertNoPrivateData($response);
        $this->assertSame($before, Enrollment::query()->orderBy('id')->get()->toArray(), 'GET không tạo/sửa enrollment');

        $this->as(User::factory()->create())->getJson('/api/student/my-courses')->assertOk()->assertJsonCount(0, 'data');
    }

    // ---------- F6. Quiz ----------

    public function test_enrolled_student_sees_only_approved_course_quizzes_without_answers(): void
    {
        $course = Course::factory()->published()->create();
        $required = Quiz::factory()->approved()->create(['title' => 'Quiz bắt buộc', 'question_count' => 5]);
        Question::factory()->count(5)->for($required)->create();
        CourseQuiz::factory()->for($course)->for($required)->required()->create(['sort_order' => 2]);
        $optional = Quiz::factory()->approved()->create(['title' => 'Quiz ôn tập', 'question_count' => 6]);
        CourseQuiz::factory()->for($course)->for($optional)->create(['sort_order' => 1]);
        CourseQuiz::factory()->for($course)->for(Quiz::factory()->forCourse())->create(); // pending
        CourseQuiz::factory()->for($course)->for(Quiz::factory()->rejected())->create();
        $deleted = Quiz::factory()->approved()->create();
        CourseQuiz::factory()->for($course)->for($deleted)->create();
        $deleted->delete();
        CourseQuiz::factory()->for(Course::factory()->published()->create())->for(Quiz::factory()->approved())->create(); // khóa học khác
        Enrollment::factory()->for($this->student)->for($course)->create();

        $response = $this->as($this->student)->getJson("/api/student/courses/{$course->id}/quizzes")->assertOk();

        $this->assertSame([
            ['id' => $optional->id, 'title' => 'Quiz ôn tập', 'question_count' => 6, 'is_required' => false, 'sort_order' => 1],
            ['id' => $required->id, 'title' => 'Quiz bắt buộc', 'question_count' => 5, 'is_required' => true, 'sort_order' => 2],
        ], $response->json('data'));
        $this->assertNoPrivateData($response);
        $this->assertStringNotContainsString('Lựa chọn A', $response->getContent());
    }

    public function test_quiz_list_requires_own_enrollment(): void
    {
        $course = Course::factory()->published()->create();
        CourseQuiz::factory()->for($course)->for(Quiz::factory()->approved())->create();
        Enrollment::factory()->for($course)->create(); // sinh viên khác

        $this->as($this->student)->getJson("/api/student/courses/{$course->id}/quizzes")->assertNotFound()
            ->assertJsonPath('message', 'Không tìm thấy quiz của khóa học.');
    }
}
