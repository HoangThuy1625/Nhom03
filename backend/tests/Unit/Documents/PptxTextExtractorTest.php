<?php

namespace Tests\Unit\Documents;

use App\Exceptions\DocumentExtractionException;
use App\Services\Documents\Extraction\OfficeArchive;
use App\Services\Documents\Extraction\PptxTextExtractor;
use App\Services\Documents\Extraction\TextNormalizer;
use Tests\Support\DocumentFixtures;
use Tests\Support\WritesFixtureFiles;
use Tests\TestCase;

class PptxTextExtractorTest extends TestCase
{
    use WritesFixtureFiles;

    private PptxTextExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeDocumentDisk();
        $this->extractor = new PptxTextExtractor;
    }

    private function extractNormalized(string $pptx): string
    {
        $raw = $this->extractor->extract($this->fixtureFile('deck.pptx', $pptx), 100_000);

        return (new TextNormalizer)->normalize($raw->text);
    }

    public function test_reads_slides_in_presentation_order(): void
    {
        $pptx = DocumentFixtures::pptx(
            [['Slide A – Mở đầu'], ['Slide B', 'Ý thứ hai'], ['Slide C – Kết luận']],
            order: [2, 0, 1],
        );

        $this->assertSame(
            "Slide C – Kết luận\n\nSlide A – Mở đầu\n\nSlide B\nÝ thứ hai",
            $this->extractNormalized($pptx),
        );
    }

    public function test_falls_back_to_slide_number_order_when_relationships_are_missing(): void
    {
        $pptx = DocumentFixtures::pptx(
            [['Một'], ['Hai'], ['Ba']],
            order: [2, 1, 0],
            extraEntries: ['ppt/_rels/presentation.xml.rels' => null],
        );

        $this->assertSame("Một\n\nHai\n\nBa", $this->extractNormalized($pptx));
    }

    public function test_ignores_relationship_targets_outside_the_package(): void
    {
        $rels = '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId11" Type="slide" Target="../../../evil.xml"/>'
            .'<Relationship Id="rId12" Type="slide" Target="slides/slide2.xml"/></Relationships>';
        $pptx = DocumentFixtures::pptx([['Bị bỏ qua'], ['Hợp lệ']], extraEntries: ['ppt/_rels/presentation.xml.rels' => $rels]);

        $this->assertSame('Hợp lệ', $this->extractNormalized($pptx));
    }

    public function test_empty_presentation_returns_empty_text(): void
    {
        $this->assertSame('', $this->extractNormalized(DocumentFixtures::pptx([[], []])));
    }

    public function test_limits_number_of_slides_and_marks_truncated(): void
    {
        config(['documents.extraction.pptx_max_slides' => 2]);

        $raw = $this->extractor->extract(
            $this->fixtureFile('many.pptx', DocumentFixtures::pptx([['Một'], ['Hai'], ['Ba']])),
            100_000,
        );

        $this->assertTrue($raw->truncated);
        $this->assertSame("Một\n\nHai", (new TextNormalizer)->normalize($raw->text));
    }

    public function test_rejects_package_without_presentation_part(): void
    {
        $this->assertExtractionError(
            DocumentExtractionException::FILE_CORRUPTED,
            DocumentFixtures::pptx([['x']], extraEntries: ['ppt/presentation.xml' => null]),
        );
    }

    public function test_rejects_corrupted_zip(): void
    {
        $this->assertExtractionError(DocumentExtractionException::FILE_CORRUPTED, "PK\x03\x04hỏng");
    }

    public function test_rejects_malformed_slide_xml(): void
    {
        $this->assertExtractionError(
            DocumentExtractionException::FILE_CORRUPTED,
            DocumentFixtures::pptx([['x']], extraEntries: ['ppt/slides/slide1.xml' => '<p:sld><a:t>']),
        );
    }

    public function test_rejects_slides_exceeding_uncompressed_limit(): void
    {
        config(['documents.extraction.office_max_uncompressed_bytes' => 3_000]);

        $this->assertExtractionError(
            DocumentExtractionException::ARCHIVE_TOO_LARGE,
            DocumentFixtures::pptx([[str_repeat('b', 5_000)]]),
        );
    }

    public function test_fallback_reader_without_from_stream_gives_same_result(): void
    {
        $pptx = DocumentFixtures::pptx([['Slide A'], ['Slide B', 'Ý thứ hai'], ['Slide C']], order: [2, 0, 1]);
        $expected = $this->extractNormalized($pptx);

        OfficeArchive::$streamReaderAvailable = false; // mô phỏng môi trường không có XMLReader::fromStream
        try {
            $this->assertSame($expected, $this->extractNormalized($pptx));
            $this->assertSame("Slide C\n\nSlide A\n\nSlide B\nÝ thứ hai", $expected);
        } finally {
            OfficeArchive::$streamReaderAvailable = null;
        }
    }

    private function assertExtractionError(string $code, string $contents): void
    {
        try {
            $this->extractor->extract($this->fixtureFile('bad.pptx', $contents), 100_000);
            $this->fail('Đáng lẽ phải ném DocumentExtractionException');
        } catch (DocumentExtractionException $exception) {
            $this->assertSame($code, $exception->errorCode);
        }
    }
}
