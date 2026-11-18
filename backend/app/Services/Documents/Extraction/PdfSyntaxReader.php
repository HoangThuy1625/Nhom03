<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;

/**
 * Bộ đọc cú pháp PDF tối giản cho bước kiểm tra độ phức tạp (không phải parser đầy đủ).
 *
 * - Chỉ giữ khóa của TỪ ĐIỂN CẤP NGOÀI CÙNG; từ điển con, chuỗi "( )", chuỗi hex "< >" và comment "%"
 *   được đọc qua nhưng không bao giờ bị nhầm thành khóa của object.
 * - Nhận diện tham chiếu gián tiếp "N G R". Tên giữ nguyên dạng thô (không giải mã "#xx"), giống smalot.
 * - Giới hạn (vượt → pdf_too_complex): ngân sách byte quét, ngân sách phần tử cấu trúc dùng chung cho cả
 *   tệp (PdfElementBudget), độ sâu lồng, độ dài token tên/số/từ khóa, độ dài chuỗi.
 *
 * Giá trị trả về dạng mảng: ['name', 'FlateDecode'] | ['num', '12'] | ['ref', 5, 0] | ['array', list|null]
 * | ['dict', array<string, list<array>>|null] | ['string'] | ['keyword', 'stream'] | ['eof'] | ['other'].
 */
final class PdfSyntaxReader
{
    private const WHITESPACE = "\0\t\n\f\r ";

    private const DELIMITERS = '()<>[]{}/%';

    private readonly int $length;

    private bool $counting = true;

    public function __construct(
        private readonly string $data,
        private int $budget,
        private readonly PdfElementBudget $elements,
        private readonly int $maxDepth,
        private readonly int $maxTokenBytes,
        private readonly int $maxStringBytes,
    ) {
        $this->length = strlen($data);
    }

    public function length(): int
    {
        return $this->length;
    }

    /**
     * Đọc lại một giá trị đã được đếm ở lượt chính (giải tham chiếu gián tiếp) mà không đếm phần tử lần nữa.
     *
     * @return array{0: array, 1: int}
     */
    public function rereadValue(int $position): array
    {
        $this->counting = false;
        try {
            return $this->readValue($position);
        } finally {
            $this->counting = true;
        }
    }

    /**
     * Trừ ngân sách quét cho một đoạn [from, to) đã đọc.
     */
    public function charge(int $from, int $to): void
    {
        $this->budget -= max(0, $to - $from);
        if ($this->budget < 0) {
            throw DocumentExtractionException::tooComplex();
        }
    }

    public function skipWhitespace(int $position): int
    {
        $start = $position;
        while ($position < $this->length) {
            $position += strspn($this->data, self::WHITESPACE, $position);
            if ($position < $this->length && $this->data[$position] === '%') {
                $position += strcspn($this->data, "\r\n", $position);

                continue;
            }
            break;
        }
        $this->charge($start, $position);

        return $position;
    }

    /**
     * Đọc một giá trị PDF tại $position.
     *
     * @return array{0: array, 1: int} [giá trị, vị trí ngay sau giá trị]
     */
    public function readValue(int $position, int $depth = 0): array
    {
        if ($depth > $this->maxDepth) {
            throw DocumentExtractionException::tooComplex();
        }

        $position = $this->skipWhitespace($position);
        if ($position >= $this->length) {
            return [['eof'], $position];
        }

        $char = $this->data[$position];

        if ($char === '<' && ($this->data[$position + 1] ?? '') === '<') {
            return $this->readDictionary($position, $depth);
        }
        if ($char === '<') {
            $close = strpos($this->data, '>', $position + 1);
            $end = $close === false ? $this->length : $close + 1;
            $this->assertStringLength($end - $position);
            $this->charge($position, $end);

            return [['string'], $end];
        }
        if ($char === '(') {
            return $this->readLiteralString($position);
        }
        if ($char === '[') {
            return $this->readArray($position, $depth);
        }
        if ($char === '/') {
            $span = strcspn($this->data, self::WHITESPACE.self::DELIMITERS, $position + 1);
            $this->assertTokenLength($span);
            $this->charge($position, $position + 1 + $span);

            return [['name', substr($this->data, $position + 1, $span)], $position + 1 + $span];
        }
        if (str_contains(')>]{}', $char)) {
            $this->charge($position, $position + 1);

            return [['other'], $position + 1];
        }

        return $this->readToken($position);
    }

