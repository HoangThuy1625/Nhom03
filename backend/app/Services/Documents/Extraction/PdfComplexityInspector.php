<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;
use App\Models\Document;
use Smalot\PdfParser\RawData\FilterHelper;
use Throwable;

/**
 * Kiểm tra độ phức tạp của PDF TRƯỚC khi smalot/pdfparser phân tích. smalot giữ mọi object, mọi phần tử
 * cấu trúc và mọi stream đã giải nén trong RAM, nên bộ nhớ tăng theo số object, số phần tử, số trang và dữ
 * liệu giải nén – không theo dung lượng tệp. Vượt một giới hạn → DocumentExtractionException::tooComplex().
 *
 * Nguyên tắc: bộ đếm KHÔNG được thấp hơn những gì smalot (2.13.1) thực sự tạo ra; chỗ không xác định an toàn
 * thì từ chối.
 * - Từ điển object được đọc bằng PdfSyntaxReader (đúng cấp ngoài cùng, bỏ qua chuỗi/comment/từ điển con).
 * - Phần tử cấu trúc (phần tử mảng, cặp khóa–giá trị từ điển, mọi cấp lồng, cả trong /ObjStm) đếm trên MỘT
 *   ngân sách chung cho cả tệp (PdfElementBudget); kèm giới hạn độ sâu lồng và độ dài token/chuỗi.
 * - /Type cho trang và /ObjStm: xét mọi lần xuất hiện (PdfObjectType) vì smalot dùng lần CUỐI; mâu thuẫn → từ
 *   chối. Bỏ qua dữ liệu ảnh: dùng lần xuất hiện ĐẦU của /Type, /Subtype – đúng điều kiện bỏ qua ảnh của smalot.
 * - /ObjStm: giải nén bằng chính FilterHelper của smalot (sau khi đã đo, tối đa pdf_max_object_stream_bytes)
 *   rồi phân tích chỉ mục và thân object (PdfObjectStreamScanner); chỉ mục không nhất quán → từ chối.
 * - Phạm vi stream mô phỏng smalot: chỉ dùng /Length dạng số, rồi tìm "endstream" từ vị trí đó.
 *   /Length gián tiếp giải được và dài hơn → mở rộng phạm vi đo (chỉ làm số đo lớn hơn).
 * - /Filter gián tiếp được giải theo MỌI phiên bản của object được tham chiếu và lấy kết quả lớn nhất;
 *   không giải được → từ chối.
 * - Chỉ các bộ lọc smalot hỗ trợ được áp dụng, theo đúng thứ tự (bộ lọc khác: smalot giữ nguyên dữ liệu).
 * - FlateDecode đếm theo luồng cả zlib (gzuncompress) và raw deflate từ byte thứ 2 (cách dự phòng của smalot);
 *   lấy giá trị lớn nhất, tối thiểu bằng dung lượng gốc. Không giữ dữ liệu giải nén trong RAM.
 * - Chuỗi bộ lọc không đo trực tiếp được → cận trên theo mức trần giải nén mỗi stream của smalot.
 * - Số object = mọi header "N G obj" (kể cả bản cũ của incremental update và header nằm trong dữ liệu stream –
 *   đếm thừa theo hướng an toàn) + số object của mỗi /ObjStm.
 * - Số trang = số object khác nhau là trang + số trang trong /ObjStm.
 */
class PdfComplexityInspector
{
    private const CHUNK_BYTES = 4096;

    private const OBJECT_HEADER = '/(\d++)\s++(\d++)\s++obj/i';

    /** Bộ lọc smalot giải được (RawData\FilterHelper::getAvailableFilters) */
    private const SMALOT_FILTERS = ['ASCIIHexDecode', 'ASCII85Decode', 'LZWDecode', 'FlateDecode', 'RunLengthDecode'];

    private const ASCII_FILTERS = ['ASCIIHexDecode', 'ASCII85Decode'];

    private const MAX_PREFIX_INPUT_BYTES = 1024 * 1024;

    private const MAX_FILTER_CHAINS = 16;

