<?php

namespace App\Models;

use App\Enums\CourseStatus;
use Database\Factories\CourseStatusHistoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lịch sử trạng thái khóa học – append-only (migration 2026_11_20_000009).
 *
 * Bảng không có created_at/updated_at (thời điểm là performed_at). Không có cột nào được gán hàng loạt;
 * chỉ service công bố/gỡ công bố ghi bản ghi mới, không có API sửa/xóa.
 */
class CourseStatusHistory extends Model
{
    /** @use HasFactory<CourseStatusHistoryFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'from_status' => CourseStatus::class,
            'to_status' => CourseStatus::class,
            'performed_at' => 'datetime',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class)->withTrashed();
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
