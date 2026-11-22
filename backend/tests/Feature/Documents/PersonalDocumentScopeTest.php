<?php

namespace Tests\Feature\Documents;

use App\Enums\DocumentScope;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * P0.2b-1 – API tài liệu cá nhân chỉ làm việc với tài liệu scope = personal, chưa xóa mềm, của chính sinh viên;
 * quy tắc xóa F5.
 */
class PersonalDocumentScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/documents',
        ]);
        $this->student = User::factory()->create(['email' => 'binh@example.com']);
    }

    /**
     * Tài liệu có file thật trên disk giả lập.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function documentWithFile(User $owner, array $attributes = [], bool $courseMaterial = false): Document
    {
        $factory = Document::factory()->for($owner);
        if ($courseMaterial) {
            $factory = $factory->courseMaterial()->state(['user_id' => $owner->id]);
        }
        $document = $factory->create($attributes);
        Storage::disk(Document::STORAGE_DISK)->put($document->file_path, '%PDF-1.4');

        return $document;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function personalEndpoints(): array
    {
        return [
            'xem chi tiết' => ['getJson', '/api/documents/%d'],
            'xem nội dung' => ['getJson', '/api/documents/%d/content'],
            'trích xuất' => ['postJson', '/api/documents/%d/extract'],
            'xóa' => ['deleteJson', '/api/documents/%d'],
        ];
    }

    public function test_index_and_subjects_only_include_own_personal_documents(): void
    {
        $personal = $this->documentWithFile($this->student, ['subject' => 'Toán rời rạc']);
        // Trường hợp xấu nhất: học liệu khóa học có user_id trùng sinh viên vẫn không được lộ
        $this->documentWithFile($this->student, ['subject' => 'Môn của khóa học'], courseMaterial: true);
        $this->documentWithFile($this->student, ['subject' => 'Môn đã xóa'])->delete();
        $this->documentWithFile(User::factory()->create(), ['subject' => 'Môn của người khác']);
        CourseDocument::factory()->create();

        $response = $this->actingAs($this->student, 'web')->getJson('/api/documents')->assertOk();

        $this->assertSame([$personal->id], array_column($response->json('data'), 'id'));
        $this->assertSame(['Toán rời rạc'], $response->json('meta.subjects'));
        $this->assertSame(1, $response->json('meta.total'));
        $this->assertStringNotContainsString('file_path', $response->getContent());
        $this->assertStringNotContainsString('course-materials', $response->getContent());
    }

    #[DataProvider('personalEndpoints')]
    public function test_course_material_owned_by_student_is_not_reachable(string $method, string $uri): void
    {
        $material = $this->documentWithFile($this->student, [], courseMaterial: true);

        $this->actingAs($this->student, 'web')->{$method}(sprintf($uri, $material->id))->assertNotFound();

        $this->assertModelExists($material);
        $this->assertFalse($material->fresh()->trashed());
        Storage::disk(Document::STORAGE_DISK)->assertExists($material->file_path);
    }

    #[DataProvider('personalEndpoints')]
    public function test_admin_course_material_cannot_be_reached_by_guessing_its_id(string $method, string $uri): void
    {
        $courseDocument = CourseDocument::factory()->for(Course::factory()->published())->create();
        $material = $courseDocument->document;
        Storage::disk(Document::STORAGE_DISK)->put($material->file_path, '%PDF-1.4');

        $this->actingAs($this->student, 'web')->{$method}(sprintf($uri, $material->id))->assertNotFound();

        $this->assertFalse($material->fresh()->trashed());
        Storage::disk(Document::STORAGE_DISK)->assertExists($material->file_path);
    }

    #[DataProvider('personalEndpoints')]
    public function test_soft_deleted_document_is_not_reachable(string $method, string $uri): void
    {
        $document = $this->documentWithFile($this->student);
        $document->delete();

        $this->actingAs($this->student, 'web')->{$method}(sprintf($uri, $document->id))->assertNotFound();

        $this->assertTrue(Document::withTrashed()->find($document->id)->trashed());
        Storage::disk(Document::STORAGE_DISK)->assertExists($document->file_path);
    }

    #[DataProvider('personalEndpoints')]
    public function test_other_students_document_still_returns_404(string $method, string $uri): void
    {
        $others = $this->documentWithFile(User::factory()->create());

        $this->actingAs($this->student, 'web')->{$method}(sprintf($uri, $others->id))->assertNotFound();

        $this->assertModelExists($others);
        Storage::disk(Document::STORAGE_DISK)->assertExists($others->file_path);
    }

    // ---------- Xóa theo F5 ----------

    public function test_deleting_document_without_quiz_removes_record_and_file(): void
    {
        $document = $this->documentWithFile($this->student);

        $this->actingAs($this->student, 'web')
            ->deleteJson("/api/documents/{$document->id}")
            ->assertOk()
            ->assertExactJson(['message' => 'Đã xóa tài liệu.']);

        $this->assertNull(Document::withTrashed()->find($document->id), 'Xóa hẳn bản ghi, không xóa mềm');
        Storage::disk(Document::STORAGE_DISK)->assertMissing($document->file_path);
    }

    public function test_deleting_document_with_quiz_soft_deletes_and_keeps_file(): void
    {
        $document = $this->documentWithFile($this->student);
        $quiz = Quiz::factory()->for($document)->create();

        $this->actingAs($this->student, 'web')
            ->deleteJson("/api/documents/{$document->id}")
            ->assertOk()
            ->assertExactJson(['message' => 'Đã xóa tài liệu.']);

        $trashed = Document::withTrashed()->find($document->id);
        $this->assertNotNull($trashed);
        $this->assertTrue($trashed->trashed());
        $this->assertSame(DocumentScope::Personal, $trashed->scope);
        Storage::disk(Document::STORAGE_DISK)->assertExists($document->file_path);
        $this->assertModelExists($quiz);
        $this->assertTrue($quiz->fresh()->document->is($trashed), 'Quiz vẫn trỏ tới tài liệu');

        // Với sinh viên, tài liệu đã biến mất
        $as = $this->actingAs($this->student, 'web');
        $as->getJson("/api/documents/{$document->id}")->assertNotFound();
        $this->assertSame([], $as->getJson('/api/documents')->json('data'));
        $as->deleteJson("/api/documents/{$document->id}")->assertNotFound();
    }

    public function test_deleting_document_referenced_only_by_soft_deleted_quiz_still_keeps_record_and_file(): void
    {
        $document = $this->documentWithFile($this->student);
        Quiz::factory()->for($document)->create()->delete();

        $this->actingAs($this->student, 'web')->deleteJson("/api/documents/{$document->id}")->assertOk();

        $this->assertTrue(Document::withTrashed()->find($document->id)->trashed());
        Storage::disk(Document::STORAGE_DISK)->assertExists($document->file_path);
    }

    // ---------- Thứ tự transaction / xóa file ----------

    public function test_database_failure_inside_transaction_rolls_back_and_keeps_file(): void
    {
        $document = $this->documentWithFile($this->student);
        // Lỗi xảy ra SAU khi lệnh DELETE đã chạy nhưng TRƯỚC khi transaction commit
        Document::forceDeleted(function (): void {
            throw new RuntimeException('Giả lập lỗi database trước khi commit');
        });
        Log::spy();

        $this->actingAs($this->student, 'web')->deleteJson("/api/documents/{$document->id}")->assertServerError();

        $restored = Document::withTrashed()->find($document->id);
        $this->assertNotNull($restored, 'Transaction rollback: bản ghi vẫn còn');
        $this->assertFalse($restored->trashed(), 'Không bị xóa mềm');
        Storage::disk(Document::STORAGE_DISK)->assertExists($document->file_path);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_file_is_deleted_only_after_outermost_transaction_commits(): void
    {
        $document = $this->documentWithFile($this->student);

        DB::transaction(function () use ($document): void {
            $this->actingAs($this->student, 'web')->deleteJson("/api/documents/{$document->id}")->assertOk();

            // Bên trong transaction ngoài: bản ghi đã bị xóa nhưng file phải còn (callback chờ commit ngoài cùng)
            $this->assertNull(Document::withTrashed()->find($document->id));
            Storage::disk(Document::STORAGE_DISK)->assertExists($document->file_path);
        });

        Storage::disk(Document::STORAGE_DISK)->assertMissing($document->file_path);
    }

    public function test_outer_transaction_rollback_keeps_record_and_file(): void
    {
        $document = $this->documentWithFile($this->student);

        try {
            DB::transaction(function () use ($document): void {
                $this->actingAs($this->student, 'web')->deleteJson("/api/documents/{$document->id}")->assertOk();

                throw new RuntimeException('Giả lập lỗi ở transaction bao ngoài');
            });
            $this->fail('Transaction ngoài phải ném lỗi');
        } catch (RuntimeException) {
            // Mong đợi
        }

        $this->assertNotNull(Document::find($document->id), 'Rollback ngoài cùng: bản ghi vẫn còn, chưa xóa mềm');
        Storage::disk(Document::STORAGE_DISK)->assertExists($document->file_path);
    }

    public function test_file_outside_owner_directory_is_logged_with_file_path_key(): void
    {
        $foreignPath = 'documents/999/khong-thuoc-ve-ban.pdf';
        Storage::disk(Document::STORAGE_DISK)->put($foreignPath, '%PDF-1.4');
        $document = $this->documentWithFile($this->student);
        $document->forceFill(['file_path' => $foreignPath])->save();
        Log::spy();

        $this->actingAs($this->student, 'web')->deleteJson("/api/documents/{$document->id}")->assertOk();

        Storage::disk(Document::STORAGE_DISK)->assertExists($foreignPath);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => str_contains($message, 'ngoài thư mục')
                && $context['file_path'] === $foreignPath
                && ! array_key_exists('orphan_file', $context)
                && $context['document_id'] === $document->id
                && $context['user_id'] === $this->student->id
                && $context['disk'] === Document::STORAGE_DISK,
        );
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function fileDeleteFailures(): array
    {
        return ['disk trả false' => [false], 'disk ném exception' => [true]];
    }

    #[DataProvider('fileDeleteFailures')]
    public function test_file_delete_failure_is_logged_with_orphan_path(bool $throws): void
    {
        $document = $this->documentWithFile($this->student);
        $path = $document->file_path;

        $disk = Mockery::mock(Filesystem::class);
        $expectation = $disk->shouldReceive('delete')->once()->with($path);
        $throws ? $expectation->andThrow(new RuntimeException('disk error')) : $expectation->andReturn(false);
        Storage::shouldReceive('disk')->with(Document::STORAGE_DISK)->andReturn($disk);
        Log::spy();

        $this->actingAs($this->student, 'web')->deleteJson("/api/documents/{$document->id}")->assertOk();

        $this->assertNull(Document::withTrashed()->find($document->id));
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => str_contains($message, 'file mồ côi')
                && $context['orphan_file'] === $path
                && $context['document_id'] === $document->id
                && $context['user_id'] === $this->student->id
                && $context['error'] === ($throws ? RuntimeException::class : null)
                && ! str_contains(json_encode($context), 'disk error'),
        );
    }
}