    /** Số nguyên trực tiếp tối đa 9 chữ số – tránh tràn số khi ép kiểu */
    private const MAX_INTEGER_DIGITS = 9;

    private int $maxPages;

    private int $maxDecodedBytes;

    private int $maxObjects;

    private int $decodeCap;

    private int $maxDepth;

    private int $maxTokenBytes;

    private int $maxStringBytes;

    private int $maxObjectStreamBytes;

    private int $decodedBytes = 0;

    private int $objects = 0;

    private int $objectStreamPages = 0;

    /** @var array<int, true> Số object là trang ở cấp ngoài */
    private array $pageObjects = [];

    /** @var array<int, list<int>> Số object → vị trí ngay sau "obj" của mọi phiên bản */
    private array $occurrences = [];

    private string $data = '';

    private ?PdfSyntaxReader $reader = null;

    private ?PdfElementBudget $elements = null;

    private ?ExtractionDeadline $deadline = null;

    /**
     * @return array{pages: int, decoded_bytes: int, objects: int, elements: int} Số liệu đã đếm (kiểm thử/đo đạc)
     *
     * @throws DocumentExtractionException
     */
    public function inspect(string $path, ?ExtractionDeadline $deadline = null): array
    {
        $this->maxPages = (int) config('documents.extraction.pdf_max_pages');
        $this->maxDecodedBytes = (int) config('documents.extraction.pdf_max_decoded_bytes');
        $this->maxObjects = (int) config('documents.extraction.pdf_max_objects');
        $this->decodeCap = (int) config('documents.extraction.pdf_decode_memory_limit');
        $this->maxDepth = (int) config('documents.extraction.pdf_max_nesting_depth');
        $this->maxTokenBytes = (int) config('documents.extraction.pdf_max_token_bytes');
        $this->maxStringBytes = (int) config('documents.extraction.pdf_max_string_bytes');
        $this->maxObjectStreamBytes = (int) config('documents.extraction.pdf_max_object_stream_bytes');
        $this->elements = new PdfElementBudget((int) config('documents.extraction.pdf_max_structure_elements'));
        $this->decodedBytes = 0;
        $this->objects = 0;
        $this->objectStreamPages = 0;
        $this->pageObjects = [];
        $this->occurrences = [];
        $this->deadline = $deadline;

        try {
            $this->scan($path);

            return [
                'pages' => $this->totalPages(),
                'decoded_bytes' => $this->decodedBytes,
                'objects' => $this->objects,
                'elements' => $this->elements->used(),
            ];
        } catch (DocumentExtractionException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw DocumentExtractionException::corrupted($exception);
        } finally {
            // Giải phóng bản sao tệp trước khi smalot nạp tệp lần nữa (không cộng dồn bộ nhớ)
            $this->data = '';
            $this->reader = null;
            $this->occurrences = [];
        }
    }

    private function scan(string $path): void
    {
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            throw DocumentExtractionException::corrupted();
        }
        // Lớn hơn giới hạn upload thì không thể là tệp hợp lệ của hệ thống
        if ($size > Document::MAX_FILE_SIZE_KB * 1024) {
            throw DocumentExtractionException::tooComplex();
        }

        $this->data = (string) file_get_contents($path);
        if (! str_contains(substr($this->data, 0, 1024), '%PDF-')) {
            throw DocumentExtractionException::corrupted();
        }
        $this->reader = $this->newReader($this->data, 3 * $size + 4 * 1024 * 1024);

        // 1. Đếm nhanh mọi header object trước khi đọc chi tiết
        $this->objects = (int) preg_match_all(self::OBJECT_HEADER, $this->data);
        $this->assertObjectsWithinLimit($this->objects);

