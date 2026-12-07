<?php

namespace App\Http\Resources\Student\Goals;

use App\Enums\LearningGoalStatus;
use App\Models\LearningGoal;
use App\Support\LocalCalendar;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Mục tiêu học tập của chính sinh viên. is_overdue / days_left tính theo ngày giờ Việt Nam tại thời điểm gọi.
 *
 * @mixin LearningGoal
 */
class LearningGoalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $today = LocalCalendar::today();
        $end = $this->end_date->copy()->shiftTimezone(LocalCalendar::TIMEZONE)->startOfDay();
        $inProgress = $this->status === LearningGoalStatus::InProgress;

        return [
            'id' => $this->id,
            'goal' => $this->goal,
            'start_date' => $this->start_date->toDateString(),
            'end_date' => $this->end_date->toDateString(),
            'status' => $this->status->value,
            'is_overdue' => $inProgress && $end->lt($today),
            'days_left' => $inProgress ? (int) $today->diffInDays($end, false) : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
