<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\CourseDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Liên kết học liệu – khóa học (migration 2026_11_20_000003; ERD_DATABASE_STATUS.md mục 4.3.1).
 *
 * course_id, document_id và các cột retired_* không gán hàng loạt: liên kết do API quản trị tạo, việc ngừng
 * sử dụng (một chiều, bắt buộc lý do) do service đặt. Chỉ sort_order được gán hàng loạt.
 */
#[Fillable(['sort_order'])]
class CourseDocument extends Model
{
    /** @use HasFactory<CourseDocumentFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'retired_at' => 'datetime',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * Học liệu (documents.scope = course). withTrashed: học liệu đã soft delete vẫn là căn cứ lịch sử.
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class)->withTrashed();
    }

    /**
     * Admin đã ngừng sử dụng học liệu.
     */
    public function retiredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'retired_by');
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /**
     * Liên kết đang dùng (chưa ngừng sử dụng).
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull($query->getModel()->qualifyColumn('retired_at'));
    }

    /**
     * Liên kết một lượt đăng ký được xem: đang dùng, hoặc ngừng sử dụng SAU thời điểm đăng ký
     * (retired_at IS NULL OR enrolled_at < retired_at).
     */
    public function scopeVisibleToEnrollment(Builder $query, Enrollment|CarbonInterface $enrollment): Builder
    {
        $enrolledAt = $enrollment instanceof Enrollment ? $enrollment->enrolled_at : $enrollment;
        $column = $query->getModel()->qualifyColumn('retired_at');

        return $query->where(fn (Builder $q) => $q->whereNull($column)->orWhere($column, '>', $enrolledAt));
    }
}
