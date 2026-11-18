<?php

namespace App\Services\Documents\Extraction;

/**
 * Bộ đệm văn bản UTF-8 có giới hạn số byte, giúp extractor dừng đọc sớm thay vì giữ toàn bộ
 * nội dung của tệp lớn trong bộ nhớ.
 */
final class TextBuffer
{
    private string $text = '';

    private int $bytes = 0;

    private bool $full = false;

    public function __construct(private readonly int $maxBytes) {}

    /**
     * Thêm văn bản; trả về false khi bộ đệm đã đầy (phần vượt quá bị bỏ, không cắt đôi ký tự).
     */
    public function append(string $chunk): bool
    {
        if ($this->full) {
            return false;
        }

        $remaining = $this->maxBytes - $this->bytes;
        if (strlen($chunk) > $remaining) {
            // mb_strcut không cắt giữa một ký tự nhiều byte
            $chunk = mb_strcut($chunk, 0, $remaining, 'UTF-8');
            $this->full = true;
        }

        $this->text .= $chunk;
        $this->bytes += strlen($chunk);

        return ! $this->full;
    }

    public function isFull(): bool
    {
        return $this->full;
    }

    public function toRawText(): RawText
    {
        return new RawText($this->text, $this->full);
    }
}
