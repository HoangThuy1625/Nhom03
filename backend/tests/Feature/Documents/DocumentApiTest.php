<?php

namespace Tests\Feature\Documents;

use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class DocumentApiTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/documents',
        ]);
        $this->student = User::factory()->create(['email' => 'an@example.com']);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    /**
     * Tạo file thật (để finfo nhận diện nội dung) với tên gốc tùy chọn.
     */
    private function realUpload(string $kind, string $originalName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'doc');
        $this->tempFiles[] = $path;
        $contentTypes = '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="xml" ContentType="application/xml"/></Types>';

        match ($kind) {
            'pdf' => file_put_contents($path, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n"),
            'txt' => file_put_contents($path, "Ghi chú môn Cơ sở dữ liệu\nChuẩn hóa 3NF\n"),
            'txt-bom' => file_put_contents($path, "\xEF\xBB\xBFGhi chú có BOM UTF-8\n"),
            'txt-c' => file_put_contents($path, "#include <stdio.h>\nint main() { printf(\"hello\"); return 0; }\n"),
            'txt-python' => file_put_contents($path, "#!/usr/bin/env python3\nimport os\nprint(os.getcwd())\n"),
            'txt-csv' => file_put_contents($path, "mssv,ho_ten,diem\n001,An,8.5\n002,Binh,9\n"),
            'txt-html' => file_put_contents($path, "<html><body><h1>Ghi chu</h1></body></html>\n"),
            'txt-utf16' => file_put_contents($path, "\xFF\xFE".mb_convert_encoding('Ghi chú UTF-16', 'UTF-16LE', 'UTF-8')),
            'exe' => file_put_contents($path, "MZ\x90\x00 day khong phai tai lieu"),
            'binary' => file_put_contents($path, "\x00\x01\x02\x03\xFF\xFE\x00\x10".random_bytes(256)),
            'docx', 'pptx' => (function () use ($path, $kind, $contentTypes) {
                $zip = new ZipArchive;
                $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
                $zip->addFromString('[Content_Types].xml', $contentTypes);
                $zip->addFromString($kind === 'docx' ? 'word/document.xml' : 'ppt/presentation.xml', '<root/>');
                $zip->close();
            })(),
        };

        return new UploadedFile($path, $originalName, null, null, true);
    }

    private function createDocumentFor(User $user, array $attributes = []): Document
    {
        $path = Document::storageDirectoryFor($user->id).'/'.uniqid().'.pdf';
        Storage::disk(Document::STORAGE_DISK)->put($path, '%PDF-1.4');

        return $user->documents()->create(array_merge([
            'title' => 'Giáo trình',
            'subject' => 'Cơ sở dữ liệu',
            'file_path' => $path,
            'original_name' => 'giao-trinh.pdf',
            'mime_type' => Document::ALLOWED_TYPES['pdf'],
            'file_size' => 8,
        ], $attributes));
    }

    // ---------- Chưa đăng nhập ----------

    public function test_guest_cannot_use_any_document_endpoint(): void
    {
        $this->getJson('/api/documents')->assertUnauthorized();
        $this->postJson('/api/documents', [])->assertUnauthorized();
        $this->getJson('/api/documents/1')->assertUnauthorized();
        $this->deleteJson('/api/documents/1')->assertUnauthorized();
    }

    // ---------- Danh sách ----------

    public function test_empty_list(): void
    {
        $this->actingAs($this->student, 'web')
            ->getJson('/api/documents')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.subjects', []);
    }

    public function test_list_only_contains_own_documents_newest_first_without_file_path(): void
    {
        $other = User::factory()->create();
        $this->createDocumentFor($other, ['title' => 'Của người khác', 'subject' => 'Bí mật']);
        $older = $this->createDocumentFor($this->student, ['title' => 'Cũ', 'created_at' => now()->subDay()]);
        $newer = $this->createDocumentFor($this->student, ['title' => 'Mới', 'subject' => 'Toán rời rạc']);

        $response = $this->actingAs($this->student, 'web')->getJson('/api/documents')->assertOk();

        $response->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.1.id', $older->id)
            ->assertJsonPath('meta.subjects', ['Cơ sở dữ liệu', 'Toán rời rạc'])
            ->assertJsonMissingPath('data.0.file_path')
            ->assertJsonMissingPath('data.0.content')
            ->assertJsonMissingPath('data.0.user_id');
        $this->assertStringNotContainsString('Của người khác', $response->getContent());
        $this->assertStringNotContainsString('documents/', $response->getContent());
    }

    public function test_search_filter_and_pagination(): void
    {
        $this->createDocumentFor($this->student, ['title' => 'Chuẩn hóa dữ liệu', 'subject' => 'Cơ sở dữ liệu']);
        $this->createDocumentFor($this->student, ['title' => 'Đồ thị', 'subject' => 'Toán rời rạc']);
        $this->createDocumentFor($this->student, [
            'title' => 'Slide tuần 1', 'subject' => 'Toán rời rạc',
            'original_name' => 'tuan1.pptx', 'mime_type' => Document::ALLOWED_TYPES['pptx'],
        ]);

        $as = $this->actingAs($this->student, 'web');
        $as->getJson('/api/documents?q=chuẩn')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.title', 'Chuẩn hóa dữ liệu');
        $as->getJson('/api/documents?q=tuan1')->assertJsonPath('meta.total', 1);
        $as->getJson('/api/documents?q=%25')->assertJsonPath('meta.total', 0);
        $as->getJson('/api/documents?subject='.urlencode('Toán rời rạc'))->assertJsonPath('meta.total', 2);
        $as->getJson('/api/documents?type=pptx')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.file_type', 'pptx');
        $as->getJson('/api/documents?per_page=2&page=2')->assertJsonPath('meta.total', 3)->assertJsonCount(1, 'data');
        $as->getJson('/api/documents?type=exe')->assertUnprocessable()->assertJsonPath('errors.type.0', 'Loại tệp không hợp lệ.');
    }

    // ---------- Upload ----------

    public static function validFileProvider(): array
    {
        return [
            'PDF' => ['pdf', 'Giao trinh.pdf'],
            'DOCX' => ['docx', 'Bai tap.docx'],
            'PPTX' => ['pptx', 'Slide.PPTX'],
            'TXT' => ['txt', 'ghi-chu.txt'],
        ];
    }

    #[DataProvider('validFileProvider')]
    public function test_student_can_upload_allowed_file(string $kind, string $originalName): void
    {
        $file = $this->realUpload($kind, $originalName);
        $size = $file->getSize();

        $response = $this->actingAs($this->student, 'web')->post('/api/documents', [
            'file' => $file,
            'subject' => 'Cơ sở dữ liệu',
            'user_id' => 999, // phải bị bỏ qua
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.title', pathinfo($originalName, PATHINFO_FILENAME))
            ->assertJsonPath('data.subject', 'Cơ sở dữ liệu')
            ->assertJsonPath('data.original_name', $originalName)
            ->assertJsonPath('data.file_type', $kind)
            ->assertJsonPath('data.mime_type', Document::ALLOWED_TYPES[$kind])
            ->assertJsonPath('data.file_size', $size)
            ->assertJsonPath('data.has_summary', false)
            ->assertJsonMissingPath('data.file_path');

        $document = Document::sole();
        $this->assertSame($this->student->id, $document->user_id);
        $this->assertStringStartsWith("documents/{$this->student->id}/", $document->file_path);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}\.'.$kind.'$/', basename($document->file_path));
        $this->assertStringNotContainsString(pathinfo($originalName, PATHINFO_FILENAME), $document->file_path);
        Storage::disk(Document::STORAGE_DISK)->assertExists($document->file_path);
    }

    public function test_custom_title_is_used(): void
    {
        $this->actingAs($this->student, 'web')->post('/api/documents', [
            'file' => $this->realUpload('pdf', 'a.pdf'),
            'title' => 'Chương 3 – Chuẩn hóa',
            'subject' => 'Cơ sở dữ liệu',
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.title', 'Chương 3 – Chuẩn hóa');
    }

    public static function textFileProvider(): array
    {
        return [
            'văn bản tiếng Việt' => ['txt'],
            'có BOM UTF-8' => ['txt-bom'],
            'code C (text/x-c)' => ['txt-c'],
            'code Python' => ['txt-python'],
            'CSV (text/csv)' => ['txt-csv'],
            'HTML (text/html)' => ['txt-html'],
            'UTF-16 có BOM' => ['txt-utf16'],
        ];
    }

    #[DataProvider('textFileProvider')]
    public function test_text_files_with_various_content_are_accepted(string $kind): void
    {
        $this->actingAs($this->student, 'web')
            ->post('/api/documents', [
                'file' => $this->realUpload($kind, "ghi-chu-{$kind}.txt"),
                'subject' => 'Lập trình',
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.file_type', 'txt')
            ->assertJsonPath('data.mime_type', 'text/plain');

        $document = Document::sole();
        $this->assertStringStartsWith("documents/{$this->student->id}/", $document->file_path);
        $this->assertStringEndsWith('.txt', $document->file_path);
        Storage::disk(Document::STORAGE_DISK)->assertExists($document->file_path);
    }

    public static function invalidFileProvider(): array
    {
        return [
            'EXE' => ['exe', 'virus.exe'],
            'DOC cũ' => ['pdf', 'bai-cu.doc'],
            'PPT cũ' => ['pdf', 'slide.ppt'],
            'MP3' => ['txt', 'bai-giang.mp3'],
            'M4A' => ['txt', 'ghi-am.m4a'],
            'exe đổi tên .pdf' => ['exe', 'gia-mao.pdf'],
            'exe đổi tên .txt' => ['exe', 'gia-mao.txt'],
            'nhị phân đổi tên .txt' => ['binary', 'du-lieu.txt'],
            'nội dung PDF đặt tên .txt' => ['pdf', 'nham-loai.txt'],
            'văn bản đặt tên .pdf' => ['txt', 'khong-phai-pdf.pdf'],
            'ZIP đổi tên .docx' => ['zip', 'nen.docx'],
            'DOCX đặt tên .pptx' => ['docx', 'nham.pptx'],
        ];
    }

    #[DataProvider('invalidFileProvider')]
    public function test_invalid_files_are_rejected(string $kind, string $originalName): void
    {
        $file = $kind === 'zip'
            ? (function () use ($originalName) {
                $path = tempnam(sys_get_temp_dir(), 'zip');
                $this->tempFiles[] = $path;
                $zip = new ZipArchive;
                $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
                $zip->addFromString('x.txt', 'x');
                $zip->close();

                return new UploadedFile($path, $originalName, null, null, true);
            })()
            : $this->realUpload($kind, $originalName);

        $this->actingAs($this->student, 'web')
            ->post('/api/documents', ['file' => $file, 'subject' => 'Cơ sở dữ liệu'], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);

        $this->assertSame(0, Document::count());
        $this->assertSame([], Storage::disk(Document::STORAGE_DISK)->allFiles());
    }

    public function test_file_over_20mb_is_rejected_and_20mb_is_accepted(): void
    {
        $as = $this->actingAs($this->student, 'web');

        $as->post('/api/documents', [
            'file' => UploadedFile::fake()->create('lon.pdf', Document::MAX_FILE_SIZE_KB + 1, 'application/pdf'),
            'subject' => 'Cơ sở dữ liệu',
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'Tệp không được vượt quá 20 MB.');

        $as->post('/api/documents', [
            'file' => UploadedFile::fake()->create('vua.pdf', Document::MAX_FILE_SIZE_KB, 'application/pdf'),
            'subject' => 'Cơ sở dữ liệu',
        ], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_required_fields(): void
    {
        $this->actingAs($this->student, 'web')
            ->post('/api/documents', [], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'Vui lòng chọn tệp tài liệu.')
            ->assertJsonPath('errors.subject.0', 'Vui lòng nhập môn học.');
    }

    public function test_file_is_removed_when_saving_metadata_fails(): void
    {
        Document::creating(fn () => throw new RuntimeException('Mô phỏng lỗi database'));

        $this->actingAs($this->student, 'web')
            ->post('/api/documents', [
                'file' => $this->realUpload('pdf', 'a.pdf'),
                'subject' => 'Cơ sở dữ liệu',
            ], ['Accept' => 'application/json'])
            ->assertStatus(500)
            ->assertExactJson(['message' => 'Không thể lưu thông tin tài liệu. Vui lòng thử lại.']);

        $this->assertSame(0, Document::count());
        $this->assertSame([], Storage::disk(Document::STORAGE_DISK)->allFiles(), 'Không được để lại file mồ côi');
    }

    // ---------- Chi tiết ----------

    public function test_student_can_view_own_document(): void
    {
        $document = $this->createDocumentFor($this->student);

        $this->actingAs($this->student, 'web')
            ->getJson("/api/documents/{$document->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $document->id)
            ->assertJsonPath('data.file_type', 'pdf')
            ->assertJsonMissingPath('data.file_path');
    }

    public function test_cannot_view_other_students_document_or_missing_document(): void
    {
        $othersDocument = $this->createDocumentFor(User::factory()->create());

        $as = $this->actingAs($this->student, 'web');
        $as->getJson("/api/documents/{$othersDocument->id}")
            ->assertNotFound()
            ->assertJsonPath('message', 'Không tìm thấy tài liệu.');
        $as->getJson('/api/documents/999999')->assertNotFound();
        $as->getJson('/api/documents/abc')->assertNotFound();
    }

    public static function outOfRangeIdProvider(): array
    {
        return [
            'vượt PHP_INT_MAX (20 chữ số)' => ['99999999999999999999'],
            'PHP_INT_MAX + 1' => ['9223372036854775808'],
            'vượt bigint unsigned' => ['18446744073709551616'],
            'số 0' => ['0'],
            'toàn số 0' => ['0000'],
        ];
    }

    #[DataProvider('outOfRangeIdProvider')]
    public function test_out_of_range_ids_return_404_without_internal_details(string $id): void
    {
        // Như production (APP_DEBUG=false). Khi APP_DEBUG=true, Laravel tự kèm trace vào MỌI lỗi, kể cả 404.
        config(['app.debug' => false]);
        $document = $this->createDocumentFor($this->student);
        $as = $this->actingAs($this->student, 'web');

        foreach (['getJson', 'deleteJson'] as $method) {
            $as->{$method}("/api/documents/{$id}")
                ->assertNotFound()
                ->assertExactJson(['message' => 'Không tìm thấy tài liệu.']);
        }

        $this->assertModelExists($document);
        Storage::disk(Document::STORAGE_DISK)->assertExists($document->file_path);
    }

    public function test_valid_id_with_leading_zeros_still_resolves(): void
    {
        $document = $this->createDocumentFor($this->student);

        $this->actingAs($this->student, 'web')
            ->getJson('/api/documents/000'.$document->id)
            ->assertOk()
            ->assertJsonPath('data.id', $document->id);
    }

    public function test_out_of_range_id_cannot_reach_other_students_document(): void
    {
        $othersDocument = $this->createDocumentFor(User::factory()->create());

        $as = $this->actingAs($this->student, 'web');
        $as->getJson('/api/documents/000'.$othersDocument->id)->assertNotFound();
        $as->deleteJson('/api/documents/000'.$othersDocument->id)->assertNotFound();
        $as->deleteJson('/api/documents/99999999999999999999')->assertNotFound();

        $this->assertModelExists($othersDocument);
        Storage::disk(Document::STORAGE_DISK)->assertExists($othersDocument->file_path);
    }

    // ---------- Xóa ----------

    public function test_student_can_delete_own_document_and_its_file(): void
    {
        $document = $this->createDocumentFor($this->student);
        $keep = $this->createDocumentFor($this->student, ['title' => 'Giữ lại']);

        $this->actingAs($this->student, 'web')
            ->deleteJson("/api/documents/{$document->id}")
            ->assertOk()
            ->assertExactJson(['message' => 'Đã xóa tài liệu.']);

        $this->assertModelMissing($document);
        Storage::disk(Document::STORAGE_DISK)->assertMissing($document->file_path);
        $this->assertModelExists($keep);
        Storage::disk(Document::STORAGE_DISK)->assertExists($keep->file_path);
    }

    public function test_cannot_delete_other_students_document(): void
    {
        $othersDocument = $this->createDocumentFor(User::factory()->create());

        $this->actingAs($this->student, 'web')
            ->deleteJson("/api/documents/{$othersDocument->id}")
            ->assertNotFound();

        $this->assertModelExists($othersDocument);
        Storage::disk(Document::STORAGE_DISK)->assertExists($othersDocument->file_path);
    }

    public function test_delete_missing_document_returns_404(): void
    {
        $this->actingAs($this->student, 'web')->deleteJson('/api/documents/999999')->assertNotFound();
    }

    public function test_file_outside_owner_directory_is_never_deleted(): void
    {
        $foreignPath = 'documents/999/khong-thuoc-ve-ban.pdf';
        Storage::disk(Document::STORAGE_DISK)->put($foreignPath, '%PDF-1.4');
        $document = $this->createDocumentFor($this->student);
        $document->forceFill(['file_path' => $foreignPath])->save();

        $this->actingAs($this->student, 'web')->deleteJson("/api/documents/{$document->id}")->assertOk();

        $this->assertModelMissing($document);
        Storage::disk(Document::STORAGE_DISK)->assertExists($foreignPath);
    }
}
