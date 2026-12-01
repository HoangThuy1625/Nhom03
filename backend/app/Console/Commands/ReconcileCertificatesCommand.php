<?php

namespace App\Console\Commands;

use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Services\Certificates\CertificateIssuer;
use App\Services\Certificates\CertificateIssueResult;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Đối soát cấp chứng chỉ (P0.3-3B; ERD_DATABASE_STATUS.md mục 4.8 – "Thử lại" (c), P3-D14).
 *
 *   php artisan certificates:reconcile
 *   php artisan certificates:reconcile --chunk=200
 *
 * Quét enrollment in_progress có progress_scope_link_id theo lô (chunkById – không nạp toàn bộ vào bộ nhớ) và gọi
 * CÙNG CertificateIssuer cho từng enrollment (không có công thức điều kiện riêng). Mỗi enrollment xử lý trong
 * transaction riêng của issuer: lỗi một enrollment được ghi log an toàn và đếm vào "failed", không dừng cả lô.
 * Không xóa, ghi đè, cấp lại hay tự sửa dữ liệu ngoài logic của issuer. Không in/ghi log tên, email, mã chứng chỉ.
 */
class ReconcileCertificatesCommand extends Command
{
    protected $signature = 'certificates:reconcile
        {--chunk=100 : Số enrollment mỗi lô (1–1000)}';

    protected $description = 'Xét lại và cấp bù chứng chỉ cho các lượt đăng ký in_progress đã đủ điều kiện';

    public function handle(CertificateIssuer $issuer): int
    {
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($chunk === false) {
            $this->error('--chunk phải là số nguyên từ 1 đến 1000.');

            return self::INVALID;
        }

        $summary = [
            'scanned' => 0,
            CertificateIssueResult::ISSUED => 0,
            CertificateIssueResult::ALREADY_ISSUED => 0,
            CertificateIssueResult::NOT_ELIGIBLE => 0,
            CertificateIssueResult::NOT_IN_PROGRESS => 0,
            CertificateIssueResult::NOT_FOUND => 0,
            'failed' => 0,
        ];

        Enrollment::query()
            ->where('status', EnrollmentStatus::InProgress->value)
            ->whereNotNull('progress_scope_link_id')
            ->select('id')
            ->chunkById($chunk, function (Collection $enrollments) use ($issuer, &$summary): void {
                foreach ($enrollments as $enrollment) {
                    $summary['scanned']++;
                    try {
                        $summary[$issuer->issue((int) $enrollment->id)->outcome]++;
                    } catch (Throwable $exception) {
                        $summary['failed']++;
                        CertificateIssuer::logFailure((int) $enrollment->id, $exception);
                    }
                }
            });

        $this->table(['Chỉ số', 'Số lượng'], [
            ['scanned', $summary['scanned']],
            ['issued', $summary[CertificateIssueResult::ISSUED]],
            ['already_issued', $summary[CertificateIssueResult::ALREADY_ISSUED]],
            ['not_eligible', $summary[CertificateIssueResult::NOT_ELIGIBLE]],
            ['not_in_progress', $summary[CertificateIssueResult::NOT_IN_PROGRESS]],
            ['not_found', $summary[CertificateIssueResult::NOT_FOUND]],
            ['failed', $summary['failed']],
        ]);

        if ($summary['failed'] > 0) {
            $this->warn("Có {$summary['failed']} enrollment xét cấp thất bại – xem log theo enrollment_id; chạy lại lệnh sau khi xử lý.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
