<?php

namespace Tests\Feature\Student;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P0.3-3C – GET /api/student/certificates, GET /api/student/certificates/{id} và tóm tắt `certificate` trong
 * StudentEnrollmentResource. Chỉ SQLite in-memory.
 */
class StudentCertificateApiTest extends TestCase
{
    use RefreshDatabase;

    private const CERTIFICATE_KEYS = [
        'id', 'course_id', 'certificate_code', 'status', 'course_title', 'student_name', 'final_score',
        'learning_material_percent', 'issued_at', 'revoked_at',
    ];

    private const SUMMARY_KEYS = ['id', 'status', 'issued_at', 'revoked_at'];

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/certificates']);
        $this->student = User::factory()->create();
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    /** Chứng chỉ của $user (mặc định sinh viên đang test) cho một khóa học mới, enrollment đã completed. */
    private function certificate(?User $user = null, array $attributes = [], ?Course $course = null): Certificate
    {
        $enrollment = Enrollment::factory()->for($user ?? $this->student)
            ->for($course ?? Course::factory()->published()->create())->completed()->create();

        return Certificate::factory()->create([
            'enrollment_id' => $enrollment->id,
            'user_id' => $enrollment->user_id,
            'course_id' => $enrollment->course_id,
            ...$attributes,
        ]);
    }

    private function revoked(?User $user = null): Certificate
    {
        return $this->certificate($user, ['status' => CertificateStatus::Revoked->value, 'revoked_at' => now()]);
    }

    /** @return list<string> */
    private function captureQueries(callable $callback): array
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $callback();

