<?php

namespace App\Models;

use App\Enums\CertificateAction;
use App\Enums\CertificateStatus;
use Database\Factories\CertificateStatusHistoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Lịch sử trạng thái chứng chỉ – append-only (migration 2026_12_01_000002; ERD mục 4.8, 4.8.1).
 *
 * Không có created_at/updated_at (thời điểm là performed_at). Không gán hàng loạt; bản ghi đã lưu không được sửa hay
 * xóa qua Eloquent (chặn ở sự kiện updating/deleting). performed_by NULL = hệ thống tự cấp.
 */
class CertificateStatusHistory extends Model
{
    /** @use HasFactory<CertificateStatusHistoryFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Lịch sử trạng thái chứng chỉ chỉ được thêm mới, không được sửa.'));
        static::deleting(fn () => throw new LogicException('Lịch sử trạng thái chứng chỉ chỉ được thêm mới, không được xóa.'));
    }

    protected function casts(): array
    {
        return [
            'action' => CertificateAction::class,
            'from_status' => CertificateStatus::class,
            'to_status' => CertificateStatus::class,
            'performed_at' => 'datetime',
        ];
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class);
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
