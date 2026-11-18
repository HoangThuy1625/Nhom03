<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Yêu cầu không phù hợp với trạng thái hiện tại của tài liệu (HTTP 409).
 */
class DocumentStateConflictException extends RuntimeException
{
    public const ALREADY_EXTRACTED = 'already_extracted';

    public const EXTRACTION_IN_PROGRESS = 'extraction_in_progress';

    public const CONTENT_NOT_READY = 'content_not_ready';

    private function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function alreadyExtracted(): self
    {
        return new self(self::ALREADY_EXTRACTED, 'Tài liệu đã được trích xuất nội dung.');
    }

    public static function extractionInProgress(): self
    {
        return new self(self::EXTRACTION_IN_PROGRESS, 'Tài liệu đang được trích xuất nội dung. Vui lòng chờ trong giây lát.');
    }

    public static function contentNotReady(): self
    {
        return new self(self::CONTENT_NOT_READY, 'Tài liệu chưa có nội dung văn bản. Hãy trích xuất nội dung trước.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode], 409);
    }

    public function report(): bool
    {
        return true;
    }
}
