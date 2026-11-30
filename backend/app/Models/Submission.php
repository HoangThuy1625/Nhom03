<?php

namespace App\Models;

use App\Enums\AttemptType;
use Database\Factories\SubmissionFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Bài nộp quiz khóa học (migration 2026_11_06_143337 + 2026_11_29_000002 – ERD mục 4.7).
 *
 * Không cột nào được gán hàng loạt: mọi giá trị (người làm, enrollment, attempt_type, token, điểm, snapshot) do service
 * nộp bài đặt bằng forceFill (P0.3-1). user_id, enrollment_id và client_attempt_token bị ẩn khi chuyển thành mảng/JSON.
 */
#[Hidden(['user_id', 'enrollment_id', 'client_attempt_token'])]
class Submission extends Model
{
    /** @use HasFactory<SubmissionFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'attempt_type' => AttemptType::class,
            'score' => 'decimal:2',
            'question_count_snapshot' => 'integer',
            'correct_count' => 'integer',
            'time_spent_seconds' => 'integer',
            'submitted_at' => 'datetime',
        ];
    }

    /**
     * Quiz đã làm (kể cả đã soft delete – bài nộp là lịch sử).
     */
    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Enrollment của chính người làm (FK ghép (enrollment_id, user_id) → enrollments(id, user_id)).
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /**
     * Câu trả lời kèm snapshot, theo thứ tự hiển thị lúc làm bài.
     */
    public function answers(): HasMany
    {
        return $this->hasMany(SubmissionAnswer::class)->orderBy('question_position');
    }
}