        // 2. Đọc từng object; stream có /Filter hoặc /Length gián tiếp được đo sau khi đã biết vị trí mọi object
        $deferred = [];
        $offset = 0;
        $visited = 0;
        while (preg_match(self::OBJECT_HEADER, $this->data, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            if (strlen($match[1][0]) > self::MAX_INTEGER_DIGITS) {
                throw DocumentExtractionException::tooComplex(); // số object vô lý: không thể là PDF hợp lệ
            }
            $number = (int) $match[1][0];
            $bodyStart = $match[0][1] + strlen($match[0][0]);
            $offset = $bodyStart;
            $this->occurrences[$number][] = $bodyStart;

            if (++$visited % 64 === 0) {
                $this->deadline?->check();
            }

            [$value, $afterValue] = $this->reader->readValue($bodyStart);
            if ($value[0] !== 'dict' || $value[1] === null) {
                continue;
            }
            $dictionary = $value[1];

            if (PdfObjectType::resolve($dictionary) === 'Page') {
                $this->pageObjects[$number] = true;
                $this->assertPagesWithinLimit($this->totalPages());
            }

            $range = $this->streamRange($afterValue, $dictionary);
            if ($range === null) {
                continue;
            }

            if ($this->hasIndirect($dictionary, 'Filter') || $this->hasIndirect($dictionary, 'Length')) {
                $deferred[] = [$range, $dictionary];

                continue;
            }

            $this->commit($this->measure($range[0], $range[1], $dictionary, $this->directFilters($dictionary)));
        }

        foreach ($deferred as [$range, $dictionary]) {
            $this->deadline?->check();
            $range = $this->extendByIndirectLength($range, $dictionary);
            $best = [0, 0, 0];
            foreach ($this->resolveFilterChains($dictionary) as $index => $filters) {
                // Nhiều chuỗi bộ lọc cho cùng một stream: phần tử trong ObjStm chỉ đếm một lần vào ngân sách chung
                $result = $this->measure($range[0], $range[1], $dictionary, $filters, countElements: $index === 0);
                $best = [max($best[0], $result[0]), max($best[1], $result[1]), max($best[2], $result[2])];
            }
            $this->commit($best);
        }
    }

    private function newReader(string $data, int $scanBudget): PdfSyntaxReader
    {
        return new PdfSyntaxReader($data, $scanBudget, $this->elements, $this->maxDepth, $this->maxTokenBytes, $this->maxStringBytes);
    }

    /**
     * Phạm vi dữ liệu stream theo đúng cách smalot đọc (RawDataParser::getRawObject):
     * "stream" + " *\r?\n", /Length dạng số làm điểm bắt đầu tìm "endstream", cắt theo /Length nếu ngắn hơn.
     *
     * @return array{0: int, 1: int}|null null khi smalot không đọc được dữ liệu stream (không tốn RAM)
     */
    private function streamRange(int $afterValue, array $dictionary): ?array
    {
        $position = $this->reader->skipWhitespace($afterValue);
        if (substr($this->data, $position, 6) !== 'stream'
            || preg_match('/\A *\r?\n/', substr($this->data, $position + 6, 4), $eol) !== 1) {
            return null;
        }

        $start = $position + 6 + strlen($eol[0]);
        $declared = $this->directLength($dictionary);
        $searchFrom = $start + $declared;
        if ($searchFrom > $this->reader->length()) {
            return null;
        }

        if (preg_match('/endstream[\x09\x0a\x0c\x0d\x20]/i', $this->data, $match, PREG_OFFSET_CAPTURE, $searchFrom) !== 1) {
            $this->reader->charge($searchFrom, $this->reader->length());

            return null;
        }
        $end = $match[0][1];
        $this->reader->charge($searchFrom, $end);

        if ($declared > 0 && $declared < $end - $start) {
            $end = $start + $declared;
        }

        return [$start, $end];
    }

