<?php

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P0.2b-5 – học liệu khóa học cho sinh viên (ERD_DATABASE_STATUS.md mục 4.3.1, 7).
 * Quy tắc: enrollment của chính mình + học liệu scope = course chưa xóa mềm + `retired_at IS NULL OR enrolled_at < retired_at`.
 */
class StudentCourseMaterialApiTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private Carbon $retiredAt;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/courses']);
        $this->student = User::factory()->create();
        $this->course = Course::factory()->published()->create();
        $this->retiredAt = Carbon::parse('2026-11-10 12:00:00');
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function material(?Course $course = null, ?string $content = 'Văn bản học liệu đã trích xuất', array $attributes = []): CourseDocument
    {
        $link = CourseDocument::factory()->for($course ?? $this->course)->create($attributes);
        Storage::disk(Document::STORAGE_DISK)->put($link->document->file_path, 'file gốc');
        if ($content !== null) {
            Document::query()->whereKey($link->document_id)->update(['content' => $content]);
        }

        return $link;
    }

    private function retired(): CourseDocument
    {
        return $this->material(attributes: ['retired_at' => $this->retiredAt, 'retired_by' => User::factory()->admin()->create()->id, 'retired_reason' => 'Lỗi nội dung']);
    }

    private function enrollAt(mixed $at, ?User $user = null, ?Course $course = null): Enrollment
    {
        return Enrollment::factory()->for($user ?? $this->student)->for($course ?? $this->course)->create(['enrolled_at' => $at]);
    }

    private function base(?Course $course = null): string
    {
        return '/api/student/courses/'.($course ?? $this->course)->id.'/materials';
    }

    /**
     * Ba endpoint của một học liệu đều trả 404 với cùng thông báo.
     */
    private function assertMaterialHidden(int|string $documentId, ?Course $course = null): void
    {
        foreach (['', '/content'] as $suffix) {
            $this->as($this->student)->getJson($this->base($course)."/{$documentId}{$suffix}")->assertNotFound()
                ->assertJsonPath('message', 'Không tìm thấy học liệu.');
        }
    }

    private function listedIds(?Course $course = null): array
    {
        return array_column($this->as($this->student)->getJson($this->base($course))->assertOk()->json('data'), 'id');
    }

    private function assertNoPrivateData(TestResponse $response, CourseDocument $link): void
    {
        $body = $response->getContent();
        foreach (['file_path', 'course-materials', basename($link->document->file_path), 'user_id', 'retired_by', 'retired_reason', 'Lỗi nội dung'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    // ---------- Truy cập hợp lệ ----------

    public function test_enrolled_student_lists_reads_and_views_content_of_active_materials(): void
    {
        $second = $this->material(attributes: ['sort_order' => 2]);
        $first = $this->material(content: null, attributes: ['sort_order' => 1]);
        $this->enrollAt(now());

        $list = $this->as($this->student)->getJson($this->base())->assertOk();
        $this->assertSame([$first->document_id, $second->document_id], array_column($list->json('data'), 'id'));
        $list->assertJsonPath('data.0.has_content', false)->assertJsonPath('data.1.has_content', true)
            ->assertJsonPath('data.1.is_retired', false)->assertJsonPath('data.1.file_type', 'pdf');
        $this->assertNoPrivateData($list, $second);

        $detail = $this->as($this->student)->getJson($this->base()."/{$second->document_id}")->assertOk()
            ->assertJsonPath('data.id', $second->document_id)->assertJsonPath('data.title', $second->document->title);
        $this->assertNoPrivateData($detail, $second);

        $content = $this->as($this->student)->getJson($this->base()."/{$second->document_id}/content")->assertOk()
            ->assertJsonPath('data.text', 'Văn bản học liệu đã trích xuất');
        $this->assertNoPrivateData($content, $second);

        $this->as($this->student)->getJson($this->base()."/{$first->document_id}/content")->assertStatus(409)
            ->assertJsonPath('code', 'content_not_ready');
    }

    public function test_enrolled_student_keeps_material_access_after_unpublish(): void
    {
        $link = $this->material();
        $this->enrollAt(now());
        $this->course->forceFill(['status' => 'draft'])->save();

        $this->assertSame([$link->document_id], $this->listedIds());
        $this->as($this->student)->getJson($this->base()."/{$link->document_id}/content")->assertOk();
    }

    // ---------- Từ chối truy cập (404) ----------

    public function test_student_without_own_enrollment_gets_404_everywhere(): void
    {
        $link = $this->material();
        $this->enrollAt(now(), User::factory()->create()); // enrollment của sinh viên khác

        $this->as($this->student)->getJson($this->base())->assertNotFound()->assertJsonPath('message', 'Không tìm thấy học liệu.');
        $this->assertMaterialHidden($link->document_id);
    }

    public function test_out_of_scope_documents_are_hidden(): void
    {
        // Học liệu có trước khi đăng ký (khóa học đã công bố luôn có học liệu – mốc phạm vi tiến độ P0.3-2)
        $visible = $this->material();
        $this->enrollAt(now());
        $otherCourse = Course::factory()->published()->create();
        $foreign = $this->material($otherCourse);
        $this->enrollAt(now(), course: $otherCourse); // kể cả khi đã đăng ký khóa học kia
        $personal = Document::factory()->for($this->student)->create(['content' => 'ghi chú riêng']);
        $deleted = $this->material();
        $deleted->document->delete();
        $detached = $this->material();
        $detached->delete();

        foreach ([$foreign->document_id, $personal->id, $deleted->document_id, $detached->document_id, 999999, '99999999999999999999'] as $id) {
            $this->assertMaterialHidden($id);
        }
        $this->as($this->student)->getJson($this->base().'/abc')->assertNotFound();
        $this->assertSame([$visible->document_id], $this->listedIds());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function retirementCases(): array
    {
        return [
            'đăng ký trước thời điểm ngừng sử dụng' => ['-1 second', true],
            'đăng ký đúng thời điểm ngừng sử dụng' => ['+0 seconds', false],
            'đăng ký sau thời điểm ngừng sử dụng' => ['+1 second', false],
        ];
    }

    #[DataProvider('retirementCases')]
    public function test_retired_material_rule(string $offset, bool $visible): void
    {
        $retired = $this->retired();
        $active = $this->material();
        $this->enrollAt($this->retiredAt->copy()->modify($offset));

        $this->assertSame($visible ? [$retired->document_id, $active->document_id] : [$active->document_id],
            $this->listedIds(), 'Danh sách dùng cùng quy tắc với Policy');

        if ($visible) {
            $this->as($this->student)->getJson($this->base()."/{$retired->document_id}")->assertOk()->assertJsonPath('data.is_retired', true);
            $content = $this->as($this->student)->getJson($this->base()."/{$retired->document_id}/content")->assertOk();
            $this->assertNoPrivateData($content, $retired);
        } else {
            $this->assertMaterialHidden($retired->document_id);
        }
    }

    // ---------- File gốc ----------

    public function test_original_file_is_never_downloadable_or_publicly_reachable(): void
    {
        $link = $this->material();
        $this->enrollAt(now());

        // Không có API tải file gốc cho sinh viên (quyết định F7 của P0.2b)
        $this->as($this->student)->get($this->base()."/{$link->document_id}/download")->assertNotFound();
        // File nằm trên disk private. Route storage/{path} mặc định của Laravel (disk local, 'serve' => true) chỉ phục vụ
        // URL CÓ CHỮ KÝ – ứng dụng không bao giờ tạo URL đó; không chữ ký → 403, không trả nội dung file.
        foreach ([$this->get('/storage/'.$link->document->file_path), $this->as($this->student)->get('/storage/'.$link->document->file_path)] as $response) {
            $response->assertForbidden();
            $this->assertStringNotContainsString('file gốc', (string) $response->getContent());
        }
        $this->get('/'.$link->document->file_path)->assertNotFound();
        $this->assertStringNotContainsString('public', Storage::disk(Document::STORAGE_DISK)->path(''));
    }
}
