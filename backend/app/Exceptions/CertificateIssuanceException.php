<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Lỗi kỹ thuật khi cấp chứng chỉ (không phải lỗi nghiệp vụ trả cho client): transaction cấp đã rollback toàn bộ,
 * bài nộp/tiến độ đã commit trước đó giữ nguyên; certificates:reconcile hoặc sự kiện học tập sau sẽ xét lại.
 * Message không chứa mã chứng chỉ hay dữ liệu cá nhân.
 */
class CertificateIssuanceException extends RuntimeException
{
    public static function codeAttemptsExhausted(int $attempts): self
    {
        return new self("Không sinh được mã chứng chỉ không trùng sau {$attempts} lần thử.");
    }

    public static function invalidGeneratedCode(): self
    {
        return new self('Mã chứng chỉ sinh ra không đúng mẫu EDUAI-YYYY-XXXXXXXX.');
    }
}
