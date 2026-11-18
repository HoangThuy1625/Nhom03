<?php

namespace Tests\Feature\Documents;

use App\Exceptions\DocumentExtractionException;
use App\Models\Document;
use App\Models\User;
use App\Services\Documents\DocumentProcessingState;
use App\Services\Documents\Extraction\DocumentTextExtractor;
use App\Services\Documents\Extraction\ExtractionDeadline;
use App\Services\Documents\Extraction\ExtractionResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\DocumentFixtures;
use Tests\TestCase;

class DocumentExtractionApiTest extends TestCase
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
        $this->student = User::factory()->create();
    }

    private function documentFor(User $user, string $type, ?string $contents, array $attributes = []): Document
    {
        $path = Document::storageDirectoryFor($user->id).'/'.uniqid().'.'.$type;
        if ($contents !== null) {
            Storage::disk(Document::STORAGE_DISK)->put($path, $contents);
        }

        $document = $user->documents()->create([
            'title' => 'Tài liệu '.$type,
            'subject' => 'Cơ sở dữ liệu',
            'file_path' => $path,
            'original_name' => "tai-lieu.{$type}",
            'mime_type' => Document::ALLOWED_TYPES[$type],
            'file_size' => strlen((string) $contents),
        ]);

        if (array_key_exists('content', $attributes)) {
            Document::query()->whereKey($document->id)->update(['content' => $attributes['content']]);
        }

        return $document;
    }

    private function extract(Document $document): TestResponse
    {
        return $this->actingAs($this->student, 'web')->postJson("/api/documents/{$document->id}/extract");
    }

    private function storedContent(Document $document): ?string
    {
        return Document::query()->whereKey($document->id)->value('content');
    }

    /**
     * Response không được chứa đường dẫn lưu trữ nội bộ dưới bất kỳ hình thức nào.
     */
    private function assertNoPrivatePath(TestResponse $response, Document $document): void
    {
        $body = $response->getContent();
        $this->assertStringNotContainsString('file_path', $body);
        $this->assertStringNotContainsString(basename($document->file_path), $body);
        $this->assertStringNotContainsString('documents\/'.$this->student->id, $body);
        $this->assertStringNotContainsString(
            json_encode(Storage::disk(Document::STORAGE_DISK)->path('')),
            $body,
        );
    }

    // ---------- Xác thực và quyền sở hữu ----------

    public function test_guest_cannot_extract_or_view_content(): void
    {
        $document = $this->documentFor($this->student, 'txt', 'Nội dung ghi chú đủ dài để trích xuất');

        $this->postJson("/api/documents/{$document->id}/extract")->assertUnauthorized();
        $this->getJson("/api/documents/{$document->id}/content")->assertUnauthorized();
        $this->assertNull($this->storedContent($document));
    }

    public function test_cannot_extract_or_view_other_students_document(): void
    {
        $other = User::factory()->create();
        $document = $this->documentFor($other, 'txt', 'Tài liệu riêng của sinh viên khác, không được đọc', [
            'content' => 'Nội dung bí mật của sinh viên khác',
        ]);
        $notExtracted = $this->documentFor($other, 'txt', 'Tài liệu chưa trích xuất của sinh viên khác');

        $as = $this->actingAs($this->student, 'web');
        $as->postJson("/api/documents/{$notExtracted->id}/extract")
            ->assertNotFound()
            ->assertJsonPath('message', 'Không tìm thấy tài liệu.');
        $as->getJson("/api/documents/{$document->id}/content")
            ->assertNotFound()
            ->assertJsonMissingPath('data');

        $this->assertNull($this->storedContent($notExtracted));
    }

    public function test_invalid_or_missing_ids_return_404(): void
    {
        $as = $this->actingAs($this->student, 'web');

        $as->postJson('/api/documents/999999/extract')->assertNotFound();
        $as->postJson('/api/documents/99999999999999999999/extract')->assertNotFound();
        $as->getJson('/api/documents/99999999999999999999/content')->assertNotFound();
        $as->postJson('/api/documents/abc/extract')->assertNotFound();
    }

    public function test_leading_zero_id_resolves_own_document(): void
    {
        $document = $this->documentFor($this->student, 'txt', 'Ghi chú về chuẩn hóa dữ liệu 3NF và BCNF');

        $this->actingAs($this->student, 'web')
            ->postJson('/api/documents/00'.$document->id.'/extract')
            ->assertOk();
    }

    // ---------- Trích xuất thành công ----------

    public function test_extracts_each_supported_type_and_stores_content(): void
    {
        $files = [
            'pdf' => DocumentFixtures::pdf(['Giáo trình PDF: giao dịch và khóa trong cơ sở dữ liệu']),
            'docx' => DocumentFixtures::docx(['Giáo trình Word: giao dịch và khóa trong cơ sở dữ liệu']),
            'pptx' => DocumentFixtures::pptx([['Bài giảng: giao dịch và khóa trong cơ sở dữ liệu']]),
            'txt' => 'Ghi chú: giao dịch và khóa trong cơ sở dữ liệu',
        ];

        foreach ($files as $type => $contents) {
            $document = $this->documentFor($this->student, $type, $contents);

            $response = $this->extract($document)
                ->assertOk()
                ->assertJsonPath('data.extraction.status', 'completed')
                ->assertJsonPath('data.extraction.truncated', false)
                ->assertJsonPath('data.document.id', $document->id)
                ->assertJsonPath('data.document.has_content', true)
                ->assertJsonPath('data.document.extraction_status', 'completed')
                ->assertJsonPath('data.document.extraction_error', null)
                ->assertJsonMissingPath('data.document.content')
                ->assertJsonMissingPath('data.document.file_path');

            $stored = $this->storedContent($document);
            $this->assertStringContainsString('giao dịch và khóa', $stored, $type);
            $response->assertJsonPath('data.extraction.stored_chars', mb_strlen($stored));
            $this->assertNoPrivatePath($response, $document);
        }
    }

    public function test_scanned_pdf_is_stored_as_empty_and_reported(): void
    {
        $document = $this->documentFor($this->student, 'pdf', DocumentFixtures::pdf([''], ['imagePages' => [0]]));

        $this->extract($document)
            ->assertOk()
            ->assertJsonPath('data.extraction.status', 'empty')
            ->assertJsonPath('data.extraction.stored_chars', 0)
            ->assertJsonPath('data.document.has_content', false)
            ->assertJsonPath('data.document.extraction_status', 'empty');

        $this->assertSame('', $this->storedContent($document));

        $as = $this->actingAs($this->student, 'web');
        $as->getJson("/api/documents/{$document->id}")->assertJsonPath('data.extraction_status', 'empty');
        $as->getJson("/api/documents/{$document->id}/content")
            ->assertStatus(409)
            ->assertJsonPath('code', 'content_not_ready');
    }

    public function test_empty_text_file_is_reported_as_empty(): void
    {
        $document = $this->documentFor($this->student, 'txt', "  \n\t ");

        $this->extract($document)->assertOk()->assertJsonPath('data.extraction.status', 'empty');
        $this->assertSame('', $this->storedContent($document));
    }

    public function test_long_content_is_cut_at_storage_limit_and_flagged(): void
    {
        config(['documents.extraction.content_max_chars' => 2_000]);
        $document = $this->documentFor($this->student, 'txt', str_repeat("Đoạn văn tiếng Việt có dấu.\n", 500));

        $this->extract($document)
            ->assertOk()
            ->assertJsonPath('data.extraction.truncated', true)
            ->assertJsonPath('data.extraction.stored_chars', 2_000);

        $this->assertSame(2_000, mb_strlen($this->storedContent($document)));
        $this->actingAs($this->student, 'web')
            ->getJson("/api/documents/{$document->id}/content")
            ->assertJsonPath('data.truncated_at_storage', true);
    }

    // ---------- Lỗi trích xuất ----------

    public function test_corrupted_file_returns_422_and_failed_state_allows_retry(): void
    {
        $document = $this->documentFor($this->student, 'docx', 'không phải tệp zip');

        $response = $this->extract($document)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'file_corrupted')
            ->assertJsonPath('message', 'Không đọc được nội dung tệp. Tệp có thể bị hỏng hoặc không đúng định dạng.');
        $this->assertNoPrivatePath($response, $document);
        $this->assertNull($this->storedContent($document));

        $this->actingAs($this->student, 'web')
            ->getJson("/api/documents/{$document->id}")
            ->assertJsonPath('data.extraction_status', 'failed')
            ->assertJsonPath('data.extraction_error.code', 'file_corrupted')
            ->assertJsonPath('data.has_content', false);

        // Trạng thái "failed" cho phép thử lại (không bị 409)
        $this->extract($document)->assertUnprocessable()->assertJsonPath('code', 'file_corrupted');
    }

    public function test_encrypted_pdf_returns_422(): void
    {
        $document = $this->documentFor($this->student, 'pdf', DocumentFixtures::pdf(['Bí mật'], ['encrypt' => true]));

        $this->extract($document)->assertUnprocessable()->assertJsonPath('code', 'pdf_encrypted');
        $this->assertNull($this->storedContent($document));
    }

    public function test_missing_file_returns_500_without_leaking_path(): void
    {
        $document = $this->documentFor($this->student, 'pdf', null);

        $response = $this->extract($document)
            ->assertStatus(500)
            ->assertJsonPath('code', 'file_missing')
            ->assertJsonPath('message', 'Không tìm thấy tệp của tài liệu trên máy chủ.');

        $this->assertNoPrivatePath($response, $document);
        $this->assertNull($this->storedContent($document));
    }

    public function test_too_complex_pdf_is_rejected_with_failed_state_and_released_lock(): void
    {
        $cases = [
            '5001-trang' => DocumentFixtures::structuredPdf(pages: 5_001),
            'hon-100MB-giai-nen' => DocumentFixtures::structuredPdf([
                ['dict' => '/Filter /FlateDecode', 'data' => DocumentFixtures::deflateRepeated(100 * 1024 * 1024 + 1)],
            ]),
        ];

        foreach ($cases as $label => $pdf) {
            $document = $this->documentFor($this->student, 'pdf', $pdf);

            $response = $this->extract($document)
                ->assertUnprocessable()
                ->assertJsonPath('code', 'pdf_too_complex')
                ->assertJsonPath('message', 'Tệp PDF quá phức tạp để trích xuất (quá nhiều trang hoặc nội dung quá lớn). '
                    .'Bạn có thể tách tài liệu thành các phần nhỏ hơn rồi tải lên lại.');
            $this->assertNoPrivatePath($response, $document);
            $this->assertNull($this->storedContent($document), $label);

            // Trạng thái thất bại được lưu với đúng mã lỗi
            $this->actingAs($this->student, 'web')
                ->getJson("/api/documents/{$document->id}")
                ->assertJsonPath('data.extraction_status', 'failed')
                ->assertJsonPath('data.extraction_error.code', 'pdf_too_complex');

            // Khóa đã được nhả
            $lock = app(DocumentProcessingState::class)->extractionLock($document->id);
            $this->assertTrue($lock->get(), "{$label}: khóa phải được nhả");
            $lock->release();

            // Thử lại được (không bị 409), kết quả vẫn bị từ chối nhất quán
            $this->extract($document)->assertUnprocessable()->assertJsonPath('code', 'pdf_too_complex');
        }
    }

    public function test_pdf_with_exactly_5000_pages_is_processed(): void
    {
        $document = $this->documentFor($this->student, 'pdf', DocumentFixtures::structuredPdf(pages: 5_000));

        // 5.000 trang không có chữ: vượt qua bước kiểm tra, smalot phân tích xong và báo "không có văn bản"
        $this->extract($document)
            ->assertOk()
            ->assertJsonPath('data.extraction.status', 'empty');
    }

    public function test_failed_state_expires_back_to_not_started(): void
    {
        $document = $this->documentFor($this->student, 'docx', 'hỏng');
        $this->extract($document)->assertUnprocessable();

        $this->travel(config('documents.state.failed_ttl') + 1)->seconds();

        $this->actingAs($this->student, 'web')
            ->getJson("/api/documents/{$document->id}")
            ->assertJsonPath('data.extraction_status', 'not_started')
            ->assertJsonPath('data.extraction_error', null);
    }

    // ---------- Trạng thái và xung đột ----------

    public function test_cannot_extract_twice(): void
    {
        $text = $this->documentFor($this->student, 'txt', 'Ghi chú đã được trích xuất từ trước đó');
        $empty = $this->documentFor($this->student, 'pdf', DocumentFixtures::pdf([''], ['imagePages' => [0]]));

        $this->extract($text)->assertOk();
        $this->extract($text)->assertStatus(409)->assertJsonPath('code', 'already_extracted');

        $this->extract($empty)->assertOk();
        $this->extract($empty)->assertStatus(409)->assertJsonPath('code', 'already_extracted');
    }

    public function test_concurrent_extraction_is_blocked_by_lock(): void
    {
        $document = $this->documentFor($this->student, 'txt', 'Ghi chú đủ dài để thử khóa trích xuất');
        $lock = app(DocumentProcessingState::class)->extractionLock($document->id);
        $this->assertTrue($lock->get());

        $this->extract($document)->assertStatus(409)->assertJsonPath('code', 'extraction_in_progress');
        $this->assertNull($this->storedContent($document));

        $lock->release();
        $this->extract($document)->assertOk();
    }

    public function test_processing_state_is_reported_and_expires(): void
    {
        $document = $this->documentFor($this->student, 'txt', 'Ghi chú đang được trích xuất ở request khác');
        app(DocumentProcessingState::class)->markExtractionProcessing($document->id);

        $as = $this->actingAs($this->student, 'web');
        $as->getJson("/api/documents/{$document->id}")->assertJsonPath('data.extraction_status', 'processing');
        $this->extract($document)->assertStatus(409)->assertJsonPath('code', 'extraction_in_progress');

        $this->travel(config('documents.state.extraction_processing_ttl') + 1)->seconds();
        $as->getJson("/api/documents/{$document->id}")->assertJsonPath('data.extraction_status', 'not_started');
    }

    public function test_not_started_status_and_lock_released_after_success(): void
    {
        $document = $this->documentFor($this->student, 'txt', 'Ghi chú chưa trích xuất nội dung văn bản');
        $as = $this->actingAs($this->student, 'web');

        $as->getJson("/api/documents/{$document->id}")
            ->assertJsonPath('data.extraction_status', 'not_started')
            ->assertJsonPath('data.has_content', false);

        $this->extract($document)->assertOk();

        $this->assertNull(app(DocumentProcessingState::class)->extraction($document->id));
        $lock = app(DocumentProcessingState::class)->extractionLock($document->id);
        $this->assertTrue($lock->get(), 'Khóa phải được nhả sau khi trích xuất xong');
        $lock->release();
    }

    public function test_extraction_is_rate_limited_to_10_per_minute(): void
    {
        $document = $this->documentFor($this->student, 'txt', 'Ghi chú dùng để kiểm tra giới hạn tần suất', [
            'content' => 'Đã có nội dung',
        ]);

        for ($i = 0; $i < 10; $i++) {
            $this->extract($document)->assertStatus(409);
        }
        $this->extract($document)->assertTooManyRequests();
    }

    public function test_deleting_document_clears_processing_state(): void
    {
        $document = $this->documentFor($this->student, 'docx', 'hỏng');
        $this->extract($document)->assertUnprocessable();
        $this->assertNotNull(app(DocumentProcessingState::class)->extraction($document->id));

        $this->actingAs($this->student, 'web')->deleteJson("/api/documents/{$document->id}")->assertOk();

        $this->assertNull(app(DocumentProcessingState::class)->extraction($document->id));
        $this->assertFalse(Cache::has("documents:{$document->id}:extraction"));
    }

    // ---------- Xem nội dung ----------

    public function test_content_endpoint_returns_plain_text_with_limits(): void
    {
        $document = $this->documentFor($this->student, 'txt', 'x', ['content' => "Dòng 1 <script>alert(1)</script>\nDòng 2"]);

        $this->actingAs($this->student, 'web')
            ->getJson("/api/documents/{$document->id}/content")
            ->assertOk()
            ->assertExactJson(['data' => [
                'text' => "Dòng 1 <script>alert(1)</script>\nDòng 2",
                'stored_chars' => 39,
                'returned_chars' => 39,
                'display_limit' => 100_000,
                'storage_limit' => 500_000,
                'truncated_for_display' => false,
                'truncated_at_storage' => false,
            ]]);
    }

    public function test_content_endpoint_limits_displayed_characters(): void
    {
        config(['documents.display_max_chars' => 50]);
        $document = $this->documentFor($this->student, 'txt', 'x', ['content' => str_repeat('ữ', 120)]);

        $this->actingAs($this->student, 'web')
            ->getJson("/api/documents/{$document->id}/content")
            ->assertOk()
            ->assertJsonPath('data.text', str_repeat('ữ', 50))
            ->assertJsonPath('data.stored_chars', 120)
            ->assertJsonPath('data.returned_chars', 50)
            ->assertJsonPath('data.truncated_for_display', true)
            ->assertJsonPath('data.truncated_at_storage', false);
    }

    public function test_content_endpoint_requires_extracted_text(): void
    {
        $document = $this->documentFor($this->student, 'txt', 'Chưa trích xuất');

        $this->actingAs($this->student, 'web')
            ->getJson("/api/documents/{$document->id}/content")
            ->assertStatus(409)
            ->assertJsonPath('code', 'content_not_ready');
    }

    public function test_content_endpoint_is_rate_limited_to_60_per_minute(): void
    {
        $document = $this->documentFor($this->student, 'txt', 'x', ['content' => 'Nội dung đã trích xuất đủ dài']);
        $as = $this->actingAs($this->student, 'web');

        for ($i = 0; $i < 60; $i++) {
            $as->getJson("/api/documents/{$document->id}/content")->assertOk();
        }
        $as->getJson("/api/documents/{$document->id}/content")->assertTooManyRequests();
    }

    // ---------- Giới hạn thời gian, lỗi nội bộ, log ----------

    public function test_time_limit_marks_failed_and_releases_lock(): void
    {
        $this->assertLessThan(config('documents.state.extraction_processing_ttl'), config('documents.extraction.max_seconds'));

        config(['documents.extraction.max_seconds' => 0]); // hết hạn ngay lần kiểm tra đầu tiên
        $docx = $this->documentFor($this->student, 'docx', DocumentFixtures::docx(array_fill(0, 3_000, 'đoạn văn')));
        $pdf = $this->documentFor($this->student, 'pdf', DocumentFixtures::structuredPdf(extraObjects: 200));

        foreach ([$docx, $pdf] as $document) {
            $this->extract($document)
                ->assertUnprocessable()
                ->assertJsonPath('code', 'resource_limit')
                ->assertJsonPath('message', 'Tệp quá lớn hoặc quá phức tạp để trích xuất nội dung.');

            $this->assertNull($this->storedContent($document));
            $this->actingAs($this->student, 'web')
                ->getJson("/api/documents/{$document->id}")
                ->assertJsonPath('data.extraction_status', 'failed')
                ->assertJsonPath('data.extraction_error.code', 'resource_limit');

            $lock = app(DocumentProcessingState::class)->extractionLock($document->id);
            $this->assertTrue($lock->get(), 'Khóa phải được nhả sau khi hết thời gian');
            $lock->release();
        }
    }

    public function test_deadline_never_exceeds_lock_lifetime(): void
    {
        config(['documents.extraction.max_seconds' => 600, 'documents.state.extraction_processing_ttl' => 180]);

        $this->assertSame(150, ExtractionDeadline::effectiveSeconds(), 'Cấu hình sai vẫn bị chặn dưới thời hạn khóa − 30 giây');

        config(['documents.extraction.max_seconds' => 120]);
        $this->assertSame(120, ExtractionDeadline::effectiveSeconds());
    }

    public function test_result_is_discarded_when_lock_was_lost_before_saving(): void
    {
        $document = $this->documentFor($this->student, 'txt', 'Ghi chú đủ dài để trích xuất nội dung');
        $state = app(DocumentProcessingState::class);
        $other = null;
        $this->mock(DocumentTextExtractor::class, function ($mock) use ($document, $state, &$other) {
            $mock->shouldReceive('extract')->andReturnUsing(function () use ($document, $state, &$other) {
                // Mô phỏng: khóa của request này hết hạn và request thứ hai đã lấy khóa, bắt đầu xử lý
                $state->extractionLock($document->id)->forceRelease();
                $other = $state->extractionLock($document->id);
                $other->get();
                $state->markExtractionProcessing($document->id);

                return ExtractionResult::completed('Kết quả của request quá hạn', false);
            });
        });

        $this->extract($document)->assertUnprocessable()->assertJsonPath('code', 'resource_limit');

        // Không ghi đè dữ liệu, không đụng vào trạng thái và khóa của request thứ hai
        $this->assertNull($this->storedContent($document));
        $this->assertSame('processing', $state->extraction($document->id)['status']);
        $this->assertTrue($other->isOwnedByCurrentProcess());
        $other->release();
    }

    public function test_saved_content_takes_precedence_over_stale_processing_cache(): void
    {
        // Mô phỏng tiến trình dừng ngay sau khi ghi database, trước khi xóa trạng thái "processing"
        $document = $this->documentFor($this->student, 'txt', 'x', ['content' => 'Nội dung đã lưu xong']);
        $empty = $this->documentFor($this->student, 'txt', 'y', ['content' => '']);
        $state = app(DocumentProcessingState::class);
        $state->markExtractionProcessing($document->id);
        $state->markExtractionProcessing($empty->id);

        $as = $this->actingAs($this->student, 'web');
        $as->getJson("/api/documents/{$document->id}")
            ->assertJsonPath('data.extraction_status', 'completed')
            ->assertJsonPath('data.has_content', true);
        $as->getJson("/api/documents/{$empty->id}")->assertJsonPath('data.extraction_status', 'empty');
        $this->extract($document)->assertStatus(409)->assertJsonPath('code', 'already_extracted');

        // Không có content: "processing" và "failed" vẫn hiển thị đúng như trước
        $pending = $this->documentFor($this->student, 'txt', 'z');
        $state->markExtractionProcessing($pending->id);
        $as->getJson("/api/documents/{$pending->id}")->assertJsonPath('data.extraction_status', 'processing');
        $state->markExtractionFailed($pending->id, 'resource_limit', 'Tệp quá lớn hoặc quá phức tạp để trích xuất nội dung.');
        $as->getJson("/api/documents/{$pending->id}")
            ->assertJsonPath('data.extraction_status', 'failed')
            ->assertJsonPath('data.extraction_error.code', 'resource_limit');
    }

    public function test_conditional_write_never_overwrites_content_saved_by_another_request(): void
    {
        $document = $this->documentFor($this->student, 'txt', 'Ghi chú đủ dài để trích xuất nội dung');
        $this->mock(DocumentTextExtractor::class, function ($mock) use ($document) {
            $mock->shouldReceive('extract')->andReturnUsing(function () use ($document) {
                // Request khác đã lưu nội dung trong lúc request này đang xử lý (khóa vẫn còn thuộc về request này)
                Document::query()->whereKey($document->id)->update(['content' => 'Nội dung của request khác']);

                return ExtractionResult::completed('Nội dung của request này', false);
            });
        });

        $this->extract($document)->assertStatus(409)->assertJsonPath('code', 'already_extracted');
        $this->assertSame('Nội dung của request khác', $this->storedContent($document));
    }

    public function test_retry_after_failure_succeeds_once_problem_is_fixed(): void
    {
        $document = $this->documentFor($this->student, 'txt', null); // tệp chưa có trên disk

        $this->extract($document)->assertStatus(500)->assertJsonPath('code', 'file_missing');
        $this->actingAs($this->student, 'web')
            ->getJson("/api/documents/{$document->id}")
            ->assertJsonPath('data.extraction_status', 'failed');

        Storage::disk(Document::STORAGE_DISK)->put($document->file_path, 'Ghi chú đã được khôi phục, đủ dài để trích xuất');

        $this->extract($document)
            ->assertOk()
            ->assertJsonPath('data.extraction.status', 'completed')
            ->assertJsonPath('data.document.extraction_status', 'completed')
            ->assertJsonPath('data.document.extraction_error', null);
        $this->assertStringContainsString('khôi phục', $this->storedContent($document));
    }

    public function test_unexpected_internal_error_is_reported_but_not_leaked(): void
    {
        config(['app.debug' => true]); // ngay cả khi bật debug, API không trả chi tiết lỗi
        Exceptions::fake();
        $document = $this->documentFor($this->student, 'txt', 'Ghi chú đủ dài để trích xuất nội dung');
        $root = Storage::disk(Document::STORAGE_DISK)->path('');
        $this->mock(DocumentTextExtractor::class, function ($mock) use ($root) {
            $mock->shouldReceive('extract')->andThrow(new \TypeError("Lỗi lập trình tại {$root}documents/1/bi-mat.pdf"));
        });

        $response = $this->extract($document)
            ->assertStatus(500)
            ->assertExactJson([
                'message' => 'Đã xảy ra lỗi khi trích xuất nội dung. Vui lòng thử lại sau.',
                'code' => 'extraction_error',
            ]);

        $this->assertStringNotContainsString('trace', $response->getContent());
        $this->assertStringNotContainsString('bi-mat', $response->getContent());
        Exceptions::assertReported(\TypeError::class);
    }

    public function test_failure_log_is_sanitized_and_programming_errors_are_reported(): void
    {
        Exceptions::fake();
        Log::spy();
        $document = $this->documentFor($this->student, 'txt', 'Ghi chú đủ dài để trích xuất nội dung');
        $root = rtrim(Storage::disk(Document::STORAGE_DISK)->path(''), '\\/');
        $this->mock(DocumentTextExtractor::class, function ($mock) use ($root) {
            $mock->shouldReceive('extract')->andThrow(DocumentExtractionException::corrupted(
                new \ValueError("Không đọc được {$root}/documents/1/x.pdf ở byte 42"),
            ));
        });

        $this->extract($document)
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'Không đọc được nội dung tệp. Tệp có thể bị hỏng hoặc không đúng định dạng.',
                'code' => 'file_corrupted',
            ]);

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($root, $document) {
            return $context['document_id'] === $document->id
                && $context['code'] === 'file_corrupted'
                && $context['cause'] === \ValueError::class
                && str_contains($context['cause_message'], '[storage]/documents/1/x.pdf')
                && ! str_contains($context['cause_message'], $root);
        })->once();
        // ValueError là \Error (lỗi lập trình) → được report kèm stack trace vào log server
        Exceptions::assertReported(\ValueError::class);
    }

    // ---------- Danh sách không nạp content ----------

    public function test_list_and_detail_do_not_load_content_columns(): void
    {
        $extracted = $this->documentFor($this->student, 'txt', 'x', ['content' => str_repeat('Nội dung dài. ', 1000)]);
        $this->documentFor($this->student, 'txt', 'y');

        DB::enableQueryLog();
        $as = $this->actingAs($this->student, 'web');
        $as->getJson('/api/documents')
            ->assertOk()
            ->assertJsonPath('data.0.has_content', false)
            ->assertJsonPath('data.1.has_content', true)
            ->assertJsonPath('data.1.has_summary', false)
            ->assertJsonMissingPath('data.1.content')
            ->assertJsonMissingPath('data.1.extraction_status');
        $as->getJson("/api/documents/{$extracted->id}")
            ->assertOk()
            ->assertJsonPath('data.has_content', true)
            ->assertJsonPath('data.extraction_status', 'completed')
            ->assertJsonMissingPath('data.content');

        $documentQueries = array_filter(
            DB::getQueryLog(),
            fn (array $query) => str_contains($query['query'], 'from "documents"')
                && ! str_contains($query['query'], 'count(*)')
                && ! str_contains($query['query'], 'distinct'),
        );
        $this->assertNotEmpty($documentQueries);
        foreach ($documentQueries as $query) {
            $this->assertStringNotContainsString('"documents".*', $query['query']);
            $this->assertStringNotContainsString('select *', $query['query']);
            // content chỉ xuất hiện trong biểu thức CASE (tính cờ), không được chọn làm cột trả về
            $this->assertDoesNotMatchRegularExpression('/"documents"\."content"\s*(,|from)/', $query['query']);
        }
    }
}
