<?php

namespace Tests\Unit\Documents;

use App\Exceptions\DocumentExtractionException;
use App\Models\Document;
use App\Services\Documents\Extraction\DocumentTextExtractor;
use App\Services\Documents\Extraction\ExtractionResult;
use App\Services\Documents\Extraction\PdfTextExtractor;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DocumentFixtures;
use Tests\TestCase;

class DocumentTextExtractorTest extends TestCase
{
    private const USER_ID = 7;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Document::STORAGE_DISK);
    }

    private function extractor(): DocumentTextExtractor
    {
        return $this->app->make(DocumentTextExtractor::class);
    }

    /**
     * Tài liệu chưa lưu database (lớp trích xuất không cần database).
     */
    private function document(string $type, ?string $contents, ?string $filePath = null): Document
    {
        $filePath ??= Document::storageDirectoryFor(self::USER_ID)."/file.{$type}";
        if ($contents !== null) {
            Storage::disk(Document::STORAGE_DISK)->put($filePath, $contents);
        }

        return (new Document)->forceFill([
            'user_id' => self::USER_ID,
            'file_path' => $filePath,
            'mime_type' => Document::ALLOWED_TYPES[$type] ?? $type,
        ]);
    }

    public function test_uses_approved_default_limits(): void
    {
        $this->assertSame(500_000, config('documents.extraction.content_max_chars'));
        $this->assertSame(20, config('documents.extraction.min_letters'));
    }

    public function test_extracts_each_supported_type(): void
    {
        $cases = [
            'pdf' => DocumentFixtures::pdf(['Tài liệu PDF về giao dịch và khóa trong cơ sở dữ liệu']),
            'docx' => DocumentFixtures::docx(['Tài liệu Word về giao dịch và khóa trong cơ sở dữ liệu']),
            'pptx' => DocumentFixtures::pptx([['Bài giảng PowerPoint về giao dịch và khóa']]),
            'txt' => 'Ghi chú văn bản về giao dịch và khóa trong cơ sở dữ liệu',
        ];

        foreach ($cases as $type => $contents) {
            $result = $this->extractor()->extract($this->document($type, $contents));

            $this->assertSame(ExtractionResult::COMPLETED, $result->status, $type);
            $this->assertStringContainsString('giao dịch và khóa', $result->text, $type);
            $this->assertSame(mb_strlen($result->text), $result->chars, $type);
            $this->assertFalse($result->truncated, $type);
        }
    }

    public function test_scanned_pdf_is_reported_as_empty(): void
    {
        $result = $this->extractor()->extract(
            $this->document('pdf', DocumentFixtures::pdf([''], ['imagePages' => [0]])),
        );

        $this->assertSame(ExtractionResult::EMPTY, $result->status);
        $this->assertSame('', $result->text);
        $this->assertSame(0, $result->chars);
    }

    public function test_empty_or_almost_empty_files_are_reported_as_empty(): void
    {
        $cases = [
            'txt-0-byte' => ['txt', ''],
            'txt-whitespace' => ['txt', " \n\t\r\n  "],
            'txt-numbers-only' => ['txt', "1\n2\n3 - 4 - 5"],
            'txt-too-few-letters' => ['txt', 'Ngắn quá'],
            'docx-empty' => ['docx', DocumentFixtures::docx([])],
            'pptx-empty' => ['pptx', DocumentFixtures::pptx([[]])],
        ];

        foreach ($cases as $label => [$type, $contents]) {
            $result = $this->extractor()->extract($this->document($type, $contents));

            $this->assertTrue($result->isEmpty(), $label);
        }
    }

    public function test_content_longer_than_limit_is_truncated(): void
    {
        config(['documents.extraction.content_max_chars' => 1_000]);

        $result = $this->extractor()->extract($this->document('txt', str_repeat("Đoạn văn tiếng Việt có dấu.\n", 500)));

        $this->assertSame(ExtractionResult::COMPLETED, $result->status);
        $this->assertTrue($result->truncated);
        // Cắt đúng giới hạn để có thể nhận biết "đã bị cắt" từ độ dài content
        $this->assertSame(1_000, $result->chars);
        $this->assertSame(1_000, mb_strlen($result->text));
    }

    public function test_missing_file_is_reported(): void
    {
        $this->assertExtractionError(DocumentExtractionException::FILE_MISSING, $this->document('pdf', null));
    }

    public function test_file_outside_owner_directory_is_not_read(): void
    {
        Storage::disk(Document::STORAGE_DISK)->put('documents/99/other.txt', 'Tài liệu của sinh viên khác rất dài');

        $this->assertExtractionError(
            DocumentExtractionException::FILE_MISSING,
            $this->document('txt', null, 'documents/99/other.txt'),
        );
        $this->assertExtractionError(
            DocumentExtractionException::FILE_MISSING,
            $this->document('txt', null, Document::storageDirectoryFor(self::USER_ID).'/../99/other.txt'),
        );
    }

    public function test_unsupported_mime_type_is_rejected(): void
    {
        $this->assertExtractionError(
            DocumentExtractionException::UNSUPPORTED_TYPE,
            $this->document('application/zip', 'PK'),
        );
    }

    public function test_corrupted_files_are_reported_without_leaking_paths(): void
    {
        foreach (['pdf' => '%PDF-1.4 rác', 'docx' => 'không phải zip', 'pptx' => 'không phải zip'] as $type => $contents) {
            try {
                $this->extractor()->extract($this->document($type, $contents));
                $this->fail("{$type}: đáng lẽ phải ném lỗi");
            } catch (DocumentExtractionException $exception) {
                $this->assertSame(DocumentExtractionException::FILE_CORRUPTED, $exception->errorCode, $type);
                $this->assertSame(422, $exception->status);
                $this->assertStringNotContainsString('documents/', $exception->getMessage());
                $this->assertStringNotContainsString(Storage::disk(Document::STORAGE_DISK)->path(''), $exception->getMessage());
            }
        }
    }

    public function test_pdf_over_structure_budget_is_rejected_before_smalot_is_called(): void
    {
        // Nếu PdfTextExtractor (smalot) bị gọi, test thất bại ngay
        $this->mock(PdfTextExtractor::class, fn ($mock) => $mock->shouldNotReceive('extract'));

        $pdf = DocumentFixtures::rawPdf([
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [] /Count 0 >>',
            3 => '<< /Arr ['.str_repeat('0 ', 1_000_000).'] >>',
        ]);

        $this->assertExtractionError(DocumentExtractionException::PDF_TOO_COMPLEX, $this->document('pdf', $pdf));
    }

    private function assertExtractionError(string $code, Document $document): void
    {
        try {
            $this->extractor()->extract($document);
            $this->fail('Đáng lẽ phải ném DocumentExtractionException');
        } catch (DocumentExtractionException $exception) {
            $this->assertSame($code, $exception->errorCode);
        }
    }
}
