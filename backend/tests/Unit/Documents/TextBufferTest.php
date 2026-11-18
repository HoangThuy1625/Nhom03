<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Extraction\TextBuffer;
use PHPUnit\Framework\TestCase;

class TextBufferTest extends TestCase
{
    public function test_never_cuts_a_multibyte_character_in_half(): void
    {
        // "ệ" chiếm 3 byte: ngân sách 4 hoặc 5 byte chỉ chứa trọn 1 ký tự
        foreach ([4, 5] as $maxBytes) {
            $buffer = new TextBuffer($maxBytes);

            $this->assertFalse($buffer->append('ệệệ'));
            $raw = $buffer->toRawText();

            $this->assertSame('ệ', $raw->text, "maxBytes={$maxBytes}");
            $this->assertTrue($raw->truncated);
        }
    }

    public function test_stops_accepting_text_once_full(): void
    {
        $buffer = new TextBuffer(6);

        $this->assertTrue($buffer->append('abc'));
        $this->assertTrue($buffer->append('def'));
        $this->assertFalse($buffer->isFull());
        $this->assertFalse($buffer->append('g'));
        $this->assertFalse($buffer->append('h'));

        $this->assertSame('abcdef', $buffer->toRawText()->text);
        $this->assertTrue($buffer->toRawText()->truncated);
    }
}