    /**
     * Đo một stream với chuỗi bộ lọc đã biết.
     *
     * @param  list<string>  $filters
     * @return array{0: int, 1: int, 2: int} [byte giải nén, số object trong ObjStm, số trang trong ObjStm]
     */
    private function measure(int $start, int $end, array $dictionary, array $filters, bool $countElements = true): array
    {
        // Ảnh: đúng điều kiện smalot bỏ qua dữ liệu (RawDataParser::getHeaderValue – lần xuất hiện ĐẦU TIÊN)
        if ($this->name($dictionary, 'Type') === 'XObject' && $this->name($dictionary, 'Subtype') === 'Image') {
            return [0, 0, 0];
        }

        $effective = array_values(array_filter($filters, fn (string $filter) => in_array($filter, self::SMALOT_FILTERS, true)));
        $bytes = $this->decodedSize($start, $end, $effective);
        $this->assertDecodedWithinLimit($this->decodedBytes + $bytes);

        if (PdfObjectType::resolve($dictionary) !== 'ObjStm') {
            return [$bytes, 0, 0];
        }

        return $this->analyzeObjectStream($start, $end, $dictionary, $effective, $bytes, $countElements);
    }

    /**
     * Số byte smalot giữ lại sau khi áp dụng chuỗi bộ lọc (cận trên).
     *
     * @param  list<string>  $effective  Bộ lọc smalot hỗ trợ, theo thứ tự
     */
    private function decodedSize(int $start, int $end, array $effective): int
    {
        $rawLength = max(0, $end - $start);
        if ($effective === []) {
            return $rawLength;
        }

        $last = array_pop($effective);
        $source = $this->data;
        $sourceStart = $start;
        $sourceEnd = $end;

        if ($effective !== []) {
            $canDecodePrefix = $rawLength <= self::MAX_PREFIX_INPUT_BYTES
                && array_diff($effective, self::ASCII_FILTERS) === [];
            if (! $canDecodePrefix) {
                return $this->chainUpperBound($rawLength, [...$effective, $last]);
            }

            $source = $this->decodeWithSmalot(substr($this->data, $start, $rawLength), $effective);
            $sourceStart = 0;
            $sourceEnd = strlen($source);
        }

        $inputLength = $sourceEnd - $sourceStart;

        return match ($last) {
            'FlateDecode' => $this->flateDecodedSize($source, $sourceStart, $sourceEnd),
            'LZWDecode' => max($inputLength, $this->lzwDecodedLength($source, $sourceStart, $sourceEnd)),
            'RunLengthDecode' => max($inputLength, $this->runLengthDecodedLength($source, $sourceStart, $sourceEnd)),
            // Giải mã ASCIIHex luôn ngắn hơn đầu vào; lỗi thì smalot giữ nguyên đầu vào
            'ASCIIHexDecode' => $inputLength,
            // ASCII85: "z" thành 4 byte → tối đa 4 × đầu vào
            'ASCII85Decode' => 4 * $inputLength,
        };
    }

    /**
     * Giải nén giống RawDataParser::decodeStream: mỗi bộ lọc theo thứ tự, lỗi thì giữ nguyên dữ liệu
     * (ignore_filter_decoding_errors), mỗi bước bị chặn ở mức trần giải nén của smalot.
     *
     * @param  list<string>  $filters
     */
    private function decodeWithSmalot(string $data, array $filters): string
    {
        $helper = new FilterHelper;
        foreach ($filters as $filter) {
            try {
                $data = $helper->decodeFilter($filter, $data, $this->decodeCap);
            } catch (Throwable) {
                // smalot giữ nguyên dữ liệu và áp dụng bộ lọc tiếp theo
            }
        }

        return $data;
    }

    /**
     * /ObjStm: kích thước giải nén đã được đo (không thấp hơn thực tế); vượt giới hạn phân tích → từ chối.
     * Dưới giới hạn: giải nén đúng như smalot rồi phân tích chỉ mục + thân object.
     *
     * @param  list<string>  $effective
     * @return array{0: int, 1: int, 2: int}
     */
    private function analyzeObjectStream(int $start, int $end, array $dictionary, array $effective, int $bytes, bool $countElements): array
    {
        if ($bytes > $this->maxObjectStreamBytes) {
            throw DocumentExtractionException::tooComplex();
        }

        $content = $this->decodeWithSmalot(substr($this->data, $start, max(0, $end - $start)), $effective);
        if (strlen($content) > $this->maxObjectStreamBytes) {
            throw DocumentExtractionException::tooComplex();
        }

        $result = PdfObjectStreamScanner::analyze(
            $content,
            $this->number($dictionary, 'N'),
            $this->number($dictionary, 'First'),
            max(0, $this->maxObjects - $this->objects),
            // Thử nhiều chuỗi bộ lọc cho cùng một stream: chỉ lần đầu đếm phần tử vào ngân sách chung
            $countElements ? $this->elements : new PdfElementBudget(PHP_INT_MAX),
            $this->maxDepth,
            $this->maxTokenBytes,
            $this->maxStringBytes,
        );

        return [$bytes, $result['objects'], $result['pages']];
    }

