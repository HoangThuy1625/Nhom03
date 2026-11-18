<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Extraction\PlainTextExtractor;
use Tests\Support\WritesFixtureFiles;
use Tests\TestCase;

class PlainTextExtractorTest extends TestCase
{
    use WritesFixtureFiles;

    private PlainTextExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeDocumentDisk();
        $this->extractor = new PlainTextExtractor;
    }

    public function test_reads_utf8_vietnamese(): void
    {
        $raw = $this->extractor->extract($this->fixtureFile('a.txt', "Ghi chú môn Cơ sở dữ liệu\nChương 4"), 10_000);

        $this->assertSame("Ghi chú môn Cơ sở dữ liệu\nChương 4", $raw->text);
        $this->assertFalse($raw->truncated);
    }

    public function test_strips_utf8_bom(): void
    {
        $raw = $this->extractor->extract($this->fixtureFile('bom.txt', "\xEF\xBB\xBFXin chào"), 10_000);

        $this->assertSame('Xin chào', $raw->text);
    }

    public function test_converts_utf16_with_bom(): void
    {
        $little = "\xFF\xFE".mb_convert_encoding('Học tập Ổn định', 'UTF-16LE', 'UTF-8');
        $big = "\xFE\xFF".mb_convert_encoding('Học tập Ổn định', 'UTF-16BE', 'UTF-8');

        $this->assertSame('Học tập Ổn định', $this->extractor->extract($this->fixtureFile('le.txt', $little), 10_000)->text);
        $this->assertSame('Học tập Ổn định', $this->extractor->extract($this->fixtureFile('be.txt', $big), 10_000)->text);
    }

    public function test_falls_back_to_windows_1252_for_invalid_utf8(): void
    {
        // "Café – résumé" mã hóa Windows-1252 (é = 0xE9, – = 0x96)
        $raw = $this->extractor->extract($this->fixtureFile('legacy.txt', "Caf\xE9 \x96 r\xE9sum\xE9"), 10_000);

        $this->assertSame('Café – résumé', $raw->text);
    }

    public function test_respects_byte_budget_without_breaking_characters(): void
    {
        $raw = $this->extractor->extract($this->fixtureFile('long.txt', str_repeat('Việt ', 1000)), 101);

        $this->assertTrue($raw->truncated);
        $this->assertLessThanOrEqual(101, strlen($raw->text));
        $this->assertTrue(mb_check_encoding($raw->text, 'UTF-8'));
        $this->assertStringStartsWith('Việt Việt', $raw->text);
    }

    public function test_does_not_read_whole_large_file(): void
    {
        // 6 MB nhưng ngân sách chỉ 1 KB: chỉ đọc phần đầu, đánh dấu bị cắt
        $raw = $this->extractor->extract($this->fixtureFile('big.txt', str_repeat("Dòng văn bản\n", 500_000)), 1024);

        $this->assertTrue($raw->truncated);
        $this->assertLessThanOrEqual(1024, strlen($raw->text));
    }

    public function test_empty_file_returns_empty_text(): void
    {
        $raw = $this->extractor->extract($this->fixtureFile('empty.txt', ''), 10_000);

        $this->assertSame('', $raw->text);
        $this->assertFalse($raw->truncated);
    }
}
