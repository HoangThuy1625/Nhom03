<?php

namespace App\Models;

use Database\Factories\SubmissionAnswerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Câu trả lời từng câu của bài nộp, kèm snapshot câu hỏi tại thời điểm nộp (migration 2026_11_29_000003 – ERD mục 4.7,
 * P3-D12). Xem lại bài cũ chỉ dựa vào snapshot, không đọc questions hiện tại.
 *
 * Không cột nào được gán hàng loạt (service nộp bài đặt bằng forceFill). Snapshot đáp án đúng/giải thích chỉ được trả ở
 * API kết quả sau khi nộp – không bao giờ ở API lấy đề.
 */
class SubmissionAnswer extends Model
{
    /** @use HasFactory<SubmissionAnswerFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'question_position' => 'integer',
            'choices_snapshot' => 'array',
            'is_correct' => 'boolean',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }
}