    /**
     * Số, tham chiếu "N G R", true/false/null hoặc từ khóa (stream, endobj...).
     *
     * @return array{0: array, 1: int}
     */
    private function readToken(int $position): array
    {
        $span = strcspn($this->data, self::WHITESPACE.self::DELIMITERS, $position);
        if ($span === 0) {
            $this->charge($position, $position + 1);

            return [['other'], $position + 1];
        }
        $this->assertTokenLength($span);
        $token = substr($this->data, $position, $span);
        $end = $position + $span;
        $this->charge($position, $end);

        if (ctype_digit($token)) {
            // Tham chiếu gián tiếp: số nguyên, số nguyên, "R"
            $second = $this->skipWhitespace($end);
            $secondSpan = strcspn($this->data, self::WHITESPACE.self::DELIMITERS, $second);
            if ($secondSpan > 0 && $secondSpan <= 10 && ctype_digit(substr($this->data, $second, $secondSpan))) {
                $marker = $this->skipWhitespace($second + $secondSpan);
                $afterMarker = $this->data[$marker + 1] ?? ' ';
                if (($this->data[$marker] ?? '') === 'R'
                    && (str_contains(self::WHITESPACE.self::DELIMITERS, $afterMarker))) {
                    // Số object quá lớn không thể là tham chiếu hợp lệ: giữ dạng chuỗi số, không ép kiểu tràn
                    return strlen($token) <= 10
                        ? [['ref', (int) $token, (int) substr($this->data, $second, $secondSpan)], $marker + 1]
                        : [['num', $token], $end];
                }
            }

            return [['num', $token], $end];
        }
        if (preg_match('/\A[+-]?(\d+\.?\d*|\.\d+)\z/', $token) === 1) {
            return [['num', $token], $end];
        }

        return [['keyword', $token], $end];
    }

    /**
     * @return array{0: array, 1: int}
     */
    private function readLiteralString(int $position): array
    {
        $cursor = $position + 1;
        $nesting = 1;
        while ($cursor < $this->length && $nesting > 0) {
            $cursor += strcspn($this->data, '()\\', $cursor);
            if ($cursor >= $this->length) {
                break;
            }
            $char = $this->data[$cursor];
            if ($char === '\\') {
                $cursor += 2;

                continue;
            }
            $nesting += $char === '(' ? 1 : -1;
            $cursor++;
            if ($cursor - $position > $this->maxStringBytes) {
                break; // dừng quét sớm; assertStringLength bên dưới sẽ từ chối
            }
        }
        $end = min($cursor, $this->length);
        $this->assertStringLength($end - $position);
        $this->charge($position, $end);

        return [['string'], $end];
    }

    /**
     * @return array{0: array, 1: int}
     */
    private function readArray(int $position, int $depth): array
    {
        $this->charge($position, $position + 1);
        $cursor = $position + 1;
        // Chỉ giữ phần tử của mảng là giá trị trực tiếp của từ điển cấp ngoài (vd: /Filter [...])
        $items = $depth <= 1 ? [] : null;

        while (true) {
            $cursor = $this->skipWhitespace($cursor);
            if ($cursor >= $this->length) {
                return [['array', $items], $cursor];
            }
            if ($this->data[$cursor] === ']') {
                $this->charge($cursor, $cursor + 1);

                return [['array', $items], $cursor + 1];
            }

            [$value, $next] = $this->readValue($cursor, $depth + 1);
            if ($this->isObjectBoundary($value)) {
                return [['array', $items], $cursor]; // mảng không đóng: dừng tại ranh giới object
            }
            $this->countElement();
            if ($items !== null) {
                $items[] = $value;
            }
            $cursor = $next;
        }
    }

    /**
     * Từ điển: ở cấp ngoài cùng (depth 0) trả về mọi khóa với danh sách giá trị (khóa trùng được giữ
     * theo thứ tự, vì smalot xử lý mọi lần xuất hiện của /Filter); từ điển con trả về null.
     *
     * @return array{0: array, 1: int}
     */
    private function readDictionary(int $position, int $depth): array
    {
        $this->charge($position, $position + 2);
        $cursor = $position + 2;
        $entries = $depth === 0 ? [] : null;

        while (true) {
            $cursor = $this->skipWhitespace($cursor);
            if ($cursor >= $this->length) {
                return [['dict', $entries], $cursor];
            }
            if ($this->data[$cursor] === '>' && ($this->data[$cursor + 1] ?? '') === '>') {
                $this->charge($cursor, $cursor + 2);

                return [['dict', $entries], $cursor + 2];
            }

            [$key, $afterKey] = $this->readValue($cursor, $depth + 1);
            if ($this->isObjectBoundary($key)) {
                return [['dict', $entries], $cursor]; // từ điển không đóng
            }
            $this->countElement();
            if ($key[0] !== 'name') {
                $cursor = $afterKey; // cú pháp lạ: bỏ qua token, không dùng làm khóa (vẫn đã được đếm)

                continue;
            }

            [$value, $afterValue] = $this->readValue($afterKey, $depth + 1);
            if ($this->isObjectBoundary($value)) {
                return [['dict', $entries], $afterKey];
            }
            if ($entries !== null) {
                $entries[$key[1]][] = $value;
            }
            $cursor = $afterValue;
        }
    }

    private function countElement(): void
    {
        if ($this->counting) {
            $this->elements->add();
        }
    }

    private function assertTokenLength(int $bytes): void
    {
        if ($bytes > $this->maxTokenBytes) {
            throw DocumentExtractionException::tooComplex();
        }
    }

    private function assertStringLength(int $bytes): void
    {
        if ($bytes > $this->maxStringBytes) {
            throw DocumentExtractionException::tooComplex();
        }
    }

    private function isObjectBoundary(array $value): bool
    {
        return $value[0] === 'eof'
            || ($value[0] === 'keyword' && in_array($value[1], ['stream', 'endstream', 'endobj', 'obj'], true));
    }
}
