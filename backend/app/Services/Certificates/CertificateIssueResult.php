<?php

namespace App\Services\Certificates;

use App\Models\Certificate;
use App\Services\Courses\CompletionEvaluation;

/**
 * Kết quả một lần xét cấp chứng chỉ (CertificateIssuer::issue). Bất biến.
 *
 *  - issued: vừa cấp trong lần gọi này (certificate + evaluation).
 *  - already_issued: enrollment đã có chứng chỉ – không ghi gì thêm (certificate).
 *  - not_in_progress: enrollment không ở trạng thái in_progress và chưa có chứng chỉ – không ghi gì.
 *  - not_eligible: chưa đủ điều kiện (evaluation cho biết lý do) – không ghi gì.
 *  - not_found: không còn enrollment với id này (bổ sung cho lệnh reconcile / gọi với id cũ) – không ghi gì.
 */
final readonly class CertificateIssueResult
{
    public const ISSUED = 'issued';

    public const ALREADY_ISSUED = 'already_issued';

    public const NOT_IN_PROGRESS = 'not_in_progress';

    public const NOT_ELIGIBLE = 'not_eligible';

    public const NOT_FOUND = 'not_found';

    private function __construct(
        public string $outcome,
        public ?Certificate $certificate = null,
        public ?CompletionEvaluation $evaluation = null,
    ) {}

    public static function issued(Certificate $certificate, CompletionEvaluation $evaluation): self
    {
        return new self(self::ISSUED, $certificate, $evaluation);
    }

    public static function alreadyIssued(Certificate $certificate): self
    {
        return new self(self::ALREADY_ISSUED, $certificate);
    }

    public static function notInProgress(): self
    {
        return new self(self::NOT_IN_PROGRESS);
    }

    public static function notEligible(CompletionEvaluation $evaluation): self
    {
        return new self(self::NOT_ELIGIBLE, null, $evaluation);
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND);
    }
}
