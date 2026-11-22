<?php

namespace App\Models;

use App\Enums\QuizReviewStatus;
use App\Enums\QuizScope;
use Database\Factories\QuizFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Quiz cá nhân hoặc quiz khóa học (migration 2026_11_20_000005; ERD_DATABASE_STATUS.md mục 4.4).
 *
 * Chỉ title được gán hàng loạt. document_id, created_by, scope, question_count, thông tin AI và trạng thái duyệt
 * do service đặt (P0.2c); không có chức năng tạo/sửa quiz thủ công.
 */
#[Fillable(['title'])]
class Quiz extends Model
{
    /** @use HasFactory<QuizFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'scope' => 'personal',
        'generated_by_ai' => true,
    ];

    protected function casts(): array
    {
        return [
            'scope' => QuizScope::class,
            'review_status' => QuizReviewStatus::class,
            'question_count' => 'integer',
            'generated_by_ai' => 'boolean',
            'generated_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * Quiz khóa học đã được admin duyệt.
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where($query->getModel()->qualifyColumn('review_status'), QuizReviewStatus::Approved->value);
    }

    public function isApproved(): bool
    {
        return $this->review_status === QuizReviewStatus::Approved;
    }

    /**
     * Tài liệu nguồn (kể cả đã soft delete).
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class)->withTrashed();
    }

    /**
     * Người YÊU CẦU tạo quiz (không phải AI).
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Admin đã duyệt/từ chối quiz khóa học.
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class);
    }

    /**
     * Liên kết với khóa học (tối đa một – UNIQUE quiz_id).
     */
    public function courseQuiz(): HasOne
    {
        return $this->hasOne(CourseQuiz::class);
    }
}
