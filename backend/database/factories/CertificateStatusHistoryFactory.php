<?php

namespace Database\Factories;

use App\Enums\CertificateAction;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateStatusHistory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Lịch sử 'issue' do hệ thống ghi (performed_by NULL) cho kiểm thử.
 *
 * @extends Factory<CertificateStatusHistory>
 */
class CertificateStatusHistoryFactory extends Factory
{
    protected $model = CertificateStatusHistory::class;

    public function definition(): array
    {
        return [
            'certificate_id' => Certificate::factory(),
            'performed_by' => null,
            'action' => CertificateAction::Issue->value,
            'from_status' => null,
            'to_status' => CertificateStatus::Issued->value,
            'reason' => null,
            'performed_at' => now(),
        ];
    }
}
