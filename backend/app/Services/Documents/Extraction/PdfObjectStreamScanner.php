<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;

/**
 * Phân tích nội dung ĐÃ GIẢI NÉN của một object stream (/Type /ObjStm), giới hạn kích thước trước khi gọi.
 *
 * Chỉ mục: mô phỏng Parser::getObjectStreamIndex() của smalot/pdfparser 2.13.1:
 *  - smalot đọc chuỗi cặp "số-object offset" liên tiếp từ ĐẦU nội dung (regex \G[\s\0]*(\d+)[\s\0]+(\d+)[\s\0]*);
 *  - smalot chỉ dùng /First khi các điều kiện của nó thỏa; ngược lại dùng TOÀN BỘ chuỗi cặp. Khi /N khai báo
 *    nhỏ nhưng chuỗi cặp dài, smalot tạo nhiều object hơn /N (đường vượt giới hạn H-B).
 * Quy tắc an toàn:
 *  - /N hoặc /First thiếu, không phải số trực tiếp → từ chối.
 *  - Vùng /First không phải đúng /N cặp số liên tiếp → chỉ mục không nhất quán → từ chối.
 *  - Số object = max(/N, số cặp trong vùng /First, số cặp liên tiếp từ đầu nội dung) – cận trên của số
 *    object smalot có thể tạo ở cả hai nhánh.
 * Thân object: đọc tuần tự bằng PdfSyntaxReader với CÙNG ngân sách phần tử của cả tệp; đếm trang theo
 * PdfObjectType (mọi lần xuất hiện /Type).
 */
final class PdfObjectStreamScanner
{
    /** \s của PCRE (gồm \v) và ký tự NUL, như regex của smalot */
    private const WHITESPACE = "\0\t\n\x0B\f\r ";

    private const DIGITS = '0123456789';

    /**
     * @return array{objects: int, pages: int}
     *
     * @throws DocumentExtractionException
     */
    public static function analyze(
        string $content,
        ?int $declaredObjects,
        ?int $firstOffset,
        int $maxObjects,
        PdfElementBudget $elements,
        int $maxDepth,
        int $maxTokenBytes,
        int $maxStringBytes,
    ): array {
        if ($declaredObjects === null || $firstOffset === null) {
            throw DocumentExtractionException::tooComplex();
        }

        // Toàn bộ chuỗi cặp liên tiếp: đúng số object smalot tạo khi bỏ qua /First. Lưu ý: với ObjStm hợp lệ,
        // /First thường BẰNG độ dài chuỗi cặp nên smalot (getObjectStreamInteger(..., $length - 1)) coi /First
        // không dùng được và đi nhánh này – vì vậy nhánh này là bình thường, không phải dấu hiệu bất thường.
        [$allPairs] = self::leadingPairs($content, strlen($content), $maxObjects);

        // Vùng /First phải là đúng /N cặp số, không có gì khác (giống điều kiện smalot dùng /First)
        [$pairsBeforeFirst, $prefixLength] = self::leadingPairs($content, $firstOffset, $maxObjects);
        if ($prefixLength !== $firstOffset || $pairsBeforeFirst !== $declaredObjects) {
            throw DocumentExtractionException::tooComplex();
        }

        $objects = max($declaredObjects, $pairsBeforeFirst, $allPairs);
        if ($objects > $maxObjects) {
            throw DocumentExtractionException::tooComplex();
        }

        return ['objects' => $objects, 'pages' => self::countPages(
            $content, $firstOffset, $elements, $maxDepth, $maxTokenBytes, $maxStringBytes,
        )];
    }

    /**
     * Số cặp "số số" liên tiếp từ đầu $content (trong $limit byte đầu) và độ dài chuỗi cặp đó.
     * Dừng sớm khi vượt $maxObjects (không cần đếm tiếp).
     *
     * @return array{0: int, 1: int}
     */
    private static function leadingPairs(string $content, int $limit, int $maxObjects): array
    {
        $pairs = 0;
        $position = 0;
        $limit = min($limit, strlen($content));

        while (true) {
            $cursor = $position + strspn($content, self::WHITESPACE, $position, max(0, $limit - $position));
            $firstDigits = strspn($content, self::DIGITS, $cursor, max(0, $limit - $cursor));
            if ($firstDigits === 0) {
                break;
            }
            $cursor += $firstDigits;
            $gap = strspn($content, self::WHITESPACE, $cursor, max(0, $limit - $cursor));
            if ($gap === 0) {
                break;
            }
            $cursor += $gap;
            $secondDigits = strspn($content, self::DIGITS, $cursor, max(0, $limit - $cursor));
            if ($secondDigits === 0) {
                break;
            }
            $cursor += $secondDigits;
            $cursor += strspn($content, self::WHITESPACE, $cursor, max(0, $limit - $cursor));

            $pairs++;
            $position = $cursor;
            if ($pairs > $maxObjects) {
                throw DocumentExtractionException::tooComplex();
            }
        }

        return [$pairs, $position];
    }

    private static function countPages(
        string $content,
        int $firstOffset,
        PdfElementBudget $elements,
        int $maxDepth,
        int $maxTokenBytes,
        int $maxStringBytes,
    ): int {
        $reader = new PdfSyntaxReader($content, 3 * strlen($content) + 1024 * 1024, $elements, $maxDepth, $maxTokenBytes, $maxStringBytes);
        $pages = 0;
        $position = $firstOffset;
        $length = strlen($content);

        while ($position < $length) {
            [$value, $next] = $reader->readValue($position);
            if ($value[0] === 'eof') {
                break;
            }
            if ($value[0] === 'dict' && $value[1] !== null && PdfObjectType::resolve($value[1]) === 'Page') {
                $pages++;
            }
            $position = max($next, $position + 1);
        }

        return $pages;
    }
}
