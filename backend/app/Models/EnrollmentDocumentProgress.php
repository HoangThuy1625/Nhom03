<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tiến độ một học liệu của một lượt đăng ký (migration 2026_11_29_000005 – ERD mục 4.3.2, bảng 13).
 *
 * Không cột nào được gán hàng loạt: dòng do service xác nhận hoàn thành (P0.3-2) / ghi nhận xem video (P0.3-4) đặt bằng
 * forceFill. Tiến độ không bao giờ bị xóa hay đặt lại is_completed = false – model không có logic xóa/đặt lại.
 * Phạm vi tính tiến độ (mốc enrollments.progress_scope_link_id, quy tắc ngừng sử dụng) do service tính, không ở đây.
 */
class EnrollmentDocumentProgress extends Model
{
    protected $table = 'enrollment_document_progress';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'watched_seconds' => 0,
        'progress_percent' => 0,
        'is_completed' => false,
    ];

    protected function casts(): array
    {
        return [
            'last_position_seconds' => 'integer',
            'watched_seconds' => 'integer',
            'watched_segments' => 'array',
            'progress_percent' => 'integer',
            'is_completed' => 'boolean',
            'completed_at' => 'datetime',
        ];
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * Học liệu (documents.scope = course). withTrashed: học liệu đã soft delete vẫn là căn cứ lịch sử tiến độ.
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class)->withTrashed();
    }
}
