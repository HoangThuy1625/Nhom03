<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

/**
 * Lỗi khi trích xuất văn bản từ tài liệu. Message luôn là tiếng Việt, an toàn để hiển thị cho
 * sinh viên: không chứa đường dẫn file, nội dung tài liệu hay chi tiết kỹ thuật.
 */
class DocumentExtractionException extends RuntimeException
{
    public const FILE_MISSING = 'file_missing';

    public const FILE_CORRUPTED = 'file_corrupted';

    public const PDF_ENCRYPTED = 'pdf_encrypted';

    public const ARCHIVE_TOO_LARGE = 'archive_too_large';

    public const UNSUPPORTED_TYPE = 'unsupported_type';

    public const RESOURCE_LIMIT = 'resource_limit';

    public const PDF_TOO_COMPLEX = 'pdf_too_complex';

    public const UNEXPECTED = 'extraction_error';

    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function fileMissing(): self
    {
        return new self(self::FILE_MISSING, 'Không tìm thấy tệp của tài liệu trên máy chủ.', 500);
    }

    public static function corrupted(?Throwable $previous = null): self
    {
        return new self(
            self::FILE_CORRUPTED,
            'Không đọc được nội dung tệp. Tệp có thể bị hỏng hoặc không đúng định dạng.',
            422,
            $previous,
        );
    }

    public static function encrypted(?Throwable $previous = null): self
    {
        return new self(
            self::PDF_ENCRYPTED,
            'Tệp PDF được bảo vệ bằng mật khẩu hoặc mã hóa nên không thể trích xuất nội dung.',
            422,
            $previous,
        );
    }

    public static function archiveTooLarge(): self
    {
        return new self(
            self::ARCHIVE_TOO_LARGE,
            'Nội dung tệp quá lớn để xử lý.',
            422,
        );
    }

    public static function unsupportedType(): self
    {
        return new self(
            self::UNSUPPORTED_TYPE,
            'Loại tệp này không hỗ trợ trích xuất nội dung.',
            422,
        );
    }

    public static function tooComplex(): self
    {
        return new self(
            self::PDF_TOO_COMPLEX,
            'Tệp PDF quá phức tạp để trích xuất (quá nhiều trang hoặc nội dung quá lớn). '
                .'Bạn có thể tách tài liệu thành các phần nhỏ hơn rồi tải lên lại.',
            422,
        );
    }

    /**
     * Vượt thời gian xử lý tối đa (documents.extraction.max_seconds).
     */
    public static function timeLimitExceeded(): self
    {
        return new self(self::RESOURCE_LIMIT, self::resourceLimitMessage(), 422);
    }

    /**
     * Thông điệp ghi vào trạng thái khi tiến trình bị dừng vì hết bộ nhớ/thời gian (shutdown handler).
     */
    public static function resourceLimitMessage(): string
    {
        return 'Tệp quá lớn hoặc quá phức tạp để trích xuất nội dung.';
    }

    public static function unexpected(?Throwable $previous = null): self
    {
        return new self(
            self::UNEXPECTED,
            'Đã xảy ra lỗi khi trích xuất nội dung. Vui lòng thử lại sau.',
            500,
            $previous,
        );
    }

    /**
     * Laravel tự gọi khi exception không được bắt: trả JSON thống nhất { message, code }.
     */
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode], $this->status);
    }

    /**
     * Lỗi nghiệp vụ đã được ghi log có kiểm soát ở tầng service; không ghi log lần nữa.
     */
    public function report(): bool
    {
        return true;
    }
}
