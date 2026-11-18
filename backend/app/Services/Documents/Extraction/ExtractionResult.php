<?php

namespace App\Services\Documents\Extraction;

/**
 * Kết quả trích xuất cuối cùng, sẵn sàng lưu vào documents.content.
 *  - completed: có văn bản ($text khác rỗng).
 *  - empty: không có (hoặc quá ít) văn bản, ví dụ PDF scan; $text = ''.
 */
final readonly class ExtractionResult
{
    public const COMPLETED = 'completed';

    public const EMPTY = 'empty';

    private function __construct(
        public string $status,
        public string $text,
        public int $chars,
        public bool $truncated,
    ) {}

    public static function completed(string $text, bool $truncated): self
    {
        return new self(self::COMPLETED, $text, mb_strlen($text, 'UTF-8'), $truncated);
    }

    public static function empty(): self
    {
        return new self(self::EMPTY, '', 0, false);
    }

    public function isEmpty(): bool
    {
        return $this->status === self::EMPTY;
    }
}
