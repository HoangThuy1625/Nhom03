<?php

namespace App\Models;

use Database\Factories\CourseCompletionRequirementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Điều kiện hoàn thành của một khóa học (migration 2026_11_20_000004; UNIQUE course_id).
 * Bị khóa sau enrollment đầu tiên (C2 – kiểm tra ở service P0.2b-2). course_id không gán hàng loạt.
 */
#[Fillable(['min_final_score', 'required_learning_material_percent', 'video_watch_threshold_percent'])]
class CourseCompletionRequirement extends Model
{
    /** @use HasFactory<CourseCompletionRequirementFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'min_final_score' => 'decimal:2',
            'required_learning_material_percent' => 'integer',
            'video_watch_threshold_percent' => 'integer',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
