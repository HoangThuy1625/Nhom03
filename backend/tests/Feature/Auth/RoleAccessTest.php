<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phân quyền student/admin: vai trò đọc từ database, kiểm tra ở backend (middleware role).
 */
class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Matkhau123';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/login',
        ]);
    }

    public function test_student_logs_in_and_receives_student_role(): void
    {
        User::factory()->create(['email' => 'sv@example.com', 'password' => self::PASSWORD]);

        $this->postJson('/api/auth/login', ['email' => 'sv@example.com', 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.role', 'student');

        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.role', 'student');
    }

    public function test_admin_logs_in_and_receives_admin_role(): void
    {
        User::factory()->admin()->create(['email' => 'admin@example.com', 'password' => self::PASSWORD]);

        $this->postJson('/api/auth/login', ['email' => 'admin@example.com', 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.role', 'admin');

        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.role', 'admin')
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.remember_token');
    }

    public function test_admin_can_access_admin_api(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'web')
            ->getJson('/api/admin/access')
            ->assertOk()
            ->assertExactJson(['data' => ['role' => 'admin']]);
    }

    public function test_student_cannot_access_admin_api(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student, 'web')
            ->getJson('/api/admin/access')
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_role_sent_by_client_is_ignored(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student, 'web')
            ->withHeaders(['X-Role' => 'admin'])
            ->getJson('/api/admin/access?role=admin')
            ->assertForbidden();
    }

    public function test_guest_cannot_access_protected_apis(): void
    {
        $this->getJson('/api/admin/access')->assertUnauthorized();
        $this->getJson('/api/documents')->assertUnauthorized();
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_admin_cannot_use_student_document_api(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'web')->getJson('/api/documents')->assertForbidden();
        $this->actingAs($admin, 'web')->postJson('/api/documents/1/extract')->assertForbidden();
    }

    public function test_public_registration_cannot_create_admin(): void
    {
        $this->postJson('/api/auth/register', [
            'full_name' => 'Người Thử',
            'email' => 'thu@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'terms_accepted' => true,
            'role' => 'admin',
        ])
            ->assertCreated()
            ->assertJsonPath('data.role', 'student');

        $this->assertSame('student', User::firstWhere('email', 'thu@example.com')->role);
        $this->getJson('/api/admin/access')->assertForbidden();
    }
}
