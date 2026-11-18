<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;
use Smalot\PdfParser\Element\ElementArray;
use Smalot\PdfParser\Element\ElementMissing;
use Smalot\PdfParser\Element\ElementNull;
use Smalot\PdfParser\Element\ElementXRef;
use Smalot\PdfParser\Page;
use Smalot\PdfParser\PDFObject;
use Smalot\PdfParser\XObject\Form;
use Smalot\PdfParser\XObject\Image;
use Throwable;

/**
 * Đo CẬN TRÊN số byte content mà Page::getText() của smalot/pdfparser 2.13.1 sẽ phân tích cho một trang,
 * TRƯỚC khi gọi getText() (không thể ngắt getText() khi đang chạy; nó dùng khoảng 17 lần số byte đó).
 *
 * Mô phỏng đúng cách smalot xử lý toán tử "Do" (PDFObject::getTextArray):
 *  - Tên XObject được tra trong bảng getXObjects() của "trang hiện tại". Form::getText() truyền CHÍNH Form làm
 *    trang, nên Form lồng nhau được tra theo Resources của Form đó; XObject loại khác (không phải Form/Image) được
 *    phân tích bằng PDFObject::getText() với bảng của nơi gọi.
 *  - Image bị bỏ qua; phần tử không phải PDFObject (tham chiếu hỏng) bị bỏ qua.
 *  - MỖI lần gọi "Do" phân tích lại toàn bộ content của Form → chi phí = số lần gọi × kích thước (kể cả lồng nhau).
 *  - smalot KHÔNG chặn được vòng lặp giữa các Form (recursionStack chứa hash của PDFObject tạm, không phải của
 *    Form) → đệ quy vô hạn, hết bộ nhớ. Vì vậy mọi vòng lặp đều bị từ chối.
 *  - Page dùng làm XObject: Page::getText() xóa recursionStack → bị từ chối.
 *
 * Đếm "Do" theo cách bảo thủ: mọi chỗ khớp biểu thức toán tử của smalot trên dữ liệu thô (kể cả bên trong chuỗi)
 * – không bao giờ ít hơn số lệnh Do smalot thực thi. Chỉ khi tên ngay trước "Do" có dạng đơn giản
 * (/[A-Za-z0-9]+, cách bởi khoảng trắng) mới tra đúng tên đó; còn lại tính theo XObject tốn kém nhất của bảng.
 *
 * Không sao chép stream: content đã giải nén nằm sẵn trong object của smalot, chỉ quét bằng offset.
 */
final class PdfPageContentMeter
{
    /** Biểu thức tách toán tử "Do" của smalot (PDFObject::formatContent), áp lên dữ liệu thô. */
    private const DO_PATTERN = '/(?:(?<=\s)|^)\/([A-Za-z0-9]{1,255})\s+Do(?![\w10\*])|(?<!\w|\/)Do(?![\w10\*])/';

    /** @var array<string, int> chi phí đã tính (chỉ phụ thuộc object và bảng tra) */
    private array $costs = [];

    /** @var array<string, true> nút đang trên đường duyệt – gặp lại là vòng lặp */
    private array $path = [];

    /** @var array<string, true> nút đã chạm tới trong trang hiện tại */
    private array $pageNodes = [];

    private int $pageInvocations = 0;

    public function __construct(
        private readonly int $maxBytes,
        private readonly int $maxDepth,
        private readonly int $maxNodesPerPage,
        private readonly int $maxInvocationsPerPage,
        private readonly ?ExtractionDeadline $deadline = null,
    ) {}

    /**
     * @throws DocumentExtractionException pdf_too_complex nếu vượt giới hạn hoặc không xác định được an toàn
     */
    public function measure(Page $page): int
    {
        $this->path = [];
        $this->pageNodes = [];
        $this->pageInvocations = 0;

        try {
            return $this->measureContents($page);
        } catch (DocumentExtractionException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw DocumentExtractionException::tooComplex();
        }
    }

    /** Mô phỏng Page::getText(): xác định phần content gốc và bảng tra tên. */
    private function measureContents(Page $page): int
    {
        $contents = $page->get('Contents');

        if (! $contents || $contents instanceof ElementMissing || $contents instanceof ElementNull) {
            return 0;
        }

        if ($contents instanceof PDFObject) {
            $elements = $contents->getHeader()->getElements();

            if (is_numeric(key($elements))) {
                // Mảng gián tiếp: smalot nối các phần KHÔNG có ký tự phân cách
                $parts = [];
                foreach ($elements as $element) {
                    $object = $element instanceof ElementXRef ? $element->getObject() : $element;
                    if ($object === null) {
                        throw DocumentExtractionException::tooComplex();
                    }
                    $parts[] = self::contentOf($object);
                }

                return $this->scan($parts, '', $page, 0);
            }

            // Một stream: smalot gọi $contents->getText($page) – đi theo đúng lớp của object
            return $this->invoke($contents, $page, 0);
        }

        if ($contents instanceof ElementArray) {
            // Mảng trực tiếp: smalot nối các phần, thêm "\n" sau mỗi phần
            $parts = [];
            foreach ($contents->getContent() as $part) {
                if (! is_object($part) || ! method_exists($part, 'getContent')) {
                    throw DocumentExtractionException::tooComplex();
                }
                $parts[] = self::contentOf($part);
            }

            return $this->scan($parts, "\n", $page, 0);
        }

        // Kiểu khác: smalot không phân tích content nào (lời gọi thất bại)
        return 0;
    }

