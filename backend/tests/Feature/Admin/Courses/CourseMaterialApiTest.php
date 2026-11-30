<?php

namespace Tests\Feature\Admin\Courses;

use App\Enums\DocumentScope;
use App\Enums\MaterialType;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * P0.2b-3 – API quản lý học liệu khóa học của admin (ERD_DATABASE_STATUS.md mục 4.3, 4.3.1, 7; F1, F2, D1).
 * Không chỉ kiểm tra status code: kiểm tra database, file trên disk private, liên kết và dữ liệu không bị lộ.
 */
class CourseMaterialApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/admin']);
        $this->admin = User::factory()->admin()->create();
        $this->course = Course::factory()->for($this->admin, 'creator')->create(['subject' => 'Cơ sở dữ liệu']);
    }

    // ---------- Trợ giúp ----------

    private function url(Course $course, string $suffix = ''): string
    {
        return "/api/admin/courses/{$course->id}/materials{$suffix}";
    }

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    /**
     * File THẬT trên đĩa (để finfo nhận diện nội dung – file giả của UploadedFile::fake() lấy MIME theo tên).
     */
    private function realFile(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'mat');
        $this->tempFiles[] = $path;
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function txt(string $name = 'Bài giảng 1.txt', string $content = "Chương 1: Chuẩn hóa\nDạng chuẩn 3NF\n"): UploadedFile
    {
        return $this->realFile($name, $content);
    }

    /**
     * Đổi người dùng giữa các request trong cùng test: guard sanctum giữ người dùng đã xác thực trước đó.
     */
    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function upload(Course $course, array $payload): TestResponse
    {
        return $this->actingAs($this->admin, 'web')->post($this->url($course), $payload, ['Accept' => 'application/json']);
    }

    /**
     * Học liệu sẵn có (factory) kèm file thật trên disk private.
     */
    private function material(?Course $course = null, array $attributes = []): CourseDocument
    {
        $link = CourseDocument::factory()->for($course ?? $this->course)->create($attributes);
        Storage::disk(Document::STORAGE_DISK)->put($link->document->file_path, 'Nội dung học liệu');

        return $link;
    }

    private function requiredQuizFrom(CourseDocument $link): Quiz
    {
        $quiz = Quiz::factory()->approved(source: $link->document)->create();
        CourseQuiz::factory()->for($link->course)->for($quiz)->required()->create();

        return $quiz;
    }

    private function retire(CourseDocument $link, mixed $reason = 'Nội dung có lỗi'): TestResponse
    {
        return $this->actingAs($this->admin, 'web')->postJson($this->url($link->course, "/{$link->document_id}/retire"), ['reason' => $reason]);
    }

    private function detach(CourseDocument $link): TestResponse
    {
        return $this->actingAs($this->admin, 'web')->deleteJson($this->url($link->course, "/{$link->document_id}"));
    }

    private function assertNoPrivatePath(TestResponse $response, string $path): void
    {
        $body = $response->getContent();
        $this->assertStringNotContainsString('file_path', $body);
        $this->assertStringNotContainsString(basename($path), $body);
        $this->assertStringNotContainsString('course-materials', $body);
        $this->assertStringNotContainsString('user_id', $body);
    }

    // ---------- Tải lên (F1) ----------

    public function test_admin_uploads_material_into_private_course_directory(): void
    {
        $response = $this->upload($this->course, ['file' => $this->txt(), 'title' => 'Chuẩn hóa dữ liệu'])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Chuẩn hóa dữ liệu')
            ->assertJsonPath('data.course_id', $this->course->id)
            ->assertJsonPath('data.subject', 'Cơ sở dữ liệu')
            ->assertJsonPath('data.material_type', 'document')
            ->assertJsonPath('data.original_name', 'Bài giảng 1.txt')
            ->assertJsonPath('data.file_type', 'txt')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.sort_order', 1)
            ->assertJsonPath('data.has_content', false);

        $document = Document::sole();
        $this->assertSame(DocumentScope::Course, $document->scope);
        $this->assertSame(MaterialType::Document, $document->material_type);
        $this->assertSame($this->admin->id, $document->user_id);
        $this->assertSame('Cơ sở dữ liệu', $document->subject);
        $this->assertSame($document->id, $response->json('data.id'));

        // F1: course-materials/{course_id}/{uuid}.{ext}, không dùng tên gốc, trên disk private
        $this->assertMatchesRegularExpression(
            '#^course-materials/'.$this->course->id.'/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.txt$#',
            $document->file_path,
        );
        Storage::disk(Document::STORAGE_DISK)->assertExists($document->file_path);
        $this->assertSame("Chương 1: Chuẩn hóa\nDạng chuẩn 3NF\n", Storage::disk(Document::STORAGE_DISK)->get($document->file_path));
        $this->assertSame('local', Document::STORAGE_DISK);
        $this->assertStringNotContainsString('public', Storage::disk(Document::STORAGE_DISK)->path(''));

        $link = CourseDocument::sole();
        $this->assertSame([$this->course->id, $document->id, null], [$link->course_id, $link->document_id, $link->retired_at]);

        $this->assertNoPrivatePath($response, $document->file_path);
    }

    public function test_upload_ignores_system_fields_sent_by_client(): void
    {
        $other = Course::factory()->create();
        $student = User::factory()->create();

        $this->upload($this->course, [
            'file' => $this->txt(),
            'user_id' => $student->id,
            'scope' => 'personal',
            'material_type' => 'video',
            'course_id' => $other->id,
            'document_id' => 999,
            'file_path' => 'documents/1/hack.txt',
            'subject' => 'Môn khác',
            'retired_at' => now()->toIso8601String(),
            'retired_by' => $this->admin->id,
            'retired_reason' => 'x',
        ])->assertCreated()->assertJsonPath('data.status', 'active');

        $document = Document::sole();
        $this->assertSame([$this->admin->id, DocumentScope::Course, MaterialType::Document, 'Cơ sở dữ liệu'],
            [$document->user_id, $document->scope, $document->material_type, $document->subject]);
        $this->assertStringStartsWith("course-materials/{$this->course->id}/", $document->file_path);
        $link = CourseDocument::sole();
        $this->assertSame($this->course->id, $link->course_id);
        $this->assertNull($link->retired_at);
        $this->assertNull($link->retired_by);
        $this->assertNull($link->retired_reason);
        $this->assertSame(0, $other->courseDocuments()->count());
    }

    public function test_upload_validation_stores_nothing(): void
    {
        $cases = [
            [[], 'file'],
            [['file' => $this->realFile('virus.exe', "MZ\x90\x00")], 'file'],
            [['file' => $this->realFile('gia.pdf', 'khong phai pdf')], 'file'],
            [['file' => $this->realFile('nhi-phan.txt', "MZ\x90\x00 day khong phai van ban")], 'file'],
            [['file' => $this->txt(), 'title' => str_repeat('a', 256)], 'title'],
            [['file' => $this->txt(), 'sort_order' => -1], 'sort_order'],
            [['file' => $this->txt(), 'sort_order' => 'abc'], 'sort_order'],
        ];

        foreach ($cases as [$payload, $field]) {
            $this->upload($this->course, $payload)->assertUnprocessable()->assertJsonValidationErrors([$field]);
        }

        $this->assertSame(0, Document::withTrashed()->count());
        $this->assertSame(0, CourseDocument::count());
        $this->assertSame([], Storage::disk(Document::STORAGE_DISK)->allFiles());
    }

    public function test_upload_into_missing_or_soft_deleted_course_returns_404_and_stores_nothing(): void
    {
        $trashed = Course::factory()->create();
        $trashed->delete();

        foreach ([$trashed->id, 999999] as $id) {
            $this->actingAs($this->admin, 'web')->post("/api/admin/courses/{$id}/materials", ['file' => $this->txt()], ['Accept' => 'application/json'])
                ->assertNotFound()->assertJsonPath('message', 'Không tìm thấy khóa học.');
        }

        $this->assertSame(0, Document::withTrashed()->count());
        $this->assertSame([], Storage::disk(Document::STORAGE_DISK)->allFiles());
    }

    public function test_failed_database_write_rolls_back_and_removes_uploaded_file(): void
    {
        CourseDocument::creating(function (): void {
            throw new RuntimeException('Giả lập lỗi khi ghi liên kết');
        });

        $this->upload($this->course, ['file' => $this->txt()])
            ->assertServerError()->assertExactJson(['message' => 'Không thể lưu học liệu. Vui lòng thử lại.']);

        $this->assertSame(0, Document::withTrashed()->count(), 'Document tạo trong cùng transaction phải bị hoàn tác');
        $this->assertSame(0, CourseDocument::count());
        $this->assertSame([], Storage::disk(Document::STORAGE_DISK)->allFiles(), 'Không để lại file mồ côi');
    }

    public function test_upload_is_allowed_after_enrollment_and_on_published_course(): void
    {
        // Khóa học đã công bố luôn có học liệu trước khi có sinh viên đăng ký (P0.3-2: enrollment cần mốc phạm vi tiến độ)
        $course = Course::factory()->published()->create();
        $existing = $this->material($course);
        Enrollment::factory()->for($course)->create();

        $documentId = $this->upload($course, ['file' => $this->txt()])->assertCreated()->json('data.id');
        $this->assertSame(2, $course->courseDocuments()->count(), 'Upload sau đăng ký thêm đúng một liên kết mới');
        $this->assertTrue($course->courseDocuments()->where('document_id', $documentId)->exists());
        $this->assertNotSame($existing->document_id, $documentId);
    }

    public function test_storage_failure_returns_500_without_records_or_files(): void
    {
        // storeAs() trả false: thay disk private bằng bản proxy của chính disk giả, chỉ putFileAs bị ép trả false
        $disk = Storage::disk(Document::STORAGE_DISK);
        $failing = Mockery::mock($disk);
        $failing->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::set(Document::STORAGE_DISK, $failing);

        $this->upload($this->course, ['file' => $this->txt()])
            ->assertServerError()->assertExactJson(['message' => 'Không thể lưu học liệu. Vui lòng thử lại.']);

        $this->assertSame(0, Document::withTrashed()->count());
        $this->assertSame(0, CourseDocument::count());
        $this->assertSame([], $disk->allFiles());
    }

    // ---------- Gắn học liệu đã có ----------

    private function attach(Course $course, array $payload): TestResponse
    {
        return $this->actingAs($this->admin, 'web')->postJson($this->url($course, '/attach'), $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function documentSnapshot(Document $document): array
    {
        $fresh = Document::withTrashed()->whereKey($document->id)->first();

        return [
            ...$fresh->only(['user_id', 'scope', 'material_type', 'file_path', 'subject', 'title', 'original_name', 'mime_type', 'file_size']),
            'deleted_at' => $fresh->deleted_at?->format('Y-m-d H:i:s'),
        ];
    }

    public function test_admin_attaches_existing_course_material_from_another_course(): void
    {
        $courseA = Course::factory()->create(['subject' => 'Toán rời rạc']);
        $linkA = $this->material($courseA, ['sort_order' => 4]);
        $linkABefore = $linkA->fresh()->toArray();
        $document = $linkA->document;
        $before = $this->documentSnapshot($document);
        $files = Storage::disk(Document::STORAGE_DISK)->allFiles();

        $response = $this->attach($this->course, [
            'document_id' => $document->id,
            'sort_order' => 2,
            'course_id' => $courseA->id,
            'user_id' => User::factory()->create()->id,
            'scope' => 'personal',
            'material_type' => 'video',
            'file_path' => 'documents/1/x.pdf',
            'subject' => 'Môn khác',
            'retired_at' => now()->toIso8601String(),
            'retired_by' => $this->admin->id,
            'retired_reason' => 'x',
        ])->assertCreated()
            ->assertJsonPath('data.id', $document->id)
            ->assertJsonPath('data.course_id', $this->course->id)
            ->assertJsonPath('data.sort_order', 2)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.retired_by', null)
            ->assertJsonPath('data.subject', $document->subject); // môn học của tài liệu gốc, không lấy theo khóa học đích
        $this->assertNoPrivatePath($response, $document->file_path);

        $link = $this->course->courseDocuments()->sole();
        $this->assertSame([$document->id, 2, null, null, null], [$link->document_id, $link->sort_order, $link->retired_at, $link->retired_by, $link->retired_reason]);
        $this->assertSame($linkABefore, $linkA->fresh()->toArray(), 'Liên kết ở khóa học A còn nguyên');
        $this->assertSame(1, Document::withTrashed()->count(), 'Không tạo Document mới');
        $this->assertSame($before, $this->documentSnapshot($document), 'Không đổi bất kỳ trường nào của Document');
        $this->assertSame($files, Storage::disk(Document::STORAGE_DISK)->allFiles(), 'Không sao chép/di chuyển file');
    }

    public function test_attach_uses_next_sort_order_by_default_and_works_for_document_without_links(): void
    {
        $this->material(attributes: ['sort_order' => 6]);
        // Học liệu khóa học không còn liên kết nào nhưng chưa xóa mềm (vd: còn quiz tham chiếu sau khi gỡ)
        $orphan = Document::factory()->courseMaterial(999)->create();
        Storage::disk(Document::STORAGE_DISK)->put($orphan->file_path, 'x');

        $this->attach($this->course, ['document_id' => $orphan->id])->assertCreated()->assertJsonPath('data.sort_order', 7);
    }

    public function test_attach_rejects_personal_soft_deleted_or_unknown_document_with_same_message(): void
    {
        $personal = Document::factory()->create();
        Storage::disk(Document::STORAGE_DISK)->put($personal->file_path, 'riêng');
        $trashed = $this->material(Course::factory()->create())->document;
        $trashed->delete();
        $before = [$this->documentSnapshot($personal), $this->documentSnapshot($trashed)];

        foreach ([$personal->id, $trashed->id, 999999] as $id) {
            $this->attach($this->course, ['document_id' => $id])->assertUnprocessable()
                ->assertJsonValidationErrors(['document_id' => 'Không tìm thấy học liệu khóa học có thể gắn.']);
        }
        foreach ([[], ['document_id' => 'abc'], ['document_id' => 0], ['document_id' => '99999999999999999999'], ['document_id' => 1, 'sort_order' => -1]] as $payload) {
            $this->attach($this->course, $payload)->assertUnprocessable();
        }

        $this->assertSame(0, $this->course->courseDocuments()->count());
        $this->assertSame($before, [$this->documentSnapshot($personal), $this->documentSnapshot($trashed)]);
        $this->assertSame(DocumentScope::Personal, $personal->fresh()->scope, 'Không chuyển tài liệu cá nhân thành học liệu');
    }

    public function test_attach_rejects_document_whose_file_is_invalid(): void
    {
        $missingFile = Document::factory()->courseMaterial(5)->create(); // không có file trên disk
        $outside = Document::factory()->courseMaterial(5)->create(['file_path' => 'documents/1/ngoai.pdf']);
        Storage::disk(Document::STORAGE_DISK)->put($outside->file_path, 'x');

        foreach ([$missingFile, $outside] as $document) {
            $this->attach($this->course, ['document_id' => $document->id])->assertUnprocessable()
                ->assertJsonPath('code', 'course_material_file_invalid');
        }
        $this->assertSame(0, CourseDocument::count());
    }

    public function test_attach_rejects_path_pointing_to_a_directory(): void
    {
        // Thư mục course-materials/5 và course-materials/5/sub có thật trên disk: exists() sẽ trả true, fileExists() thì không
        Storage::disk(Document::STORAGE_DISK)->put('course-materials/5/sub/x.txt', 'x');
        $dot = Document::factory()->courseMaterial(5)->create(['file_path' => 'course-materials/5/.']);
        $subdir = Document::factory()->courseMaterial(5)->create(['file_path' => 'course-materials/5/sub']);

        foreach ([$dot, $subdir] as $document) {
            $this->attach($this->course, ['document_id' => $document->id])->assertUnprocessable()
                ->assertJsonPath('code', 'course_material_file_invalid');
        }
        $this->assertSame(0, CourseDocument::count());
    }

    public function test_attach_keeps_file_in_original_directory_for_multi_linked_and_quiz_only_documents(): void
    {
        // (a) Tài liệu đang gắn với 2 khóa học A, C; file nằm ở thư mục của A
        $courseA = Course::factory()->create();
        $multi = $this->material($courseA);
        CourseDocument::factory()->for(Course::factory()->create())->create(['document_id' => $multi->document_id]);
        // (b) Tài liệu không còn liên kết nào nhưng còn tồn tại vì quiz (đã xóa mềm) tham chiếu
        $quizOnly = $this->material(Course::factory()->create());
        Quiz::factory()->forCourse($quizOnly->document)->create()->delete();
        $quizOnly->delete();

        foreach ([$multi->document, $quizOnly->document] as $document) {
            $before = $this->documentSnapshot($document);
            $files = Storage::disk(Document::STORAGE_DISK)->allFiles();
            $this->assertStringStartsNotWith("course-materials/{$this->course->id}/", $document->file_path);

            $this->attach($this->course, ['document_id' => $document->id])->assertCreated()->assertJsonPath('data.id', $document->id);

            $this->assertSame($before, $this->documentSnapshot($document), 'file_path và mọi trường khác giữ nguyên');
            $this->assertSame($files, Storage::disk(Document::STORAGE_DISK)->allFiles(), 'Không sao chép/di chuyển file');
            Storage::disk(Document::STORAGE_DISK)->assertExists($document->file_path);
            $this->assertSame([], Storage::disk(Document::STORAGE_DISK)->allFiles("course-materials/{$this->course->id}"));
        }
        $this->assertSame(3, $multi->document->courseDocuments()->count(), 'A, C còn nguyên và thêm khóa học đích');
        $this->assertSame(1, $quizOnly->document->courseDocuments()->count());
    }

    public function test_attach_twice_to_same_course_is_rejected(): void
    {
        $link = $this->material();
        $before = $link->fresh()->toArray();

        $this->attach($this->course, ['document_id' => $link->document_id])->assertStatus(409)->assertExactJson([
            'message' => 'Học liệu đã được gắn vào khóa học này.',
            'code' => 'course_material_already_attached',
        ]);

        $this->assertSame(1, CourseDocument::count());
        $this->assertSame($before, $link->fresh()->toArray());
    }

    public function test_unique_constraint_violation_is_reported_as_duplicate(): void
    {
        // Mô phỏng request song song đã chèn liên kết ngay trước lần ghi này: UNIQUE(course_id, document_id) chặn → 409
        $link = $this->material(Course::factory()->create());
        CourseDocument::creating(function (CourseDocument $creating): void {
            CourseDocument::withoutEvents(fn () => CourseDocument::factory()->create([
                'course_id' => $creating->course_id, 'document_id' => $creating->document_id,
            ]));
        });

        $this->attach($this->course, ['document_id' => $link->document_id])
            ->assertStatus(409)->assertJsonPath('code', 'course_material_already_attached');

        $this->assertSame(0, $this->course->courseDocuments()->count(), 'Transaction rollback: không còn dòng nào');
    }

    public function test_attach_to_missing_or_soft_deleted_course_returns_404(): void
    {
        $document = $this->material(Course::factory()->create())->document;
        $trashed = Course::factory()->create();
        $trashed->delete();

        foreach ([$trashed->id, 999999] as $id) {
            $this->actingAs($this->admin, 'web')->postJson("/api/admin/courses/{$id}/materials/attach", ['document_id' => $document->id])
                ->assertNotFound()->assertJsonPath('message', 'Không tìm thấy khóa học.');
        }
        $this->assertSame(1, CourseDocument::count());
    }

    public function test_attach_is_locked_after_first_enrollment(): void
    {
        $document = $this->material(Course::factory()->create())->document;
        Enrollment::factory()->for($this->course)->create();
        $linksBefore = $this->course->courseDocuments()->count(); // gồm liên kết làm mốc phạm vi tiến độ của enrollment

        $this->attach($this->course, ['document_id' => $document->id])
            ->assertUnprocessable()->assertJsonPath('code', 'course_structure_locked');
        $this->assertSame($linksBefore, $this->course->courseDocuments()->count(), 'Không tạo liên kết mới');
        $this->assertFalse($this->course->courseDocuments()->where('document_id', $document->id)->exists());
    }

    public function test_failed_attach_write_leaves_no_link(): void
    {
        $document = $this->material(Course::factory()->create())->document;
        CourseDocument::created(function (): void {
            throw new RuntimeException('Giả lập lỗi sau khi ghi liên kết');
        });

        $this->attach($this->course, ['document_id' => $document->id])->assertServerError();

        $this->assertSame(0, $this->course->courseDocuments()->count(), 'Liên kết vừa ghi bị hoàn tác');
        $this->assertSame(1, CourseDocument::count());
        $this->assertNotSoftDeleted($document);
    }

    // ---------- Danh sách, chi tiết, sắp xếp ----------

    public function test_list_shows_every_link_of_the_course_ordered_without_private_data(): void
    {
        $second = $this->material(attributes: ['sort_order' => 2]);
        $retired = $this->material(attributes: ['sort_order' => 1]);
        $retired->forceFill(['retired_at' => now(), 'retired_by' => $this->admin->id, 'retired_reason' => 'Lỗi'])->save();
        $first = $this->material(attributes: ['sort_order' => 0]);
        $this->material(Course::factory()->create()); // khóa học khác

        $response = $this->actingAs($this->admin, 'web')->getJson($this->url($this->course))->assertOk();

        $this->assertSame([$first->document_id, $retired->document_id, $second->document_id], array_column($response->json('data'), 'id'));
        $response->assertJsonPath('data.1.status', 'retired')
            ->assertJsonPath('data.1.retired_reason', 'Lỗi')
            ->assertJsonPath('data.1.retired_by.id', $this->admin->id)
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.retired_by', null);
        $this->assertNoPrivatePath($response, $first->document->file_path);
        $this->assertStringNotContainsString('"content"', $response->getContent());
    }

    public function test_show_includes_extraction_status(): void
    {
        $link = $this->material();

        $response = $this->actingAs($this->admin, 'web')->getJson($this->url($this->course, "/{$link->document_id}"))
            ->assertOk()
            ->assertJsonPath('data.id', $link->document_id)
            ->assertJsonPath('data.extraction_status', 'not_started')
            ->assertJsonPath('data.extraction_error', null);
        $this->assertNoPrivatePath($response, $link->document->file_path);
    }

    public function test_sort_order_can_be_updated_even_after_enrollment(): void
    {
        $link = $this->material();
        Enrollment::factory()->for($this->course)->create();
        $as = $this->actingAs($this->admin, 'web');

        $as->patchJson($this->url($this->course, "/{$link->document_id}"), ['sort_order' => 7, 'retired_at' => now(), 'course_id' => 999])
            ->assertOk()->assertJsonPath('data.sort_order', 7)->assertJsonPath('data.status', 'active');
        $as->patchJson($this->url($this->course, "/{$link->document_id}"), [])->assertUnprocessable()->assertJsonValidationErrors(['sort_order']);
        $as->patchJson($this->url($this->course, "/{$link->document_id}"), ['sort_order' => -1])->assertUnprocessable();

        $fresh = $link->fresh();
        $this->assertSame([7, $this->course->id, null], [$fresh->sort_order, $fresh->course_id, $fresh->retired_at]);
    }

    // ---------- Phân quyền và IDOR ----------

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function endpoints(): array
    {
        return [
            'danh sách' => ['getJson', '', []],
            'tải lên' => ['postJson', '', []],
            'gắn học liệu có sẵn' => ['postJson', '/attach', ['document_id' => 1]],
            'chi tiết' => ['getJson', '/{doc}', []],
            'sắp xếp' => ['patchJson', '/{doc}', ['sort_order' => 3]],
            'gỡ liên kết' => ['deleteJson', '/{doc}', []],
            'ngừng sử dụng' => ['postJson', '/{doc}/retire', ['reason' => 'x']],
            'trích xuất' => ['postJson', '/{doc}/extract', []],
            'nội dung' => ['getJson', '/{doc}/content', []],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_guest_gets_401_and_student_gets_same_403_for_existing_and_missing_ids(string $method, string $suffix, array $payload): void
    {
        $link = $this->material();
        Enrollment::factory()->for($this->course)->create(); // kể cả sinh viên đã đăng ký khóa học
        $student = $this->course->enrollments()->sole()->user;
        $before = $link->fresh()->toArray();

        $this->{$method}($this->url($this->course, str_replace('{doc}', (string) $link->document_id, $suffix)), $payload)->assertUnauthorized();

        foreach ([[$this->course->id, $link->document_id], [999999, 999999]] as [$courseId, $documentId]) {
            $uri = "/api/admin/courses/{$courseId}/materials".str_replace('{doc}', (string) $documentId, $suffix);
            $this->actingAs($student, 'web')->{$method}($uri, $payload)->assertForbidden();
        }

        $this->assertSame($before, $link->fresh()->toArray());
        $this->assertNotSoftDeleted($link->document);
        $this->assertSame(1, Document::count());
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function documentEndpoints(): array
    {
        return array_filter(self::endpoints(), fn (array $endpoint) => str_contains($endpoint[1], '{doc}'));
    }

    #[DataProvider('documentEndpoints')]
    public function test_material_of_another_course_personal_document_or_unknown_id_returns_404(string $method, string $suffix, array $payload): void
    {
        $foreign = $this->material(Course::factory()->create());
        $personal = Document::factory()->create();
        $before = $foreign->fresh()->toArray();

        foreach ([$foreign->document_id, $personal->id, 99999999, '99999999999999999999'] as $documentId) {
            $this->actingAs($this->admin, 'web')->{$method}($this->url($this->course, str_replace('{doc}', (string) $documentId, $suffix)), $payload)
                ->assertNotFound()->assertJsonPath('message', 'Không tìm thấy học liệu.');
        }

        $this->assertSame($before, $foreign->fresh()->toArray(), 'Liên kết của khóa học khác không bị đụng tới');
        $this->assertNotSoftDeleted($personal);
    }

    public function test_non_numeric_ids_and_soft_deleted_course_return_404(): void
    {
        $link = $this->material();
        $as = $this->actingAs($this->admin, 'web');

        $as->getJson("/api/admin/courses/{$this->course->id}/materials/abc")->assertNotFound();
        $as->getJson('/api/admin/courses/abc/materials')->assertNotFound();

        $this->course->delete();
        $as->getJson($this->url($this->course))->assertNotFound()->assertJsonPath('message', 'Không tìm thấy khóa học.');
        $as->getJson($this->url($this->course, "/{$link->document_id}"))->assertNotFound();
    }

    // ---------- Ngừng sử dụng (D1) ----------

    public function test_retire_requires_a_reason(): void
    {
        $link = $this->material();

        $this->retire($link, null)->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'Vui lòng nhập lý do ngừng sử dụng học liệu.']);
        $this->retire($link, '   ')->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->retire($link, str_repeat('x', 1001))->assertUnprocessable()->assertJsonValidationErrors(['reason']);

        $this->assertNull($link->fresh()->retired_at);
    }

    public function test_retire_records_who_when_why_and_keeps_document_and_file(): void
    {
        $link = $this->material();
        $this->material(); // còn học liệu khác
        $this->freezeTime();

        $this->actingAs($this->admin, 'web')->postJson($this->url($this->course, "/{$link->document_id}/retire"), [
            'reason' => 'Nội dung lỗi thời',
            'retired_at' => '2000-01-01T00:00:00Z',
            'retired_by' => User::factory()->create()->id,
        ])->assertOk()
            ->assertJsonPath('data.status', 'retired')
            ->assertJsonPath('data.retired_reason', 'Nội dung lỗi thời')
            ->assertJsonPath('data.retired_by.id', $this->admin->id);

        $fresh = $link->fresh();
        $this->assertSame(now()->getTimestamp(), $fresh->retired_at->getTimestamp(), 'retired_at do server đặt, không lấy từ client');
        $this->assertSame([$this->admin->id, 'Nội dung lỗi thời'], [$fresh->retired_by, $fresh->retired_reason]);
        $this->assertNotSoftDeleted($link->document);
        Storage::disk(Document::STORAGE_DISK)->assertExists($link->document->file_path);

        // Một chiều: không retire lại, không có API khôi phục
        $this->retire($link)->assertStatus(409)->assertExactJson([
            'message' => 'Học liệu đã ngừng sử dụng trước đó.',
            'code' => 'course_material_already_retired',
        ]);
        $this->assertSame('Nội dung lỗi thời', $link->fresh()->retired_reason);
        $this->actingAs($this->admin, 'web')->postJson($this->url($this->course, "/{$link->document_id}/restore"))->assertNotFound();
    }

    /**
     * @return array<string, array{bool, bool, bool}>
     */
    public static function requiredQuizSourceCases(): array
    {
        // [published, có enrollment, được phép retire nguồn của quiz bắt buộc]
        return [
            'draft, chưa có enrollment' => [false, false, true],
            'draft (đã gỡ công bố), có enrollment' => [false, true, false],
            'published, chưa có enrollment' => [true, false, false],
            'published, có enrollment' => [true, true, false],
        ];
    }

    #[DataProvider('requiredQuizSourceCases')]
    public function test_retiring_source_of_required_quiz_is_blocked_only_when_published_or_enrolled(bool $published, bool $enrolled, bool $allowed): void
    {
        $course = $published ? Course::factory()->published()->create() : Course::factory()->create();
        $link = $this->material($course);
        $this->material($course); // còn học liệu khác: chỉ quy tắc quiz bắt buộc có thể chặn
        $quiz = $this->requiredQuizFrom($link);
        if ($enrolled) {
            Enrollment::factory()->for($course)->create();
        }

        $response = $this->retire($link);

        if ($allowed) {
            $response->assertOk()->assertJsonPath('data.status', 'retired');
            $fresh = $link->fresh();
            $this->assertSame([$this->admin->id, 'Nội dung có lỗi'], [$fresh->retired_by, $fresh->retired_reason]);
            $this->assertNotNull($fresh->retired_at);
        } else {
            $response->assertUnprocessable()->assertExactJson([
                'message' => 'Học liệu là tài liệu nguồn của quiz bắt buộc nên không thể ngừng sử dụng hoặc gỡ khỏi khóa học.',
                'code' => 'course_material_required_quiz_source',
            ]);
            $this->assertNull($link->fresh()->retired_at);
        }

        // Không ảnh hưởng tài liệu, file và quiz bắt buộc trong mọi trường hợp
        $this->assertNotSoftDeleted($link->document);
        Storage::disk(Document::STORAGE_DISK)->assertExists($link->document->file_path);
        $this->assertTrue($course->courseQuizzes()->where('quiz_id', $quiz->id)->where('is_required', true)->exists());
    }

    public function test_draft_course_publication_is_blocked_after_retiring_required_quiz_source(): void
    {
        $link = $this->material();
        $this->material();
        $this->requiredQuizFrom($link);

        $this->retire($link)->assertOk();

        $codes = array_column($this->actingAs($this->admin, 'web')->getJson("/api/admin/courses/{$this->course->id}")
            ->json('data.publication.failed_conditions'), 'code');
        $this->assertContains('required_quiz_source_not_in_course', $codes);
    }

    public function test_source_of_optional_quiz_can_be_retired(): void
    {
        $link = $this->material();
        CourseQuiz::factory()->for($this->course)->for(Quiz::factory()->approved(source: $link->document))->create();

        $this->retire($link)->assertOk();
        $this->assertNotNull($link->fresh()->retired_at);
    }

    /**
     * @return array<string, array{bool, bool, bool}>
     */
    public static function lastActiveMaterialCases(): array
    {
        // [published, có enrollment, được phép retire học liệu đang dùng cuối cùng]
        return [
            'draft, chưa có enrollment' => [false, false, true],
            'published, chưa có enrollment' => [true, false, false],
            'draft (đã gỡ công bố), có enrollment' => [false, true, false],
            'published, có enrollment' => [true, true, false],
        ];
    }

    #[DataProvider('lastActiveMaterialCases')]
    public function test_last_active_material_rule(bool $published, bool $enrolled, bool $allowed): void
    {
        $course = $published ? Course::factory()->published()->create() : Course::factory()->create();
        $link = $this->material($course);
        $this->material($course)->forceFill(['retired_at' => now(), 'retired_by' => $this->admin->id, 'retired_reason' => 'cũ'])->save();
        if ($enrolled) {
            Enrollment::factory()->for($course)->create();
        }

        $response = $this->retire($link);

        if ($allowed) {
            $response->assertOk();
            $this->assertNotNull($link->fresh()->retired_at);
        } else {
            $response->assertUnprocessable()->assertJsonPath('code', 'course_material_last_active');
            $this->assertNull($link->fresh()->retired_at);
        }
    }

    public function test_retire_is_allowed_after_enrollment_when_another_active_material_remains(): void
    {
        $link = $this->material();
        $this->material();
        Enrollment::factory()->for($this->course)->create();

        $this->retire($link)->assertOk();
        $this->assertNotNull($link->fresh()->retired_at);
    }

    // ---------- Gỡ liên kết (F2) ----------

    public function test_detach_last_link_without_quiz_soft_deletes_document_but_keeps_file(): void
    {
        $link = $this->material();

        $this->detach($link)->assertOk()->assertExactJson(['message' => 'Đã gỡ học liệu khỏi khóa học.']);

        $this->assertModelMissing($link);
        $this->assertSoftDeleted($link->document);
        Storage::disk(Document::STORAGE_DISK)->assertExists($link->document->file_path);
    }

    public function test_detach_only_removes_this_course_link_and_keeps_document_linked_elsewhere(): void
    {
        $link = $this->material();
        $otherCourse = Course::factory()->create();
        $otherLink = CourseDocument::factory()->for($otherCourse)->create(['document_id' => $link->document_id, 'sort_order' => 5]);
        $otherBefore = $otherLink->fresh()->toArray();

        $this->detach($link)->assertOk();

        $this->assertModelMissing($link);
        $this->assertSame($otherBefore, $otherLink->fresh()->toArray());
        $this->assertNotSoftDeleted($link->document);
        Storage::disk(Document::STORAGE_DISK)->assertExists($link->document->file_path);
    }

    public function test_detach_keeps_document_referenced_by_quiz_even_soft_deleted_quiz(): void
    {
        $withTrashedQuiz = $this->material();
        Quiz::factory()->forCourse($withTrashedQuiz->document)->create()->delete();
        $withOptionalQuiz = $this->material();
        CourseQuiz::factory()->for($this->course)->for(Quiz::factory()->approved(source: $withOptionalQuiz->document))->create();

        foreach ([$withTrashedQuiz, $withOptionalQuiz] as $link) {
            $this->detach($link)->assertOk();
            $this->assertModelMissing($link);
            $this->assertNotSoftDeleted($link->document);
            Storage::disk(Document::STORAGE_DISK)->assertExists($link->document->file_path);
        }
    }

    public function test_detaching_source_of_optional_quiz_is_allowed_and_keeps_quiz_document_and_file(): void
    {
        $link = $this->material();
        $this->material();
        $quiz = Quiz::factory()->approved(source: $link->document)->create();
        $quizLink = CourseQuiz::factory()->for($this->course)->for($quiz)->create(); // không bắt buộc
        $quizLinkBefore = $quizLink->fresh()->toArray();

        $this->detach($link)->assertOk();

        $this->assertModelMissing($link);
        $this->assertNotSoftDeleted($link->document); // quiz còn tham chiếu → giữ tài liệu
        Storage::disk(Document::STORAGE_DISK)->assertExists($link->document->file_path);
        $this->assertNotSoftDeleted($quiz);
        $this->assertSame($link->document_id, $quiz->fresh()->document_id);
        $this->assertSame($quizLinkBefore, $quizLink->fresh()->toArray(), 'Không đụng liên kết quiz (kiểm tra nguồn thuộc P0.2b-4)');
    }

    /**
     * F8.8 – hồi quy: liên kết ở khóa học khác xuất hiện TRONG LÚC detach đang chạy (sau khi tài liệu đã bị khóa, trước khi
     * kiểm tra liên kết còn lại) → tài liệu phải được giữ. Trên MySQL lỗi gốc do read view cũ của REPEATABLE READ (kiểm
     * chứng bằng hai kết nối ở F8.8); SQLite chỉ có một kết nối nên ở đây kiểm tra hành vi mong đợi của detach.
     */
    public function test_detach_keeps_document_when_another_course_links_it_during_the_transaction(): void
    {
        $link = $this->material();
        $courseB = Course::factory()->create();
        CourseDocument::deleted(function (CourseDocument $deleted) use ($courseB): void {
            CourseDocument::withoutEvents(fn () => CourseDocument::factory()->for($courseB)->create(['document_id' => $deleted->document_id]));
        });

        $this->detach($link)->assertOk();

        $this->assertModelMissing($link);
        $this->assertNotSoftDeleted($link->document);
        $this->assertSame(1, $courseB->courseDocuments()->where('document_id', $link->document_id)->whereNull('retired_at')->count());
        Storage::disk(Document::STORAGE_DISK)->assertExists($link->document->file_path);
    }

    public function test_detach_keeps_document_when_a_quiz_including_soft_deleted_references_it_during_the_transaction(): void
    {
        $link = $this->material();
        CourseDocument::deleted(function (CourseDocument $deleted): void {
            Quiz::withoutEvents(fn () => Quiz::factory()->forCourse(Document::withTrashed()->find($deleted->document_id))
                ->create(['deleted_at' => now()])); // quiz đã xóa mềm vẫn là tham chiếu
        });

        $this->detach($link)->assertOk();

        $this->assertNotSoftDeleted($link->document);
        Storage::disk(Document::STORAGE_DISK)->assertExists($link->document->file_path);
    }

    public function test_attach_after_completed_detach_of_last_link_is_rejected(): void
    {
        // Chiều ngược lại của F8.8: detach (tài liệu không còn liên kết, không có quiz) hoàn tất TRƯỚC → tài liệu đã xóa mềm
        $link = $this->material();
        $courseB = Course::factory()->create();

        $this->detach($link)->assertOk();
        $this->assertSoftDeleted($link->document);

        $this->attach($courseB, ['document_id' => $link->document_id])->assertUnprocessable()
            ->assertJsonValidationErrors(['document_id' => 'Không tìm thấy học liệu khóa học có thể gắn.']);
        $this->assertSame(0, $courseB->courseDocuments()->count());
        Storage::disk(Document::STORAGE_DISK)->assertExists($link->document->file_path);
    }

    public function test_detach_is_locked_after_first_enrollment(): void
    {
        $link = $this->material();
        $this->material();
        Enrollment::factory()->for($this->course)->create();

        $this->detach($link)->assertUnprocessable()->assertJsonPath('code', 'course_structure_locked');

        $this->assertModelExists($link);
        $this->assertNotSoftDeleted($link->document);
    }

    public function test_detach_refuses_required_quiz_source_and_last_active_material_of_published_course(): void
    {
        $source = $this->material();
        $this->material();
        $this->requiredQuizFrom($source);
        $this->detach($source)->assertUnprocessable()->assertJsonPath('code', 'course_material_required_quiz_source');
        $this->assertModelExists($source);

        $published = Course::factory()->published()->create();
        $only = $this->material($published);
        $this->detach($only)->assertUnprocessable()->assertJsonPath('code', 'course_material_last_active');
        $this->assertModelExists($only);
        $this->assertNotSoftDeleted($only->document);
    }

    public function test_failed_detach_rolls_back_link_removal(): void
    {
        $link = $this->material();
        Document::deleting(function (): void {
            throw new RuntimeException('Giả lập lỗi khi xóa mềm tài liệu');
        });

        $this->detach($link)->assertServerError();

        $this->assertModelExists($link);
        $this->assertNotSoftDeleted($link->document);
        Storage::disk(Document::STORAGE_DISK)->assertExists($link->document->file_path);
    }

    // ---------- Trích xuất và nội dung ----------

    public function test_admin_extracts_and_reads_material_content_without_private_path(): void
    {
        $this->upload($this->course, ['file' => $this->txt()])->assertCreated();
        $document = Document::sole();
        $as = $this->actingAs($this->admin, 'web');

        $as->getJson($this->url($this->course, "/{$document->id}/content"))->assertStatus(409)->assertJsonPath('code', 'content_not_ready');

        $extract = $as->postJson($this->url($this->course, "/{$document->id}/extract"))->assertOk()
            ->assertJsonPath('data.material.id', $document->id)
            ->assertJsonPath('data.material.has_content', true)
            ->assertJsonPath('data.material.extraction_status', 'completed')
            ->assertJsonPath('data.extraction.status', 'completed');
        $this->assertNoPrivatePath($extract, $document->file_path);
        $this->assertSame("Chương 1: Chuẩn hóa\nDạng chuẩn 3NF", trim((string) Document::query()->whereKey($document->id)->value('content')));

        $content = $as->getJson($this->url($this->course, "/{$document->id}/content"))->assertOk();
        $this->assertStringContainsString('Dạng chuẩn 3NF', $content->json('data.text'));
        $this->assertNoPrivatePath($content, $document->file_path);
    }

    public function test_retired_material_is_not_extracted_but_existing_content_stays_viewable_for_admin(): void
    {
        $link = $this->material();
        $this->material();
        Document::query()->whereKey($link->document_id)->update(['content' => 'Văn bản đã trích xuất']);
        $this->retire($link)->assertOk();
        $other = $this->material();
        $other->forceFill(['retired_at' => now(), 'retired_by' => $this->admin->id, 'retired_reason' => 'x'])->save();
        $as = $this->actingAs($this->admin, 'web');

        $as->postJson($this->url($this->course, "/{$other->document_id}/extract"))->assertStatus(409)->assertJsonPath('code', 'course_material_retired');
        $this->assertNull(Document::query()->whereKey($other->document_id)->value('content'));

        $as->getJson($this->url($this->course, "/{$link->document_id}/content"))->assertOk()->assertJsonPath('data.text', 'Văn bản đã trích xuất');
    }

    public function test_extraction_refuses_file_outside_course_material_directory(): void
    {
        $link = $this->material();
        $outside = 'documents/'.$this->admin->id.'/khac.txt';
        Storage::disk(Document::STORAGE_DISK)->put($outside, 'Không được đọc');
        Document::query()->whereKey($link->document_id)->update(['file_path' => $outside, 'mime_type' => Document::ALLOWED_TYPES['txt']]);

        $this->actingAs($this->admin, 'web')->postJson($this->url($this->course, "/{$link->document_id}/extract"))
            ->assertServerError()->assertJsonPath('code', 'file_missing');
        $this->assertNull(Document::query()->whereKey($link->document_id)->value('content'));
    }

    // ---------- Không ảnh hưởng API tài liệu cá nhân ----------

    public function test_course_material_is_invisible_to_personal_document_api_and_personal_documents_are_untouched(): void
    {
        $student = User::factory()->create();
        $personal = Document::factory()->for($student)->create(['title' => 'Ghi chú riêng']);
        $personalBefore = $personal->fresh()->toArray();
        $this->upload($this->course, ['file' => $this->txt()])->assertCreated();
        $material = Document::query()->courseMaterial()->sole();

        $index = $this->as($student)->getJson('/api/documents')->assertOk();
        $this->assertSame([$personal->id], array_column($index->json('data'), 'id'));
        foreach (['getJson' => '', 'postJson' => '/extract'] as $method => $suffix) {
            $this->as($student)->{$method}("/api/documents/{$material->id}{$suffix}")->assertNotFound();
        }
        $this->as($student)->getJson("/api/documents/{$material->id}/content")->assertNotFound();
        $this->as($student)->deleteJson("/api/documents/{$material->id}")->assertNotFound();

        $this->assertNotSoftDeleted($material);
        $this->assertSame($personalBefore, $personal->fresh()->toArray());
    }
}
