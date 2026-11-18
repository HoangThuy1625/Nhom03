<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;
use App\Models\Document;
use Illuminate\Support\Facades\Storage;

/**
 * Trích xuất văn bản của một tài liệu: chọn extractor theo loại tệp, chuẩn hóa, nhận biết tài liệu
 * không có văn bản và cắt theo giới hạn lưu trữ.
 *
 * Lớp này KHÔNG ghi database, cache hay khóa; việc lưu kết quả và theo dõi trạng thái nằm ở tầng
 * gọi (API trích xuất – Sprint 3, giai đoạn 2).
 */
class DocumentTextExtractor
{
    public function __construct(
        private readonly TextNormalizer $normalizer,
        private readonly PdfTextExtractor $pdf,
        private readonly DocxTextExtractor $docx,
        private readonly PptxTextExtractor $pptx,
        private readonly PlainTextExtractor $plainText,
        private readonly PdfComplexityInspector $pdfInspector,
    ) {}

    /**
     * @throws DocumentExtractionException
     */
    public function extract(Document $document): ExtractionResult
    {
        $extractor = $this->extractorFor($document);
        $path = $this->absolutePath($document);
        // Hạn chót chung cho cả lần trích xuất (nhỏ hơn thời hạn khóa/trạng thái "processing")
        $deadline = ExtractionDeadline::fromConfig();

        // PDF: kiểm tra số object, số trang và dữ liệu giải nén TRƯỚC khi smalot nạp toàn bộ cấu trúc vào RAM
        if ($extractor === $this->pdf) {
            $this->pdfInspector->inspect($path, $deadline);
        }

        $maxChars = (int) config('documents.extraction.content_max_chars');
        // Văn bản thô còn khoảng trắng thừa; UTF-8 tối đa 4 byte/ký tự nên 4 × số ký tự là đủ dư
        $raw = $extractor->extract($path, $maxChars * 4, $deadline);

        $rawTruncated = $raw->truncated;
        $text = $this->normalizer->normalize($raw->text);
        unset($raw); // giải phóng bản thô trước khi xử lý tiếp

        if ($this->normalizer->letterCount($text) < (int) config('documents.extraction.min_letters')) {
            return ExtractionResult::empty();
        }

        // Cắt cứng đúng $maxChars ký tự (không lùi về ranh giới từ): không có cột lưu cờ "bị cắt", nên
        // độ dài content == content_max_chars là dấu hiệu duy nhất để biết nội dung đã bị giới hạn.
        $cut = mb_strlen($text, 'UTF-8') > $maxChars;
        if ($cut) {
            $text = mb_substr($text, 0, $maxChars, 'UTF-8');
        }

        return ExtractionResult::completed($text, $rawTruncated || $cut);
    }

    private function extractorFor(Document $document): TextExtractor
    {
        return match ($document->fileType()) {
            'pdf' => $this->pdf,
            'docx' => $this->docx,
            'pptx' => $this->pptx,
            'txt' => $this->plainText,
            default => throw DocumentExtractionException::unsupportedType(),
        };
    }

    /**
     * Đường dẫn tuyệt đối trên disk private. Chỉ chấp nhận tệp nằm trong thư mục của chính chủ sở hữu
     * (giống điều kiện khi xóa tài liệu); không bao giờ trả đường dẫn này ra ngoài.
     */
    private function absolutePath(Document $document): string
    {
        $relativePath = (string) $document->file_path;
        $ownDirectory = Document::storageDirectoryFor($document->user_id).'/';
        $disk = Storage::disk(Document::STORAGE_DISK);

        if (! str_starts_with($relativePath, $ownDirectory)
            || str_contains($relativePath, '..')
            || ! $disk->exists($relativePath)) {
            throw DocumentExtractionException::fileMissing();
        }

        return $disk->path($relativePath);
    }
}
