<?php

namespace App\Services\Documents\Extraction;

use Normalizer;

/**
 * Chuẩn hóa văn bản trích xuất trước khi lưu/gửi AI:
 * UTF-8 hợp lệ, Unicode NFC (tiếng Việt dựng sẵn), bỏ ký tự điều khiển/vô hình,
 * gộp khoảng trắng, chuẩn hóa xuống dòng.
 */
class TextNormalizer
{
    public function normalize(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // 1. Byte không hợp lệ UTF-8 được thay bằng "?" thay vì làm hỏng cả chuỗi
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }

        // 2. NFC: "e" + dấu kết hợp → "ẹ" dựng sẵn (PDF hay xuất dạng tổ hợp)
        if (! Normalizer::isNormalized($text, Normalizer::FORM_C)) {
            $text = Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
        }

        // 3. Mọi kiểu xuống dòng/ngắt trang → \n
        $text = str_replace(["\r\n", "\r", "\f", "\v"], "\n", $text);
        $text = preg_replace('/[\x{2028}\x{2029}\x{0085}]/u', "\n", $text) ?? $text;

        // 4. Bỏ ký tự điều khiển (giữ \t, \n), ký tự vô hình và soft hyphen
        $text = preg_replace(
            '/[\x{0000}-\x{0008}\x{000E}-\x{001F}\x{007F}-\x{0084}\x{0086}-\x{009F}\x{00AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u',
            '',
            $text,
        ) ?? $text;

        // 5. Gộp khoảng trắng ngang (tab, khoảng trắng không ngắt, khoảng trắng Unicode)
        $text = preg_replace('/[\t \x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]+/u', ' ', $text) ?? $text;

        // 6. Bỏ khoảng trắng quanh xuống dòng, tối đa một dòng trống liên tiếp
        $text = str_replace([" \n", "\n "], "\n", $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * Cắt văn bản còn tối đa $maxChars ký tự, ưu tiên cắt ở cuối đoạn hoặc cuối từ.
     *
     * @return array{0: string, 1: bool} [văn bản, đã bị cắt hay chưa]
     */
    public function truncate(string $text, int $maxChars): array
    {
        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return [$text, false];
        }

        $cut = mb_substr($text, 0, $maxChars, 'UTF-8');

        $paragraphEnd = mb_strrpos($cut, "\n", 0, 'UTF-8');
        if ($paragraphEnd !== false && $paragraphEnd >= (int) ($maxChars * 0.9)) {
            return [rtrim(mb_substr($cut, 0, $paragraphEnd, 'UTF-8')), true];
        }

        $wordEnd = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($wordEnd !== false && $wordEnd >= (int) ($maxChars * 0.98)) {
            return [rtrim(mb_substr($cut, 0, $wordEnd, 'UTF-8')), true];
        }

        return [rtrim($cut), true];
    }

    /**
     * Số chữ cái (mọi ngôn ngữ) – dùng để nhận biết tài liệu không có văn bản.
     */
    public function letterCount(string $text): int
    {
        return (int) preg_match_all('/\p{L}/u', $text);
    }
}
