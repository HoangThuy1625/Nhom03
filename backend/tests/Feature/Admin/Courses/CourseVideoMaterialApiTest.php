<?php

namespace Tests\Feature\Admin\Courses;

use App\Exceptions\CourseRuleException;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Ai\CourseQuizGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P0.5 V-2 – admin thêm học liệu video YouTube (POST /api/admin/courses/{course}/materials/videos); resource admin/sinh
 * viên; video bị chặn ở các luồng chỉ dành cho tài liệu (trích xuất, đọc nội dung văn bản, AI tạo quiz, gắn học liệu có
 * sẵn). SQLite :memory: – CHECK của migration V1 chỉ có trên MySQL nên dữ liệu ở đây được kiểm tra bằng assertion tương
 * đương; không gọi YouTube hay AI thật (Http::preventStrayRequests).
 */
class CourseVideoMaterialApiTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'dQw4w9WgXcQ';

    private const CANONICAL = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';

    private User $admin;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        Http::preventStrayRequests();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/admin']);
        $this->admin = User::factory()->admin()->create();
        $this->course = Course::factory()->for($this->admin, 'creator')->create(['subject' => 'Cơ sở dữ liệu']);
    }

    // ---------- Trợ giúp ----------

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function url(Course $course, string $suffix = ''): string
    {
        return "/api/admin/courses/{$course->id}/materials{$suffix}";
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createVideo(array $overrides = [], ?Course $course = null, ?User $user = null): TestResponse
    {
        return $this->as($user ?? $this->admin)->postJson($this->url($course ?? $this->course, '/videos'), array_merge([
            'title' => 'Bài giảng video 1',
            'youtube_url' => 'https://youtu.be/'.self::ID.'?si=share',
            'duration_seconds' => 600,
        ], $overrides));
    }

    private function videoLink(?Course $course = null): CourseDocument
    {
        $id = $this->createVideo(course: $course)->assertCreated()->json('data.id');

        return CourseDocument::query()->where('course_id', ($course ?? $this->course)->id)->where('document_id', $id)->firstOrFail();
    }

    private function enrolledStudent(Course $course): User
    {
        $student = User::factory()->create();
        Enrollment::factory()->create(['user_id' => $student->id, 'course_id' => $course->id]);

        return $student;
    }

    // ================= Tạo video =================

    public function test_admin_creates_a_youtube_video_material_with_canonical_url_and_no_file_metadata(): void
    {
        $response = $this->createVideo(['sort_order' => 7])->assertCreated();

        $documentId = $response->json('data.id');
        $response->assertJsonPath('data.course_id', $this->course->id)
            ->assertJsonPath('data.title', 'Bài giảng video 1')
            ->assertJsonPath('data.subject', 'Cơ sở dữ liệu')
            ->assertJsonPath('data.material_type', 'video')
            ->assertJsonPath('data.sort_order', 7)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.has_content', false)
            ->assertJsonPath('data.original_name', null)
            ->assertJsonPath('data.file_type', null)
            ->assertJsonPath('data.file_size', null)
            ->assertJsonPath('data.video', [
                'provider' => 'youtube',
                'video_id' => self::ID,
                'video_url' => self::CANONICAL,
                'duration_seconds' => 600,
            ]);
        $this->assertArrayNotHasKey('file_path', $response->json('data'));

        $row = DB::table('documents')->where('id', $documentId)->first();
        $this->assertSame(['course', 'video', 'youtube', self::CANONICAL, 600, $this->admin->id, 'Cơ sở dữ liệu'],
            [$row->scope, $row->material_type, $row->video_source, $row->video_url, (int) $row->duration_seconds, (int) $row->user_id, $row->subject]);
        $this->assertSame([null, null, null, null], [$row->file_path, $row->original_name, $row->mime_type, $row->file_size]);
        $this->assertNull($row->content);
        $this->assertSame(1, CourseDocument::query()->where('course_id', $this->course->id)->where('document_id', $documentId)->count());
        $this->assertSame([], Storage::disk(Document::STORAGE_DISK)->allFiles(), 'Không ghi tệp nào');
    }

    public function test_sort_order_defaults_to_next_position_like_file_uploads(): void
    {
        CourseDocument::factory()->for($this->course)->create(['sort_order' => 3]);

        $this->createVideo()->assertCreated()->assertJsonPath('data.sort_order', 4);
    }

    public function test_video_can_be_added_after_the_first_enrollment_like_file_uploads(): void
    {
        $course = Course::factory()->for($this->admin, 'creator')->published()->create();
        CourseDocument::factory()->for($course)->create();
        Enrollment::factory()->create(['course_id' => $course->id]);

        $this->createVideo(course: $course)->assertCreated();
    }

    public function test_client_cannot_set_internal_fields(): void
    {
        $otherAdmin = User::factory()->admin()->create();
        $response = $this->createVideo([
            'video_id' => 'aaaaaaaaaaa',
            'video_url' => 'https://evil.example/x',
            'video_source' => 'vimeo',
            'material_type' => 'document',
            'scope' => 'personal',
            'user_id' => $otherAdmin->id,
            'subject' => 'Môn khác',
            'file_path' => 'documents/1/x.pdf',
            'original_name' => 'x.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 10,
            'content' => 'văn bản giả',
            'course_id' => 999999,
        ])->assertCreated();

        $row = DB::table('documents')->where('id', $response->json('data.id'))->first();
        $this->assertSame(['course', 'video', 'youtube', self::CANONICAL, $this->admin->id, 'Cơ sở dữ liệu', null, null, null, null, null],
            [$row->scope, $row->material_type, $row->video_source, $row->video_url, (int) $row->user_id, $row->subject,
                $row->file_path, $row->original_name, $row->mime_type, $row->file_size, $row->content]);
        $response->assertJsonPath('data.course_id', $this->course->id);
    }

    public function test_only_admin_can_create_videos_and_course_must_exist(): void
    {
        $student = User::factory()->create();

        $this->createVideo(user: $student)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->postJson($this->url($this->course, '/videos'), ['title' => 'x', 'youtube_url' => self::CANONICAL, 'duration_seconds' => 60])
            ->assertUnauthorized();
        $this->as($this->admin)->postJson('/api/admin/courses/999999/materials/videos', [
            'title' => 'x', 'youtube_url' => self::CANONICAL, 'duration_seconds' => 60])->assertNotFound();

        $deleted = Course::factory()->for($this->admin, 'creator')->create();
        $deleted->delete();
        $this->createVideo(course: $deleted)->assertNotFound();
        $this->assertSame(0, Document::query()->withTrashed()->where('material_type', 'video')->count());
    }

    public function test_title_is_required_trimmed_and_limited(): void
    {
        $this->createVideo(['title' => null])->assertUnprocessable()->assertJsonValidationErrors(['title' => 'Vui lòng nhập tên video.']);
        $this->createVideo(['title' => '   '])->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->createVideo(['title' => str_repeat('a', 256)])->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->createVideo(['title' => ['mảng']])->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->createVideo(['title' => str_repeat('a', 255)])->assertCreated();
        $this->createVideo(['title' => '  Bài 2  '])->assertCreated()->assertJsonPath('data.title', 'Bài 2');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptedUrls(): array
    {
        return [
            'watch' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'watch kèm tham số' => ['https://youtube.com/watch?v=dQw4w9WgXcQ&t=42s'],
            'mobile' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ'],
            'youtu.be' => ['https://youtu.be/dQw4w9WgXcQ'],
            'embed' => ['https://www.youtube.com/embed/dQw4w9WgXcQ'],
            'shorts' => ['https://www.youtube.com/shorts/dQw4w9WgXcQ'],
            'khoảng trắng hai đầu (được cắt)' => ['  https://youtu.be/dQw4w9WgXcQ  '],
        ];
    }

    #[DataProvider('acceptedUrls')]
    public function test_each_supported_url_form_is_stored_as_the_canonical_url(string $url): void
    {
        $id = $this->createVideo(['youtube_url' => $url])->assertCreated()
            ->assertJsonPath('data.video.video_id', self::ID)
            ->assertJsonPath('data.video.video_url', self::CANONICAL)
            ->json('data.id');

        $this->assertSame(self::CANONICAL, DB::table('documents')->where('id', $id)->value('video_url'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function rejectedUrls(): array
    {
        return [
            'thiếu' => [null],
            'không phải chuỗi' => [['https://youtu.be/dQw4w9WgXcQ']],
            'http' => ['http://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'tên miền giả' => ['https://www.youtube.com.evil.example/watch?v=dQw4w9WgXcQ'],
            'host qua @' => ['https://www.youtube.com@evil.example/watch?v=dQw4w9WgXcQ'],
            'thông tin đăng nhập' => ['https://u:p@www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'cổng' => ['https://www.youtube.com:444/watch?v=dQw4w9WgXcQ'],
            'javascript' => ['javascript:alert(1)'],
            'ID 10 ký tự' => ['https://youtu.be/dQw4w9WgXc'],
            'ID 12 ký tự' => ['https://youtu.be/dQw4w9WgXcQQ'],
            'ID ký tự lạ' => ['https://youtu.be/dQw4w9WgX$Q'],
            'chỉ ID' => ['dQw4w9WgXcQ'],
            'URL tùy ý' => ['https://example.com/video.mp4'],
            'nhiều v' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&v=aaaaaaaaaaa'],
            'quá dài' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&x='.str_repeat('a', 2100)],
        ];
    }

    #[DataProvider('rejectedUrls')]
    public function test_unsupported_or_unsafe_urls_are_rejected(mixed $url): void
    {
        $this->createVideo(['youtube_url' => $url])->assertUnprocessable()->assertJsonValidationErrors('youtube_url');
        $this->assertSame(0, Document::query()->withTrashed()->count());
        $this->assertSame(0, CourseDocument::query()->count());
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function durations(): array
    {
        return [
            '1' => [1, true],
            '14400' => [14400, true],
            '0' => [0, false],
            '-5' => [-5, false],
            '14401' => [14401, false],
            'thập phân' => [600.5, false],
            'chuỗi số' => ['600', false],
            'chuỗi chữ' => ['mười phút', false],
            'thiếu' => [null, false],
            'boolean' => [true, false],
        ];
    }

    #[DataProvider('durations')]
    public function test_duration_must_be_a_json_integer_between_1_and_14400(mixed $duration, bool $valid): void
    {
        $response = $this->createVideo(['duration_seconds' => $duration]);

        if ($valid) {
            $response->assertCreated()->assertJsonPath('data.video.duration_seconds', $duration);
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors('duration_seconds');
            $this->assertSame(0, Document::query()->withTrashed()->count());
        }
    }

    /**
     * `600.0` trong thân JSON được PHP giải mã thành số thực → không phải số nguyên thật (integer:strict). postJson() không
     * diễn đạt được giá trị này (json_encode(600.0) cho "600"), nên gửi thân JSON thô.
     */
    public function test_duration_written_as_json_float_is_rejected(): void
    {
        $this->as($this->admin)->call('POST', $this->url($this->course, '/videos'), [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            '{"title":"Video","youtube_url":"https://youtu.be/dQw4w9WgXcQ","duration_seconds":600.0}',
        )->assertUnprocessable()->assertJsonValidationErrors('duration_seconds');
        $this->assertSame(0, Document::query()->withTrashed()->count());
    }

    public function test_sort_order_follows_existing_rules(): void
    {
        $this->createVideo(['sort_order' => -1])->assertUnprocessable()->assertJsonValidationErrors('sort_order');
        $this->createVideo(['sort_order' => 100001])->assertUnprocessable()->assertJsonValidationErrors('sort_order');
        $this->createVideo(['sort_order' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('sort_order');
    }

    // ================= Resource =================

    public function test_admin_list_and_detail_return_video_metadata_and_documents_are_unchanged(): void
    {
        $document = CourseDocument::factory()->for($this->course)->create(['sort_order' => 1]);
        $video = $this->videoLink();

        $list = $this->as($this->admin)->getJson($this->url($this->course))->assertOk()->json('data');
        $byId = collect($list)->keyBy('id');
        $this->assertSame(['provider' => 'youtube', 'video_id' => self::ID, 'video_url' => self::CANONICAL, 'duration_seconds' => 600],
            $byId[$video->document_id]['video']);
        $this->assertArrayNotHasKey('video', $byId[$document->document_id], 'Tài liệu không có khối video');
        $this->assertSame('pdf', $byId[$document->document_id]['file_type']);
        foreach ($list as $item) {
            $this->assertArrayNotHasKey('file_path', $item);
        }

        $this->as($this->admin)->getJson($this->url($this->course, "/{$video->document_id}"))->assertOk()
            ->assertJsonPath('data.video.video_id', self::ID)
            ->assertJsonPath('data.material_type', 'video');
    }

    public function test_student_receives_video_id_but_never_the_video_url(): void
    {
        $course = Course::factory()->for($this->admin, 'creator')->published()->create();
        $document = CourseDocument::factory()->for($course)->create(['sort_order' => 1]);
        $video = $this->videoLink($course);
        $student = $this->enrolledStudent($course);
        $base = "/api/student/courses/{$course->id}/materials";

        $list = $this->as($student)->getJson($base)->assertOk();
        $this->assertStringNotContainsString('youtube.com/watch', $list->getContent());
        $byId = collect($list->json('data'))->keyBy('id');
        $this->assertSame(['provider' => 'youtube', 'video_id' => self::ID, 'duration_seconds' => 600], $byId[$video->document_id]['video']);
        $this->assertSame('video', $byId[$video->document_id]['material_type']);
        $this->assertArrayNotHasKey('video', $byId[$document->document_id], 'Tài liệu không có khối video');

        $detail = $this->as($student)->getJson("{$base}/{$video->document_id}")->assertOk();
        $this->assertSame(['provider' => 'youtube', 'video_id' => self::ID, 'duration_seconds' => 600], $detail->json('data.video'));
        $this->assertStringNotContainsString('video_url', $detail->getContent());
        $this->assertStringNotContainsString('youtube.com/watch', $detail->getContent());
        $this->assertArrayNotHasKey('file_path', $detail->json('data'));
    }

    public function test_student_of_another_course_cannot_see_the_video(): void
    {
        $course = Course::factory()->for($this->admin, 'creator')->published()->create();
        CourseDocument::factory()->for($course)->create();
        $video = $this->videoLink($course);
        $outsider = $this->enrolledStudent(tap(Course::factory()->for($this->admin, 'creator')->published()->create(),
            fn (Course $other) => CourseDocument::factory()->for($other)->create()));

        $this->as($outsider)->getJson("/api/student/courses/{$course->id}/materials/{$video->document_id}")->assertNotFound();
    }

    // ================= Chặn luồng chỉ dành cho tài liệu =================

    public function test_video_cannot_be_extracted_and_document_extraction_still_works(): void
    {
        $video = $this->videoLink();

        $this->as($this->admin)->postJson($this->url($this->course, "/{$video->document_id}/extract"))
            ->assertUnprocessable()->assertJsonPath('code', CourseRuleException::MATERIAL_NOT_DOCUMENT);
        $this->assertNull(DB::table('documents')->where('id', $video->document_id)->value('content'));

        // Hồi quy: tài liệu tải lên bằng API hiện có vẫn trích xuất được
        $path = tempnam(sys_get_temp_dir(), 'vid');
        file_put_contents($path, "Chương 1: Chuẩn hóa\nDạng chuẩn 3NF\n");
        try {
            $documentId = $this->as($this->admin)->post($this->url($this->course),
                ['file' => new UploadedFile($path, 'Bài giảng.txt', null, null, true)], ['Accept' => 'application/json'])
                ->assertCreated()->assertJsonPath('data.material_type', 'document')->json('data.id');
        } finally {
            @unlink($path);
        }

        $this->as($this->admin)->postJson($this->url($this->course, "/{$documentId}/extract"))->assertOk()
            ->assertJsonPath('data.extraction.status', 'completed');
        $this->assertStringContainsString('Dạng chuẩn 3NF', (string) DB::table('documents')->where('id', $documentId)->value('content'));
    }

    public function test_video_has_no_text_content_for_admin_or_student_and_document_content_still_works(): void
    {
        $course = Course::factory()->for($this->admin, 'creator')->published()->create();
        $document = CourseDocument::factory()->for($course)->create(['sort_order' => 1]);
        Document::query()->whereKey($document->document_id)->update(['content' => 'Văn bản đã trích xuất']);
        $video = $this->videoLink($course);
        $student = $this->enrolledStudent($course);

        $this->as($this->admin)->getJson($this->url($course, "/{$video->document_id}/content"))
            ->assertUnprocessable()->assertJsonPath('code', CourseRuleException::MATERIAL_NOT_DOCUMENT);
        $this->as($student)->getJson("/api/student/courses/{$course->id}/materials/{$video->document_id}/content")
            ->assertUnprocessable()->assertJsonPath('code', CourseRuleException::MATERIAL_NOT_DOCUMENT);

        $this->as($this->admin)->getJson($this->url($course, "/{$document->document_id}/content"))->assertOk()
            ->assertJsonPath('data.text', 'Văn bản đã trích xuất');
        $this->as($student)->getJson("/api/student/courses/{$course->id}/materials/{$document->document_id}/content")->assertOk()
            ->assertJsonPath('data.text', 'Văn bản đã trích xuất');
    }

    public function test_video_cannot_be_used_to_generate_an_ai_quiz_and_no_provider_call_is_made(): void
    {
        config(['services.openai.api_key' => 'sk-test-not-real', 'services.openai.model' => 'gpt-test',
            'services.openai.base_url' => 'https://api.openai.test/v1']);
        Http::fake();
        $video = $this->videoLink();
        // Kể cả khi cột content bị ghi trái quy tắc, video vẫn không được dùng làm nguồn AI
        Document::query()->whereKey($video->document_id)->update(['content' => 'Văn bản lạc vào video']);

        $this->as($this->admin)->postJson("/api/admin/courses/{$this->course->id}/ai-quizzes", [
            'document_id' => $video->document_id, 'question_count' => 5,
        ])->assertUnprocessable()->assertJsonValidationErrors(['document_id' => CourseQuizGenerationService::VIDEO_SOURCE]);

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('quizzes')->count());
    }

    public function test_existing_video_cannot_be_attached_to_another_course(): void
    {
        $video = $this->videoLink();
        $other = Course::factory()->for($this->admin, 'creator')->create();

        $this->as($this->admin)->postJson($this->url($other, '/attach'), ['document_id' => $video->document_id])
            ->assertUnprocessable()->assertJsonPath('code', CourseRuleException::MATERIAL_VIDEO_ATTACH_NOT_SUPPORTED);
        $this->assertSame(0, CourseDocument::query()->where('course_id', $other->id)->count());
    }

    public function test_video_cannot_be_self_confirmed_as_completed(): void
    {
        $course = Course::factory()->for($this->admin, 'creator')->published()->create();
        $video = $this->videoLink($course);
        $student = $this->enrolledStudent($course);

        $this->as($student)->postJson("/api/student/courses/{$course->id}/materials/{$video->document_id}/completion")
            ->assertUnprocessable()->assertJsonPath('code', CourseRuleException::MATERIAL_COMPLETION_NOT_SUPPORTED);
        $this->assertSame(0, DB::table('enrollment_document_progress')->count());
    }

    public function test_video_can_be_retired_and_detached_like_other_materials_without_touching_files(): void
    {
        CourseDocument::factory()->for($this->course)->create();
        $video = $this->videoLink();

        $this->as($this->admin)->postJson($this->url($this->course, "/{$video->document_id}/retire"), ['reason' => 'Thay video mới'])
            ->assertOk()->assertJsonPath('data.status', 'retired');

        $second = $this->videoLink();
        $this->as($this->admin)->deleteJson($this->url($this->course, "/{$second->document_id}"))->assertOk();
        $this->assertSoftDeleted('documents', ['id' => $second->document_id]);
        $this->assertSame([], Storage::disk(Document::STORAGE_DISK)->allFiles());
    }
}
