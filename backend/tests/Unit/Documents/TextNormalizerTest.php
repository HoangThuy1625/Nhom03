<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Extraction\TextNormalizer;
use Tests\TestCase;

class TextNormalizerTest extends TestCase
{
    private TextNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->normalizer = new TextNormalizer;
    }

    public function test_normalizes_line_breaks_and_whitespace(): void
    {
        $input = "  Dòng 1\r\nDòng\t\t2\u{00A0}\u{00A0}có  khoảng   trắng\rDòng 3\fTrang mới\n\n\n\n\nĐoạn cuối   ";

        $this->assertSame(
            "Dòng 1\nDòng 2 có khoảng trắng\nDòng 3\nTrang mới\n\nĐoạn cuối",
            $this->normalizer->normalize($input),
        );
    }

    public function test_removes_control_and_invisible_characters_but_keeps_vietnamese(): void
    {
        $input = "\u{FEFF}Cơ\u{0000} sở\u{0007} dữ\u{200B} liệu\u{00AD}\u{0085}quan hệ\u{001B}";

        $this->assertSame("Cơ sở dữ liệu\nquan hệ", $this->normalizer->normalize($input));
    }

    public function test_composes_decomposed_vietnamese_to_nfc(): void
    {
        // "Việt" viết dạng tổ hợp: e + dấu nặng (U+0323) + dấu mũ (U+0302)
        $decomposed = "Vie\u{0323}\u{0302}t Nam";

        $normalized = $this->normalizer->normalize($decomposed);

        $this->assertSame('Việt Nam', $normalized);
        $this->assertSame(8, mb_strlen($normalized));
    }

    public function test_replaces_invalid_utf8_bytes(): void
    {
        $normalized = $this->normalizer->normalize("Hợp lệ \xC3\x28 và \xFF kết thúc");

        $this->assertTrue(mb_check_encoding($normalized, 'UTF-8'));
        $this->assertStringStartsWith('Hợp lệ', $normalized);
        $this->assertStringEndsWith('kết thúc', $normalized);
    }

    public function test_empty_and_whitespace_only_input(): void
    {
        $this->assertSame('', $this->normalizer->normalize(''));
        $this->assertSame('', $this->normalizer->normalize(" \n\t\r\n\u{00A0}\f "));
    }

    public function test_truncate_keeps_text_within_limit(): void
    {
        [$text, $truncated] = $this->normalizer->truncate('Ngắn gọn', 100);

        $this->assertSame('Ngắn gọn', $text);
        $this->assertFalse($truncated);
    }

    public function test_truncate_prefers_paragraph_boundary(): void
    {
        $text = str_repeat('a', 95)."\n".str_repeat('b', 50);

        [$cut, $truncated] = $this->normalizer->truncate($text, 100);

        $this->assertTrue($truncated);
        $this->assertSame(str_repeat('a', 95), $cut);
    }

    public function test_truncate_prefers_word_boundary_then_hard_cut(): void
    {
        [$atWord, $truncated] = $this->normalizer->truncate(str_repeat('ừ', 99).' tiếp', 100);
        $this->assertTrue($truncated);
        $this->assertSame(str_repeat('ừ', 99), $atWord);

        [$hard] = $this->normalizer->truncate(str_repeat('ữ', 150), 100);
        $this->assertSame(100, mb_strlen($hard));
        $this->assertTrue(mb_check_encoding($hard, 'UTF-8'));
    }

    public function test_letter_count_ignores_digits_and_punctuation(): void
    {
        $this->assertSame(0, $this->normalizer->letterCount('12 - 34 . 56 !!!'));
        $this->assertSame(9, $this->normalizer->letterCount('Tiếng Việt 2026 ... 3'));
        $this->assertSame(4, $this->normalizer->letterCount('数据 ab'));
    }
}
