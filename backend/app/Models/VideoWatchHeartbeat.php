<?php

namespace App\Models;

use Database\Factories\VideoWatchHeartbeatFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Nhịp báo xem video – append-only (migration 2026_12_02_000003; thiết kế P0.5a/P0.5b).
 *
 * Không có created_at/updated_at (thời điểm là `received_at` của máy chủ). `reported_*` là vị trí client tự khai (chỉ để
 * kiểm toán, không dùng làm bằng chứng); `server_elapsed_ms`, `credited_seconds`, `result` do máy chủ tính. Không gán
 * hàng loạt; bản ghi đã lưu không được sửa hay xóa qua Eloquent (cùng quy ước CertificateStatusHistory).
 */
class VideoWatchHeartbeat extends Model
{
    /** @use HasFactory<VideoWatchHeartbeatFactory> */
    use HasFactory;

    public const RESULT_ACCEPTED = 'accepted';

    public const RESULT_CLAMPED = 'clamped';

    public const RESULT_REJECTED = 'rejected';

    public const RESULT_KEEPALIVE = 'keepalive';

    /** @var list<string> Giá trị khớp ENUM `result` của migration */
    public const RESULTS = [self::RESULT_ACCEPTED, self::RESULT_CLAMPED, self::RESULT_REJECTED, self::RESULT_KEEPALIVE];

    /** @var list<string> Giá trị khớp ENUM `player_state` của migration */
    public const PLAYER_STATES = ['playing', 'paused', 'buffering', 'ended'];

    public $timestamps = false;

    /**
     * Lưu `received_at` (TIMESTAMP(3)) kèm mili giây – M1.
     *
     * @var string
     */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Nhịp báo xem video chỉ được thêm mới, không được sửa.'));
        static::deleting(fn () => throw new LogicException('Nhịp báo xem video chỉ được thêm mới, không được xóa.'));
    }

    protected function casts(): array
    {
        return [
            'sequence_no' => 'integer',
            'reported_from_seconds' => 'decimal:3',
            'reported_to_seconds' => 'decimal:3',
            'server_elapsed_ms' => 'integer',
            'credited_seconds' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(VideoWatchSession::class, 'session_id');
    }
}