        return $queries;
    }

    // ---------------------------------------------------------------- route, xác thực, phân quyền

    public function test_routes_are_read_only_and_student_only(): void
    {
        foreach (['student.certificates.index' => 'api/student/certificates', 'student.certificates.show' => 'api/student/certificates/{certificate}'] as $name => $uri) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertSame(['GET', 'HEAD'], $route->methods());
            $this->assertSame($uri, $route->uri());
            $this->assertContains('auth:sanctum', $route->gatherMiddleware());
            $this->assertContains('role:student', $route->gatherMiddleware());
        }
        $this->assertSame('[0-9]+', Route::getRoutes()->getByName('student.certificates.show')->wheres['certificate'] ?? null);

        $certificate = $this->certificate();
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->as($this->student)->json($method, "/api/student/certificates/{$certificate->id}")->assertStatus(405);
        }
    }

    public function test_guest_gets_401_and_admin_gets_403(): void
    {
        $certificate = $this->certificate();

        $this->getJson('/api/student/certificates')->assertUnauthorized();
        $this->getJson("/api/student/certificates/{$certificate->id}")->assertUnauthorized();

        $admin = User::factory()->admin()->create();
        $this->as($admin)->getJson('/api/student/certificates')->assertForbidden()->assertJsonPath('code', 'forbidden');
        $this->as($admin)->getJson("/api/student/certificates/{$certificate->id}")->assertForbidden();
    }

    // ---------------------------------------------------------------- danh sách

    public function test_list_returns_only_own_issued_certificates_newest_first(): void
    {
        $older = $this->certificate(attributes: ['issued_at' => Carbon::parse('2026-11-01 08:00:00')]);
        $newer = $this->certificate(attributes: ['issued_at' => Carbon::parse('2026-11-20 08:00:00')]);
        $this->revoked();
        $this->certificate(User::factory()->create()); // của người khác

        $response = $this->as($this->student)->getJson('/api/student/certificates')->assertOk();

        $this->assertSame([$newer->id, $older->id], array_column($response->json('data'), 'id'));
        foreach ($response->json('data') as $item) {
            $this->assertSame(self::CERTIFICATE_KEYS, array_keys($item));
            $this->assertSame('issued', $item['status']);
        }
        $this->assertNull($response->json('meta')); // không phân trang
    }

    public function test_list_is_empty_without_certificates(): void
    {
        $this->revoked();

        $this->as($this->student)->getJson('/api/student/certificates')->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_list_uses_a_constant_number_of_queries(): void
    {
        $this->certificate();
        $one = count($this->captureQueries(fn () => $this->as($this->student)->getJson('/api/student/certificates')->assertOk()));
        $this->certificate();
        $this->certificate();
        $three = count($this->captureQueries(fn () => $this->as($this->student)->getJson('/api/student/certificates')->assertOk()));

        $this->assertSame($one, $three);
    }

    // ---------------------------------------------------------------- chi tiết

    public function test_show_returns_own_certificate_with_printable_fields_only(): void
    {
        $course = Course::factory()->published()->create(['title' => 'Tên hiện tại']);
        $certificate = $this->certificate(attributes: [
            'student_name_snapshot' => 'Trần Thị Học',
            'course_title_snapshot' => 'Tên lúc cấp',
            'final_score' => '86.67',
            'learning_material_percent' => 100,
        ], course: $course);

        $response = $this->as($this->student)->getJson("/api/student/certificates/{$certificate->id}")->assertOk();

        $this->assertSame(self::CERTIFICATE_KEYS, array_keys($response->json('data')));
        $response->assertJsonPath('data.id', $certificate->id)
            ->assertJsonPath('data.course_id', $course->id)
            ->assertJsonPath('data.certificate_code', $certificate->certificate_code)
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.course_title', 'Tên lúc cấp')
            ->assertJsonPath('data.student_name', 'Trần Thị Học')
            ->assertJsonPath('data.final_score', '86.67')
            ->assertJsonPath('data.learning_material_percent', 100)
            ->assertJsonPath('data.issued_at', $certificate->issued_at->toIso8601String())
            ->assertJsonPath('data.revoked_at', null);
        foreach (['user_id', 'enrollment_id', 'file_path', 'certificate_code_suffix', 'created_at', 'updated_at', 'email'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $response->json('data'));
        }
    }

    public function test_other_students_and_missing_certificates_are_indistinguishable_404(): void
    {
        $foreign = $this->certificate(User::factory()->create());

        $other = $this->as($this->student)->getJson("/api/student/certificates/{$foreign->id}")->assertNotFound();
        $missing = $this->as($this->student)->getJson('/api/student/certificates/999999')->assertNotFound();

        $this->assertSame('Không tìm thấy chứng chỉ.', $other->json('message'));
        // Cùng thông báo và mã lỗi (bỏ qua stack trace khi APP_DEBUG bật trong môi trường test)
        $this->assertSame($other->json('message'), $missing->json('message'));
        $this->assertSame($other->json('code'), $missing->json('code'));
        $this->as($this->student)->getJson('/api/student/certificates/abc')->assertNotFound();
        $this->as($this->student)->getJson('/api/student/certificates/0')->assertNotFound();
    }

    public function test_revoked_certificate_shows_status_without_printable_content(): void
    {
        $certificate = $this->revoked();

        $response = $this->as($this->student)->getJson("/api/student/certificates/{$certificate->id}")->assertOk();

        $response->assertJsonPath('data.status', 'revoked')
            ->assertJsonPath('data.student_name', null)
            ->assertJsonPath('data.final_score', null)
            ->assertJsonPath('data.learning_material_percent', null)
            ->assertJsonPath('data.revoked_at', $certificate->revoked_at->toIso8601String());
    }

    // ---------------------------------------------------------------- tóm tắt trong enrollment

    public function test_enrollment_resources_include_certificate_summary(): void
    {
        $certificate = $this->certificate();
        $courseId = $certificate->course_id;
        $plain = Enrollment::factory()->for($this->student)->for(Course::factory()->published()->create())->create();

        $myCourses = $this->as($this->student)->getJson('/api/student/my-courses')->assertOk();
        $byId = collect($myCourses->json('data'))->keyBy('id');
        $summary = $byId[$certificate->enrollment_id]['certificate'];
        $this->assertSame(self::SUMMARY_KEYS, array_keys($summary));
        $this->assertSame(['id' => $certificate->id, 'status' => 'issued', 'issued_at' => $certificate->issued_at->toIso8601String(), 'revoked_at' => null], $summary);
        $this->assertArrayHasKey('certificate', $byId[$plain->id]);
        $this->assertNull($byId[$plain->id]['certificate']);
        $this->assertSame(['id', 'course_id', 'status', 'enrolled_at', 'completed_at', 'course', 'progress', 'certificate'], array_keys($byId[$plain->id]));

        $this->as($this->student)->getJson("/api/student/courses/{$courseId}")->assertOk()
            ->assertJsonPath('data.enrollment.certificate.id', $certificate->id)
            ->assertJsonPath('data.enrollment.certificate.status', 'issued');
        $catalog = $this->as($this->student)->getJson('/api/student/courses')->assertOk();
        $this->assertSame($certificate->id, collect($catalog->json('data'))->firstWhere('id', $courseId)['enrollment']['certificate']['id']);
        $this->as($this->student)->postJson("/api/student/courses/{$courseId}/enroll")->assertOk()
            ->assertJsonPath('data.certificate.id', $certificate->id);
    }

    public function test_revoked_summary_is_marked_revoked(): void
    {
        $certificate = $this->revoked();

        $this->as($this->student)->getJson("/api/student/courses/{$certificate->course_id}")->assertOk()
            ->assertJsonPath('data.enrollment.certificate.status', 'revoked')
            ->assertJsonPath('data.enrollment.certificate.revoked_at', $certificate->revoked_at->toIso8601String());
    }

    public function test_my_courses_certificate_summary_has_no_n_plus_one(): void
    {
        $this->certificate();
        $one = count($this->captureQueries(fn () => $this->as($this->student)->getJson('/api/student/my-courses')->assertOk()));
        $this->certificate();
        $this->certificate();
        Enrollment::factory()->for($this->student)->for(Course::factory()->published()->create())->create();
        $four = count($this->captureQueries(fn () => $this->as($this->student)->getJson('/api/student/my-courses')->assertOk()));

        $this->assertSame($one, $four);
    }
}
