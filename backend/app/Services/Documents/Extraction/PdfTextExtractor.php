<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * PDF: dùng smalot/pdfparser (PHP thuần). Không giữ dữ liệu ảnh trong bộ nhớ, giới hạn kích thước
 * giải nén mỗi stream, đọc từng trang và dừng khi đủ ngân sách. Không hỗ trợ OCR: PDF scan
 * (chỉ có ảnh) cho ra văn bản rỗng.
 *
 * Trước khi gọi getText() cho một trang, PdfPageContentMeter đo cận trên dung lượng content smalot sẽ phân tích
 * (Contents + mọi lần gọi Form XObject, kể cả lồng nhau; vòng lặp bị từ chối). getText() dùng khoảng 17 lần dung
 * lượng đó, nên vượt pdf_max_page_content_bytes → từ chối.
 */
class PdfTextExtractor implements TextExtractor
{
    public function extract(string $path, int $maxBytes, ?ExtractionDeadline $deadline = null): RawText
    {
        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit((int) config('documents.extraction.pdf_decode_memory_limit'));
        // Mặc định smalot từ chối PDF mã hóa (ignoreEncryption = false) → DocumentExtractionException::encrypted()

        try {
            $pdf = (new Parser([], $config))->parseFile($path);
            $deadline?->check();
            $pages = $pdf->getPages();
        } catch (DocumentExtractionException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if (str_contains($exception->getMessage(), 'Secured pdf')) {
                throw DocumentExtractionException::encrypted($exception);
            }

            throw DocumentExtractionException::corrupted($exception);
        }

        unset($pdf);

        $meter = new PdfPageContentMeter(
            (int) config('documents.extraction.pdf_max_page_content_bytes'),
            (int) config('documents.extraction.pdf_max_form_xobject_depth'),
            (int) config('documents.extraction.pdf_max_form_xobjects_per_page'),
            (int) config('documents.extraction.pdf_max_xobject_invocations_per_page'),
            $deadline,
        );
        $buffer = new TextBuffer($maxBytes);
        $failedPages = 0;

        foreach ($pages as $page) {
            $deadline?->check();

            // Không thể ngắt getText() khi đang chạy → đo và chặn TRƯỚC khi gọi (ném pdf_too_complex)
            $meter->measure($page);

            try {
                $pageText = $page->getText();
            } catch (Throwable) {
                // Một trang lỗi không làm hỏng cả tài liệu
                $failedPages++;

                continue;
            }

            if (! $buffer->append($pageText) || ! $buffer->append("\n\n")) {
                break;
            }
        }

        if ($pages !== [] && $failedPages === count($pages)) {
            throw DocumentExtractionException::corrupted();
        }

        return $buffer->toRawText();
    }
}
