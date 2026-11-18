<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;

/**
 * Hạn chót của một lần trích xuất. Các vòng lặp dài (từng trang PDF, từng node XML, từng object khi
 * kiểm tra PDF) gọi check() định kỳ để dừng trước khi khóa/trạng thái "processing" trong Cache hết hạn.
 * Không dùng set_time_limit()/ini_set() (không hoạt động như mong đợi trên mọi SAPI/hệ điều hành).
 */
final class ExtractionDeadline
{
    /** Khoảng an toàn giữa hạn chót và thời hạn khóa: đủ để lưu kết quả và nhả khóa */
    public const LOCK_SAFETY_MARGIN_SECONDS = 30;

    private function __construct(private readonly float $expiresAt) {}

    public static function fromConfig(): self
    {
        return self::afterSeconds(self::effectiveSeconds());
    }

    /**
     * Thời gian xử lý thực tế: documents.extraction.max_seconds nhưng không bao giờ vượt
     * (thời hạn khóa − khoảng an toàn), kể cả khi cấu hình sai.
     */
    public static function effectiveSeconds(): int
    {
        $configured = (int) config('documents.extraction.max_seconds');
        $lockTtl = (int) config('documents.state.extraction_processing_ttl');

        return max(0, min($configured, $lockTtl - self::LOCK_SAFETY_MARGIN_SECONDS));
    }

    public static function afterSeconds(int $seconds): self
    {
        return new self(microtime(true) + max(0, $seconds));
    }

    /**
     * @throws DocumentExtractionException
     */
    public function check(): void
    {
        if (microtime(true) >= $this->expiresAt) {
            throw DocumentExtractionException::timeLimitExceeded();
        }
    }
}
