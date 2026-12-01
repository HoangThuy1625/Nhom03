<?php

namespace App\Enums;

/**
 * Hành động trong lịch sử chứng chỉ (certificate_status_histories.action). issue do hệ thống ghi khi cấp
 * (CertificateIssuer); revoke/restore do admin thực hiện kèm lý do (ERD mục 4.8.1 – chưa triển khai).
 */
enum CertificateAction: string
{
    case Issue = 'issue';
    case Revoke = 'revoke';
    case Restore = 'restore';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