    /**
     * Chi phí một lần smalot xử lý $object khi được gọi từ ngữ cảnh có bảng tra $resolver.
     */
    private function invoke(mixed $object, Page $resolver, int $depth): int
    {
        if (! $object instanceof PDFObject || $object instanceof Image) {
            return 0;
        }

        if ($object instanceof Page && ! $object instanceof Form) {
            throw DocumentExtractionException::tooComplex();
        }

        // Form tự dùng Resources của nó; loại khác dùng bảng của nơi gọi
        $context = $object instanceof Form ? $object : $resolver;
        $key = spl_object_id($object).':'.spl_object_id($context);

        $this->pageNodes[$key] = true;
        if (count($this->pageNodes) > $this->maxNodesPerPage) {
            throw DocumentExtractionException::tooComplex();
        }

        if (isset($this->path[$key])) {
            throw DocumentExtractionException::tooComplex(); // vòng lặp
        }

        if (isset($this->costs[$key])) {
            return $this->costs[$key];
        }

        if ($depth > $this->maxDepth) {
            throw DocumentExtractionException::tooComplex();
        }

        $this->deadline?->check();

        $this->path[$key] = true;
        $cost = $this->scan([self::contentOf($object)], '', $context, $depth);
        unset($this->path[$key]);

        return $this->costs[$key] = $cost;
    }

    /**
     * Số byte của các phần content + chi phí mọi lệnh "Do" trong đó (tra tên bằng bảng của $resolver).
     *
     * @param  list<string>  $parts
     */
    private function scan(array $parts, string $separator, Page $resolver, int $depth): int
    {
        $total = 0;
        foreach ($parts as $part) {
            $total += strlen($part) + strlen($separator);
        }
        $this->assertWithin($total);

        $table = $resolver->getXObjects();
        if (! is_array($table)) {
            throw DocumentExtractionException::tooComplex();
        }

        /** @var array<int, int> $counts số lần gọi theo object đích */
        $counts = [];
        $targets = [];
        $unresolved = 0;

        foreach ($parts as $index => $part) {
            $offset = 0;
            $length = strlen($part);

            while ($offset < $length && preg_match(self::DO_PATTERN, $part, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
                $offset = $match[0][1] + strlen($match[0][0]);

                $named = isset($match[1]) && $match[1][1] >= 0;
                // Tên nằm ngay đầu một phần được nối không phân cách: tên thật có thể kéo dài từ phần trước
                if ($named && $match[1][1] === 1 && $index > 0 && $separator === '') {
                    $named = false;
                }

                if (! $named) {
                    // Không rõ tên → coi như gọi XObject tốn kém nhất
                    $this->countInvocation();
                    $unresolved++;

                    continue;
                }

                $target = $table[$match[1][0]] ?? null;
                // Chỉ đếm lệnh gọi mà smalot thực sự phân tích content (Image / tên không tồn tại bị bỏ qua)
                if ($target instanceof PDFObject && ! $target instanceof Image) {
                    $this->countInvocation();
                    $id = spl_object_id($target);
                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                    $targets[$id] = $target;
                }
            }

            // "D" cuối phần này + "o" đầu phần sau (nối không phân cách) → một lệnh Do không rõ tên
            if ($separator === '' && isset($parts[$index + 1]) && str_ends_with($part, 'D') && str_starts_with($parts[$index + 1], 'o')) {
                $this->countInvocation();
                $unresolved++;
            }
        }

        foreach ($counts as $id => $times) {
            $total += $times * $this->invoke($targets[$id], $resolver, $depth + 1);
            $this->assertWithin($total);
        }

        if ($unresolved > 0) {
            $worst = 0;
            $seen = [];
            foreach ($table as $candidate) {
                if (! $candidate instanceof PDFObject || $candidate instanceof Image || isset($seen[spl_object_id($candidate)])) {
                    continue;
                }
                $seen[spl_object_id($candidate)] = true;
                $worst = max($worst, $this->invoke($candidate, $resolver, $depth + 1));
            }
            $total += $unresolved * $worst;
            $this->assertWithin($total);
        }

        return $total;
    }

    private function countInvocation(): void
    {
        if (++$this->pageInvocations > $this->maxInvocationsPerPage) {
            throw DocumentExtractionException::tooComplex();
        }
    }

    private function assertWithin(int $bytes): void
    {
        if ($bytes > $this->maxBytes) {
            throw DocumentExtractionException::tooComplex();
        }
    }

    private static function contentOf(object $object): string
    {
        $content = method_exists($object, 'getContent') ? $object->getContent() : null;

        if ($content !== null && ! is_string($content)) {
            throw DocumentExtractionException::tooComplex();
        }

        return (string) $content;
    }
}
