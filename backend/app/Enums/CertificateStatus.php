<?php

namespace App\Enums;

/**
 * Trạng thái chứng chỉ (certificates.status, certificate_status_histories.from_status/to_status).
 * Giá trị khớp ENUM trong migration 2026_12_01_000001/000002 – không đổi khi chưa có migration tương ứng.
 * Chứng chỉ revoked không được hiển thị như còn hiệu lực (ERD mục 4.8).
 */
enum CertificateStatus: string
{
    case Issued = 'issued';
    case Revoked = 'revoked';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
