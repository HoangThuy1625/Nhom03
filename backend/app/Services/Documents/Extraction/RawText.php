<?php

namespace App\Services\Documents\Extraction;

/**
 * Văn bản thô do một extractor đọc được (chưa chuẩn hóa).
 * $truncated = true khi extractor dừng sớm vì đã đủ ngân sách byte.
 */
final readonly class RawText
{
    public function __construct(
        public string $text,
        public bool $truncated,
    ) {}
}
