<?php

namespace Tests\Unit\Documents;

use App\Exceptions\DocumentExtractionException;
use App\Services\Documents\Extraction\PdfTextExtractor;
use App\Services\Documents\Extraction\TextNormalizer;
use Tests\Support\DocumentFixtures;
use Tests\Support\WritesFixtureFiles;
use Tests\TestCase;

class PdfTextExtractorTest extends TestCase
{
    use WritesFixtureFiles;

    private PdfTextExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeDocumentDisk();
        $this->extractor = new PdfTextExtractor;
    }

    private function extractNormalized(string $pdf, int $budget = 100_000): string
    {
        $raw = $this->extractor->extract($this->fixtureFile('doc.pdf', $pdf), $budget);

        return (new TextNormalizer)->normalize($raw->text);
    }

    public function test_reads_vietnamese_text_from_all_pages_in_order(): void
    {
        $pdf = DocumentFixtures::pdf([
            "Chương 4: Cơ sở dữ liệu\nINNER JOIN chỉ lấy bản ghi khớp",
            'Trang 2: Chỉ mục B-Tree giảm chi phí truy vấn',
        ]);

        $this->assertSame(
            "Chương 4: Cơ sở dữ liệu\nINNER JOIN chỉ lấy bản ghi khớp\n\nTrang 2: Chỉ mục B-Tree giảm chi phí truy vấn",
            $this->extractNormalized($pdf),
        );
    }

    public function test_reads_flate_compressed_streams(): void
    {
        $pdf = DocumentFixtures::pdf(['Nội dung nén FlateDecode'], ['compress' => true]);

        $this->assertSame('Nội dung nén FlateDecode', $this->extractNormalized($pdf));
    }

    public function test_scanned_pdf_without_text_layer_returns_empty_text(): void
    {
        $pdf = DocumentFixtures::pdf(['', ''], ['imagePages' => [0, 1], 'imageBytes' => 2_500]);

        $this->assertSame('', $this->extractNormalized($pdf));
    }

    public function test_mixed_pdf_keeps_text_pages(): void
    {
        $pdf = DocumentFixtures::pdf(['Trang chữ', '', 'Trang chữ cuối'], ['imagePages' => [1]]);

        $this->assertSame("Trang chữ\n\nTrang chữ cuối", $this->extractNormalized($pdf));
    }

    public function test_marks_truncated_when_budget_is_reached(): void
    {
        $pages = array_fill(0, 20, str_repeat('Văn bản dài ', 20));
        $raw = $this->extractor->extract($this->fixtureFile('long.pdf', DocumentFixtures::pdf($pages)), 500);

        $this->assertTrue($raw->truncated);
        $this->assertLessThanOrEqual(500, strlen($raw->text));
        $this->assertTrue(mb_check_encoding($raw->text, 'UTF-8'));
    }

    public function test_rejects_encrypted_pdf(): void
    {
        $this->assertExtractionError(
            DocumentExtractionException::PDF_ENCRYPTED,
            DocumentFixtures::pdf(['Bí mật'], ['encrypt' => true]),
        );
    }

    public function test_rejects_corrupted_pdf(): void
    {
        $this->assertExtractionError(DocumentExtractionException::FILE_CORRUPTED, "%PDF-1.4\nnội dung hỏng");
        $this->assertExtractionError(DocumentExtractionException::FILE_CORRUPTED, 'không phải PDF');
        $this->assertExtractionError(DocumentExtractionException::FILE_CORRUPTED, '');
    }

    public function test_rejects_truncated_pdf(): void
    {
        $pdf = DocumentFixtures::pdf(['Tệp bị cắt giữa chừng']);

        $this->assertExtractionError(DocumentExtractionException::FILE_CORRUPTED, substr($pdf, 0, (int) (strlen($pdf) / 2)));
    }

    // ---------- Giới hạn content mỗi trang (trước khi gọi getText) ----------

    /**
     * Trang có Contents (một stream hoặc mảng stream) và tùy chọn một Form XObject, dữ liệu không nén.
     *
     * @param  list<int>  $contentSizes
     */
    private static function pageWithContent(array $contentSizes, int $formBytes = 0): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            9 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $refs = [];
        foreach ($contentSizes as $index => $size) {
            $id = 10 + $index;
            $ops = str_pad("BT /F1 12 Tf 10 10 Td (Trang co chu) Tj ET\n", max(43, $size), ' ');
            // Form XObject chỉ được smalot phân tích khi content gọi tới nó bằng toán tử "Do"
            if ($index === 0 && $formBytes > 0) {
                $ops = "/Fx Do\n".$ops;
            }
            $objects[$id] = DocumentFixtures::streamObject('', $ops);
            $refs[] = "{$id} 0 R";
        }
        $contents = count($refs) === 1 ? $refs[0] : '['.implode(' ', $refs).']';
        $xobject = '';
        if ($formBytes > 0) {
            $objects[20] = DocumentFixtures::streamObject('/Type /XObject /Subtype /Form /BBox [0 0 10 10]', str_repeat(' ', $formBytes));
            $xobject = ' /XObject << /Fx 20 0 R >>';
        }
        $objects[3] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 9 0 R >>{$xobject} >> /Contents {$contents} >>";

        return DocumentFixtures::rawPdf($objects);
    }

    public function test_page_content_within_limit_is_extracted(): void
    {
        config(['documents.extraction.pdf_max_page_content_bytes' => 64 * 1024]);

        $raw = $this->extractor->extract($this->fixtureFile('ok.pdf', self::pageWithContent([20 * 1024], 10 * 1024)), 100_000);

        $this->assertStringContainsString('Trang co chu', $raw->text);
    }

    public function test_page_content_over_limit_is_rejected_before_get_text(): void
    {
        config(['documents.extraction.pdf_max_page_content_bytes' => 64 * 1024]);

        foreach ([
            'mot-stream' => self::pageWithContent([70 * 1024]),
            'mang-stream-cong-don' => self::pageWithContent([30 * 1024, 30 * 1024, 30 * 1024]),
            'form-xobject' => self::pageWithContent([1024], 70 * 1024),
        ] as $label => $pdf) {
            try {
                $this->extractor->extract($this->fixtureFile("{$label}.pdf", $pdf), 100_000);
                $this->fail("{$label}: đáng lẽ phải từ chối");
            } catch (DocumentExtractionException $exception) {
                $this->assertSame(DocumentExtractionException::PDF_TOO_COMPLEX, $exception->errorCode, $label);
            }
        }
    }

    public function test_default_page_content_limit(): void
    {
        $this->assertSame(2 * 1024 * 1024, config('documents.extraction.pdf_max_page_content_bytes'));
    }

    private function assertExtractionError(string $code, string $contents): void
    {
        try {
            $this->extractor->extract($this->fixtureFile('bad.pdf', $contents), 100_000);
            $this->fail('Đáng lẽ phải ném DocumentExtractionException');
        } catch (DocumentExtractionException $exception) {
            $this->assertSame($code, $exception->errorCode);
            // Thông điệp an toàn: không lộ chi tiết của thư viện hay đường dẫn
            $this->assertStringNotContainsString('startxref', $exception->getMessage());
            $this->assertStringNotContainsString('fixtures', $exception->getMessage());
        }
    }
}
