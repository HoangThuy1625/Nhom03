<?php

namespace App\Services\Certificates;

use Carbon\CarbonInterface;

/**
 * Sinh mã chứng chỉ EDUAI-YYYY-XXXXXXXX (ERD_DATABASE_STATUS.md mục 4.8, P3-D8).
 *
 *  - YYYY: năm cấp theo múi giờ ứng dụng (config('app.timezone')).
 *  - XXXXXXXX: 8 ký tự từ bộ A–Z, 0–9, lấy bằng random_int() (CSPRNG) – không dùng rand()/mt_rand()/thời gian.
 * Tính duy nhất do UNIQUE(certificate_code) và UNIQUE(certificate_code_suffix) bảo đảm; CertificateIssuer sinh lại khi
 * trùng (tối đa CertificateIssuer::CODE_ATTEMPTS lần). Không ghi mã ra log.
 *
 * Không final: kiểm thử thay bằng lớp con trả mã cố định để tạo va chạm.
 */
class CertificateCodeGenerator
{
    public const PREFIX = 'EDUAI';

    public const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    public const SUFFIX_LENGTH = 8;

    /**
     * @return array{code: string, suffix: string}
     */
    public function generate(CarbonInterface $issuedAt): array
    {
        $suffix = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::SUFFIX_LENGTH; $i++) {
            $suffix .= self::ALPHABET[random_int(0, $max)];
        }

        return ['code' => self::compose($issuedAt, $suffix), 'suffix' => $suffix];
    }

    public static function compose(CarbonInterface $issuedAt, string $suffix): string
    {
        $year = $issuedAt->copy()->setTimezone((string) config('app.timezone'))->format('Y');

        return self::PREFIX.'-'.$year.'-'.$suffix;
    }

    /**
     * Kiểm tra tương đương 3 CHECK của MySQL (migration 2026_12_01_000001) – chạy ở backend trên mọi driver, phân biệt
     * hoa thường: đuôi đúng 8 ký tự [A-Z0-9]; mã đúng mẫu; 8 ký tự cuối của mã bằng đuôi.
     */
    public static function isValid(string $code, string $suffix): bool
    {
        return preg_match('/\A[A-Z0-9]{8}\z/', $suffix) === 1
            && preg_match('/\AEDUAI-[0-9]{4}-[A-Z0-9]{8}\z/', $code) === 1
            && substr($code, -self::SUFFIX_LENGTH) === $suffix;
    }
}
