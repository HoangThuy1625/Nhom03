<?php

namespace App\Models;

use App\Enums\CourseStatus;
use Database\Factories\CourseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Khóa học do admin quản lý (ERD v2.2, migration 2026_11_20_000002).
 *
 * Chỉ các trường nội dung được gán hàng loạt. created_by, status, published_at do server đặt
 * (tạo khóa học, công bố/gỡ công bố – P0.2b-2); cover_image_path chưa dùng (F6).
 */
#[Fillable(['title', 'description', 'subject', 'level'])]
#[Hidden(['cover_image_path'])]
class Course extends Model
{
    /** @use HasFactory<CourseFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @var array<string, string>
     */
    protected $attributes = [
        'status' => 'draft',
    ];

    protected function casts(): array
    {
        return [
            'status' => CourseStatus::class,
            'published_at' => 'datetime',
        ];
    }

    /**
     * Khóa học đang công bố (soft delete đã được loại bởi global scope).
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where($query->getModel()->qualifyColumn('status'), CourseStatus::Published->value);
    }

    public function isPublished(): bool
    {
        return $this->status === CourseStatus::Published;
    }

    /**
     * Admin tạo khóa học.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function courseDocuments(): HasMany
    {
        return $this->hasMany(CourseDocument::class);
    }

    public function courseQuizzes(): HasMany
    {
        return $this->hasMany(CourseQuiz::class);
    }

    public function completionRequirement(): HasOne
    {
        return $this->hasOne(CourseCompletionRequirement::class);
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(CourseStatusHistory::class);
    }
}
