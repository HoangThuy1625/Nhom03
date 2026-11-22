<?php

namespace App\Models;

use Database\Factories\CourseQuizFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Quiz của khóa học (migration 2026_11_20_000007): UNIQUE(quiz_id) – một quiz chỉ thuộc một khóa học.
 *
 * course_id, quiz_id không gán hàng loạt (không chuyển/thay quiz qua việc sửa dòng liên kết – C2).
 * is_required chỉ được đặt bởi service có kiểm tra quiz approved và khóa cấu trúc (P0.2b-4).
 */
#[Fillable(['sort_order'])]
class CourseQuiz extends Model
{
    /** @use HasFactory<CourseQuizFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_required' => false,
        'sort_order' => 0,
    ];

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * Quiz (kể cả đã soft delete – liên kết vẫn là căn cứ lịch sử).
     */
    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class)->withTrashed();
    }
}
