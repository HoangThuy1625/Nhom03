<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;

/**
 * TXT: chỉ đọc tối đa $maxBytes byte đầu (không nạp cả tệp 20 MB), nhận biết BOM UTF-8/UTF-16,
 * tệp không phải UTF-8 hợp lệ được hiểu là Windows-1252.
 */
class PlainTextExtractor implements TextExtractor
{
    public function extract(string $path, int $maxBytes, ?ExtractionDeadline $deadline = null): RawText
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw DocumentExtractionException::fileMissing();
        }

        try {
            // UTF-16 cần gấp đôi số byte cho cùng lượng ký tự; +4 để còn chỗ cho BOM
            $readLimit = $maxBytes * 2 + 4;
            $data = stream_get_contents($handle, $readLimit + 1);
        } finally {
            fclose($handle);
        }

        if ($data === false) {
            throw DocumentExtractionException::corrupted();
        }

        $readTruncated = strlen($data) > $readLimit;
        if ($readTruncated) {
            $data = substr($data, 0, $readLimit);
        }

        $text = $this->toUtf8($data, $readTruncated);

        $buffer = new TextBuffer($maxBytes);
        $buffer->append($text);
        $raw = $buffer->toRawText();

        return new RawText($raw->text, $raw->truncated || $readTruncated);
    }

    private function toUtf8(string $data, bool $truncated): string
    {
        if (str_starts_with($data, "\xEF\xBB\xBF")) {
            $data = substr($data, 3);
        } elseif (str_starts_with($data, "\xFF\xFE") || str_starts_with($data, "\xFE\xFF")) {
            $encoding = $data[0] === "\xFF" ? 'UTF-16LE' : 'UTF-16BE';
            $data = substr($data, 2);
            if (strlen($data) % 2 === 1) {
                $data = substr($data, 0, -1);
            }

            return mb_convert_encoding($data, 'UTF-8', $encoding);
        }

        if ($truncated) {
            $data = self::dropIncompleteUtf8Tail($data);
        }

        if (mb_check_encoding($data, 'UTF-8')) {
            return $data;
        }

        return mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
    }

    /**
     * Bỏ ký tự UTF-8 nhiều byte bị cắt dở ở cuối phần đã đọc (nếu có).
     */
    private static function dropIncompleteUtf8Tail(string $data): string
    {
        $length = strlen($data);

        for ($back = 1; $back <= min(4, $length); $back++) {
            $byte = ord($data[$length - $back]);
            if (($byte & 0xC0) === 0x80) {
                continue; // byte tiếp nối, lùi tiếp để tìm byte đầu ký tự
            }

            $needed = match (true) {
                $byte >= 0xF0 => 4,
                $byte >= 0xE0 => 3,
                $byte >= 0xC0 => 2,
                default => 1,
            };

            return $needed > $back ? substr($data, 0, $length - $back) : $data;
        }

        return $data;
    }
}