    /**
     * Cận trên dữ liệu smalot giữ lại sau một chuỗi bộ lọc: Flate/LZW/RunLength bị smalot chặn ở mức trần
     * giải nén (lỗi thì giữ nguyên đầu vào); ASCIIHex không làm dữ liệu dài thêm; ASCII85 tối đa × 4.
     *
     * @param  list<string>  $filters
     */
    private function chainUpperBound(int $rawLength, array $filters): int
    {
        $bound = $rawLength;
        foreach ($filters as $filter) {
            $bound = match ($filter) {
                'ASCII85Decode' => 4 * $bound,
                'ASCIIHexDecode' => $bound,
                default => max($bound, $this->decodeCap),
            };
        }

        return $bound;
    }

    /**
     * FlateDecode theo luồng, không giữ dữ liệu giải nén. smalot dùng gzuncompress (zlib); nếu thất bại thì
     * giải raw deflate bắt đầu từ byte thứ 2 (8 byte header gzip giả + 2 byte đầu dữ liệu làm XFL/OS).
     * Lấy giá trị lớn nhất của hai cách, tối thiểu bằng dung lượng gốc (khi giải lỗi smalot giữ nguyên dữ liệu).
     */
    private function flateDecodedSize(string $source, int $start, int $end): int
    {
        [$zlibBytes, $zlibComplete] = $this->inflateCount($source, $start, $end, ZLIB_ENCODING_DEFLATE);

        // zlib giải trọn vẹn thì cách dự phòng (cùng dữ liệu deflate từ byte 2) cho đúng kết quả đó
        $rawBytes = $zlibComplete ? 0 : $this->inflateCount($source, $start + 2, $end, ZLIB_ENCODING_RAW)[0];

        return max($zlibBytes, $rawBytes, $end - $start);
    }

    /**
     * @return array{0: int, 1: bool} [số byte giải được, đã đến cuối luồng deflate hợp lệ]
     */
    private function inflateCount(string $source, int $start, int $end, int $encoding): array
    {
        if ($start >= $end) {
            return [0, false];
        }
        $context = @inflate_init($encoding);
        if ($context === false) {
            return [0, false];
        }

        $count = 0;
        $complete = false;
        $chunks = 0;
        for ($position = $start; $position < $end; $position += self::CHUNK_BYTES) {
            $output = @inflate_add($context, substr($source, $position, min(self::CHUNK_BYTES, $end - $position)), ZLIB_SYNC_FLUSH);
            if ($output === false) {
                break; // dữ liệu nén hỏng: giữ phần đã đếm
            }

            $count += strlen($output);
            unset($output);
            $this->assertDecodedWithinLimit($this->decodedBytes + $count);

            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                $complete = true;
                break;
            }
            if (++$chunks % 256 === 0) {
                $this->deadline?->check();
            }
        }

