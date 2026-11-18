<?php

namespace Tests\Unit\Documents;

use App\Exceptions\DocumentExtractionException;
use App\Services\Documents\Extraction\DocxTextExtractor;
use App\Services\Documents\Extraction\ExtractionDeadline;
use App\Services\Documents\Extraction\OfficeArchive;
use App\Services\Documents\Extraction\TextNormalizer;
use Tests\Support\DocumentFixtures;
use Tests\Support\WritesFixtureFiles;
use Tests\TestCase;

class DocxTextExtractorTest extends TestCase
{
    use WritesFixtureFiles;

    private DocxTextExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeDocumentDisk();
        $this->extractor = new DocxTextExtractor;
    }

    private function extractNormalized(string $docx): string
    {
        $raw = $this->extractor->extract($this->fixtureFile('doc.docx', $docx), 100_000);

        return (new TextNormalizer)->normalize($raw->text);
    }

    public function test_reads_paragraphs_line_breaks_tabs_and_tables_in_order(): void
    {
        $docx = DocumentFixtures::docx([
            'Chương 4: Cơ sở dữ liệu',
            "Dòng một\nDòng hai",
            "Cột A\tCột B",
            [['Khóa', 'Ý nghĩa'], ['PK', 'Khóa chính']],
            'Kết luận',
        ]);

        $this->assertSame(
            "Chương 4: Cơ sở dữ liệu\nDòng một\nDòng hai\nCột A Cột B\nKhóa Ý nghĩa\nPK Khóa chính\nKết luận",
            $this->extractNormalized($docx),
        );
    }

    public function test_ignores_deleted_tracked_text_and_tab_stop_definitions(): void
    {
        $text = $this->extractNormalized(DocumentFixtures::docx(['Nội dung']));

        $this->assertSame('Nội dung', $text);
        $this->assertStringNotContainsString('DA XOA', $text);
    }

    public function test_document_without_text_returns_empty(): void
    {
        $this->assertSame('', $this->extractNormalized(DocumentFixtures::docx([])));
    }

    public function test_marks_truncated_when_budget_is_reached(): void
    {
        $docx = DocumentFixtures::docx(array_fill(0, 200, 'Đoạn văn khá dài để vượt ngân sách'));

        $raw = $this->extractor->extract($this->fixtureFile('long.docx', $docx), 200);

        $this->assertTrue($raw->truncated);
        $this->assertLessThanOrEqual(200, strlen($raw->text));
        $this->assertTrue(mb_check_encoding($raw->text, 'UTF-8'));
    }

    public function test_rejects_file_that_is_not_a_zip(): void
    {
        $this->assertExtractionError(DocumentExtractionException::FILE_CORRUPTED, 'đây không phải zip');
    }

    public function test_rejects_zip_without_main_document_part(): void
    {
        $this->assertExtractionError(
            DocumentExtractionException::FILE_CORRUPTED,
            DocumentFixtures::zip(['[Content_Types].xml' => '<Types/>']),
        );
    }

    public function test_rejects_malformed_xml(): void
    {
        $this->assertExtractionError(
            DocumentExtractionException::FILE_CORRUPTED,
            DocumentFixtures::docx(['x'], ['word/document.xml' => '<w:document xmlns:w="x"><w:body><w:p>']),
        );
    }

    public function test_rejects_archive_whose_uncompressed_size_exceeds_limit(): void
    {
        config(['documents.extraction.office_max_uncompressed_bytes' => 2_000]);

        // XML nén rất tốt: tệp nhỏ nhưng giải nén vượt giới hạn (mô phỏng zip bomb)
        $this->assertExtractionError(
            DocumentExtractionException::ARCHIVE_TOO_LARGE,
            DocumentFixtures::docx([str_repeat('a', 10_000)]),
        );
    }

    public function test_rejects_archive_with_too_many_xml_nodes(): void
    {
        config(['documents.extraction.office_max_xml_nodes' => 50]);

        $this->assertExtractionError(
            DocumentExtractionException::ARCHIVE_TOO_LARGE,
            DocumentFixtures::docx(array_fill(0, 30, 'đoạn')),
        );
    }

    public function test_rejects_archive_with_too_many_entries(): void
    {
        config(['documents.extraction.office_max_entries' => 3]);

        $this->assertExtractionError(
            DocumentExtractionException::ARCHIVE_TOO_LARGE,
            DocumentFixtures::docx(['x'], ['a.xml' => '<a/>', 'b.xml' => '<b/>']),
        );
    }

    public function test_does_not_expand_external_entities(): void
    {
        $secretPath = $this->fixtureFile('secret.txt', 'NOI-DUNG-BI-MAT');
        $uri = 'file:///'.str_replace('\\', '/', $secretPath);
        $document = '<?xml version="1.0"?><!DOCTYPE w:document [<!ENTITY xxe SYSTEM "'.$uri.'">]>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body><w:p><w:r><w:t>Trước &xxe; sau</w:t></w:r></w:p></w:body></w:document>';

        try {
            $text = $this->extractNormalized(DocumentFixtures::docx([], ['word/document.xml' => $document]));
        } catch (DocumentExtractionException) {
            $text = '';
        }

        $this->assertStringNotContainsString('NOI-DUNG-BI-MAT', $text);
    }

    public function test_fallback_reader_without_from_stream_gives_same_result(): void
    {
        $docx = DocumentFixtures::docx(['Chương 4: Cơ sở dữ liệu', [['Khóa', 'Ý nghĩa']], 'Kết luận']);
        $expected = $this->extractNormalized($docx);

        OfficeArchive::$streamReaderAvailable = false; // mô phỏng môi trường không có XMLReader::fromStream
        try {
            $this->assertSame($expected, $this->extractNormalized($docx));
            $this->assertExtractionError(DocumentExtractionException::FILE_CORRUPTED, 'đây không phải zip');
            $this->assertExtractionError(
                DocumentExtractionException::FILE_CORRUPTED,
                DocumentFixtures::docx(['x'], ['word/document.xml' => '<w:document xmlns:w="x"><w:body><w:p>']),
            );
        } finally {
            OfficeArchive::$streamReaderAvailable = null;
        }
    }

    public function test_deadline_stops_long_xml_walk(): void
    {
        $path = $this->fixtureFile('long.docx', DocumentFixtures::docx(array_fill(0, 3_000, 'đoạn văn')));

        try {
            $this->extractor->extract($path, 100_000, ExtractionDeadline::afterSeconds(0));
            $this->fail('Đáng lẽ phải dừng vì hết thời gian');
        } catch (DocumentExtractionException $exception) {
            $this->assertSame(DocumentExtractionException::RESOURCE_LIMIT, $exception->errorCode);
        }
    }

    private function assertExtractionError(string $code, string $contents): void
    {
        try {
            $this->extractor->extract($this->fixtureFile('bad.docx', $contents), 100_000);
            $this->fail('Đáng lẽ phải ném DocumentExtractionException');
        } catch (DocumentExtractionException $exception) {
            $this->assertSame($code, $exception->errorCode);
            $this->assertStringNotContainsString('fixtures', $exception->getMessage());
        }
    }
}
