<?php

namespace App\Models;

use Database\Factories\VideoWatchSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Phiên xem video của một lượt đăng ký (migration 2026_12_02_000002; thiết kế P0.5a/P0.5b).
 *
 * Chỉ dữ liệu – không có logic theo dõi (thuộc VideoWatchService ở giai đoạn sau). Mọi cột do máy chủ đặt nên không gán
 * hàng loạt. Bất biến trạng thái/active_key/ended_at được kiểm tra trước mỗi lần lưu (assertConsistentState) – lưu ý
 * đường ghi không qua model (query builder, `saveQuietly`, SQL trực tiếp) không được kiểm tra ở đây; trên MySQL vẫn có
 * CHECK của migration V2. `active_key` = "{enrollment_id}:{document_id}" khi `status = active`, NULL khi đã kết thúc (UNIQUE – mỗi
 * cặp enrollment–học liệu tối đa một phiên active). `session_token` và `active_key` là chi tiết nội bộ, ẩn khi serialize;
 * API sẽ trả token một cách tường minh qua resource riêng.
 */
#[Hidden(['active_key', 'session_token'])]
class VideoWatchSession extends Model
{
    /** @use HasFactory<VideoWatchSessionFactory> */
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const STATUS_EXPIRED = 'expired';

    /** Tab/thiết bị mở sau thay phiên này (D7) */
    public const STATUS_SUPERSEDED = 'superseded';

    /** @var list<string> Giá trị khớp ENUM `status` của migration */
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_ENDED, self::STATUS_EXPIRED, self::STATUS_SUPERSEDED];

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * Lưu ngày giờ kèm mili giây (`started_at`, `last_heartbeat_at` là TIMESTAMP(3) – M1). Cột TIMESTAMP(0) khác
     * (`ended_at`, created_at/updated_at) do MySQL tự làm tròn phần lẻ giây.
     *
     * @var string
     */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_ACTIVE,
        'last_sequence_no' => 0,
        'credited_seconds' => 0,
        'rejected_seconds' => 0,
    ];

    /**
     * Bất biến của phiên (cùng CHECK của migration V2) được kiểm tra trước MỌI lần lưu qua model – kể cả trên SQLite, nơi
     * CHECK không được tạo. Không tự sửa dữ liệu: vi phạm → LogicException, không ghi gì.
     */
    protected static function booted(): void
    {
        static::saving(fn (self $session) => $session->assertConsistentState());
    }

    /**
     * active ⇔ có active_key = "{enrollment_id}:{document_id}" ⇔ chưa có ended_at; trạng thái khác: không có active_key,
     * bắt buộc có ended_at.
     */
    public function assertConsistentState(): void
    {
        $status = $this->status;
        if (! in_array($status, self::STATUSES, true)) {
            throw new LogicException("Phiên xem video có trạng thái không hợp lệ: {$status}.");
        }

        if ($status === self::STATUS_ACTIVE) {
            $expected = self::activeKeyFor((int) $this->enrollment_id, (int) $this->document_id);
            if ($this->active_key !== $expected) {
                throw new LogicException("Phiên xem video đang active phải có active_key = {$expected}.");
            }
            if ($this->ended_at !== null) {
                throw new LogicException('Phiên xem video đang active không được có ended_at.');
            }

            return;
        }

        if ($this->active_key !== null) {
            throw new LogicException("Phiên xem video {$status} không được giữ active_key.");
        }
        if ($this->ended_at === null) {
            throw new LogicException("Phiên xem video {$status} phải có ended_at.");
        }
    }

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'ended_at' => 'datetime',
            'last_sequence_no' => 'integer',
            'last_position_seconds' => 'integer',
            'credited_seconds' => 'integer',
            'rejected_seconds' => 'integer',
        ];
    }

    /**
     * Giá trị `active_key` cho cặp enrollment–học liệu (dùng khi phiên active).
     */
    public static function activeKeyFor(int $enrollmentId, int $documentId): string
    {
        return $enrollmentId.':'.$documentId;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * Học liệu video (kể cả đã xóa mềm – phiên cũ vẫn tham chiếu được).
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class)->withTrashed();
    }

    public function heartbeats(): HasMany
    {
        return $this->hasMany(VideoWatchHeartbeat::class, 'session_id')->orderBy('sequence_no');
    }
}