        return [$count, $complete];
    }

    /**
     * Độ dài đầu ra của LZWDecode, mô phỏng đúng thuật toán của smalot (chỉ lưu độ dài từng mục từ điển).
     */
    private function lzwDecodedLength(string $source, int $start, int $end): int
    {
        $lengths = array_fill(0, 256, 1);
        $bitLength = 9;
        $nextIndex = 258;
        $previous = 0;
        $output = 0;
        $buffer = 0;
        $bufferedBits = 0;

        for ($position = $start; $position < $end; $position++) {
            $buffer = (($buffer << 8) | ord($source[$position])) & 0xFFFFFF;
            $bufferedBits += 8;

            while ($bufferedBits >= $bitLength) {
                $bufferedBits -= $bitLength;
                $index = ($buffer >> $bufferedBits) & ((1 << $bitLength) - 1);

                if ($index === 257) {
                    return $output;
                }
                if ($index === 256) {
                    $bitLength = 9;
                    $nextIndex = 258;
                    $previous = 256;
                    $lengths = array_fill(0, 256, 1);

                    continue;
                }
                if ($previous === 256) {
                    if (! isset($lengths[$index])) {
                        return $output;
                    }
                    $output += $lengths[$index];
                    $previous = $index;

                    continue;
                }
                if (! isset($lengths[$previous])) {
                    return $output;
                }

                if ($index < $nextIndex && isset($lengths[$index])) {
                    $output += $lengths[$index];
                    $newLength = $lengths[$previous] + 1;
                    $previous = $index;
                } else {
                    $newLength = $lengths[$previous] + 1;
                    $output += $newLength;
                }
                $lengths[$nextIndex] = $newLength;
                $nextIndex++;
                $bitLength = match ($nextIndex) {
                    2047 => 12,
                    1023 => 11,
                    511 => 10,
                    default => $bitLength,
                };

                $this->assertDecodedWithinLimit($this->decodedBytes + $output);
            }
        }

        return $output;
    }

    private function runLengthDecodedLength(string $source, int $start, int $end): int
    {
        $output = 0;
        $position = $start;
        while ($position < $end) {
            $byte = ord($source[$position]);
            if ($byte === 128) {
                break;
            }
            if ($byte < 128) {
                $output += min($byte + 1, max(0, $end - $position - 1));
                $position += $byte + 2;
            } else {
                $output += 257 - $byte;
                $position += 2;
            }
            $this->assertDecodedWithinLimit($this->decodedBytes + $output);
        }

        return $output;
    }

    // ---------- Đọc giá trị từ điển cấp ngoài ----------

    /**
     * Tên ở lần xuất hiện ĐẦU TIÊN của khóa – CHỈ dùng cho quy tắc bỏ qua ảnh (giống getHeaderValue của smalot).
     * Trang và /ObjStm dùng PdfObjectType::resolve() (mọi lần xuất hiện).
     */
    private function name(array $dictionary, string $key): ?string
    {
        $value = $dictionary[$key][0] ?? null;

        return $value !== null && $value[0] === 'name' ? $value[1] : null;
    }

    /**
     * Số nguyên trực tiếp (tối đa 9 chữ số); không phải số trực tiếp hoặc quá lớn → null (chưa xác định).
     */
    private function number(array $dictionary, string $key): ?int
    {
        $value = $dictionary[$key][0] ?? null;

        return $value !== null && $value[0] === 'num' && ctype_digit($value[1]) && strlen($value[1]) <= self::MAX_INTEGER_DIGITS
            ? (int) $value[1]
            : null;
    }

    /**
     * smalot chỉ dùng /Length khi là số trực tiếp; /Length gián tiếp bị bỏ qua (tìm "endstream" từ đầu dữ liệu).
     */
    private function directLength(array $dictionary): int
    {
        foreach ($dictionary['Length'] ?? [] as $value) {
            if ($value[0] === 'num' && ctype_digit($value[1]) && strlen($value[1]) <= 12) {
                return (int) $value[1];
            }
        }

        return 0;
    }

    private function hasIndirect(array $dictionary, string $key): bool
    {
        foreach ($dictionary[$key] ?? [] as $value) {
            if ($value[0] === 'ref') {
                return true;
            }
        }

        return false;
    }

    /**
     * /Length gián tiếp: smalot bỏ qua và đọc đến "endstream" đầu tiên (phạm vi đã có). Nếu giải được giá
     * trị (theo mọi phiên bản của object) và nó dài hơn, mở rộng phạm vi đo theo giá trị lớn nhất – chỉ làm
     * số đo lớn hơn, không bao giờ nhỏ hơn cách smalot đọc.
     *
     * @param  array{0: int, 1: int}  $range
     * @return array{0: int, 1: int}
     */
    private function extendByIndirectLength(array $range, array $dictionary): array
    {
        [$start, $end] = $range;
        foreach ($dictionary['Length'] ?? [] as $value) {
            if ($value[0] !== 'ref') {
                continue;
            }
            foreach ($this->occurrences[$value[1]] ?? [] as $bodyStart) {
                [$target] = $this->reader->rereadValue($bodyStart);
                if ($target[0] === 'num' && ctype_digit($target[1]) && strlen($target[1]) <= 12) {
                    $end = max($end, min($this->reader->length(), $start + (int) $target[1]));
                }
            }
        }

        return [$start, $end];
    }

    /**
     * smalot nối các bộ lọc của mọi lần xuất hiện khóa /Filter; phần tử không phải tên trong mảng bị bỏ qua.
     *
     * @return list<string>
     */
    private function directFilters(array $dictionary): array
    {
        $filters = [];
        foreach ($dictionary['Filter'] ?? [] as $value) {
            array_push($filters, ...$this->filterNames($value));
        }

        return $filters;
    }

    /**
     * @return list<string>
     */
    private function filterNames(array $value): array
    {
        if ($value[0] === 'name') {
            return [$value[1]];
        }
        if ($value[0] === 'array') {
            return array_values(array_map(
                fn (array $item) => $item[1],
                array_filter($value[1] ?? [], fn (array $item) => $item[0] === 'name'),
            ));
        }

        return [];
    }

    /**
     * Mọi chuỗi bộ lọc có thể có khi /Filter là tham chiếu gián tiếp (một chuỗi cho mỗi phiên bản của object
     * được tham chiếu). Không giải được → từ chối, vì không thể chặn trên dữ liệu giải nén.
     *
     * @return list<list<string>>
     */
    private function resolveFilterChains(array $dictionary): array
    {
        $chains = [[]];
        foreach ($dictionary['Filter'] ?? [] as $value) {
            if ($value[0] !== 'ref') {
                $names = $this->filterNames($value);
                $chains = array_map(fn (array $chain) => [...$chain, ...$names], $chains);

                continue;
            }

            $candidates = [];
            foreach ($this->occurrences[$value[1]] ?? [] as $bodyStart) {
                [$target] = $this->reader->rereadValue($bodyStart);
                if ($target[0] !== 'name' && $target[0] !== 'array') {
                    throw DocumentExtractionException::tooComplex();
                }
                $candidates[serialize($this->filterNames($target))] = $this->filterNames($target);
            }
            if ($candidates === []) {
                throw DocumentExtractionException::tooComplex(); // object nằm trong ObjStm hoặc không tồn tại
            }

            $next = [];
            foreach ($chains as $chain) {
                foreach ($candidates as $names) {
                    $next[] = [...$chain, ...$names];
                }
            }
            if (count($next) > self::MAX_FILTER_CHAINS) {
                throw DocumentExtractionException::tooComplex();
            }
            $chains = $next;
        }

        return $chains;
    }

    // ---------- Giới hạn ----------

    /**
     * @param  array{0: int, 1: int, 2: int}  $result
     */
    private function commit(array $result): void
    {
        [$bytes, $objects, $pages] = $result;
        $this->decodedBytes += $bytes;
        $this->objects += $objects;
        $this->objectStreamPages += $pages;

        $this->assertDecodedWithinLimit($this->decodedBytes);
        $this->assertObjectsWithinLimit($this->objects);
        $this->assertPagesWithinLimit($this->totalPages());
    }

    private function totalPages(): int
    {
        return count($this->pageObjects) + $this->objectStreamPages;
    }

    private function assertDecodedWithinLimit(int $bytes): void
    {
        if ($bytes > $this->maxDecodedBytes) {
            throw DocumentExtractionException::tooComplex();
        }
    }

    private function assertObjectsWithinLimit(int $objects): void
    {
        if ($objects > $this->maxObjects) {
            throw DocumentExtractionException::tooComplex();
        }
    }

    private function assertPagesWithinLimit(int $pages): void
    {
        if ($pages > $this->maxPages) {
            throw DocumentExtractionException::tooComplex();
        }
    }
}
