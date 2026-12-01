<?php

namespace App\Models;

use App\Enums\EnrollmentStatus;
use Database\Factories\EnrollmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Lượt đăng ký khóa học (migration 2026_11_20_000008; UNIQUE(user_id, course_id)).
 *
 * Không có cột nào được gán hàng loạt: user_id, course_id, enrolled_at do service đăng ký đặt (P0.2b-5);
 * status/completed_at chỉ do logic hoàn thành (P0.3). Không có API xóa enrollment.
 *
 * progress_scope_link_id (P0.3-2, ERD mục 4.3.2): mốc phạm vi tiến độ = id liên kết course_documents lớn nhất của
 * khóa học lúc đăng ký; chỉ service đăng ký gán (một lần, trong transaction đã khóa courses), không bao giờ đổi.
 */
class Enrollment extends Model
{
    /** @use HasFactory<EnrollmentFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $attributes = [
        'status' => 'in_progress',
    ];

    protected function casts(): array
    {
        return [
            'status' => EnrollmentStatus::class,
            'enrolled_at' => 'datetime',
            'completed_at' => 'datetime',
            'progress_scope_link_id' => 'integer',
        ];
    }

    /**
     * Liên kết học liệu làm mốc phạm vi tiến độ (P0.3-2).
     */
    public function progressScopeLink(): BelongsTo
    {
        return $this->belongsTo(CourseDocument::class, 'progress_scope_link_id');
    }

    /**
     * Tiến độ từng học liệu của lượt đăng ký này (P0.3-2).
     */
    public function documentProgress(): HasMany
    {
        return $this->hasMany(EnrollmentDocumentProgress::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class)->withTrashed();
    }

    /**
     * Bài nộp quiz thuộc lượt đăng ký này (official và practice – submissions.enrollment_id, P0.3-1).
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }

    /**
     * Chứng chỉ của lượt đăng ký (tối đa một – UNIQUE certificates.enrollment_id; P0.3-3B).
     */
    public function certificate(): HasOne
    {
        return $this->hasOne(Certificate::class);
    }
}
