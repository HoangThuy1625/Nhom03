<?php

namespace App\Http\Resources\Student\StudyPlans;

use App\Models\StudyPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lộ trình học của chính sinh viên (ROADMAP-B). Danh sách (summary) bỏ stages/tips/basis để nhẹ.
 *
 * @mixin StudyPlan
 */
class StudyPlanResource extends JsonResource
{
    private bool $summary = false;

    public function summary(): static
    {
        $this->summary = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $json = $this->plan_json ?? [];
        $inputs = $json['inputs'] ?? [];

        $data = [
            'id' => $this->id,
            'subject' => $this->subject,
            'level' => $this->level->value,
            'duration_weeks' => $this->duration_weeks,
            'hours_per_week' => $inputs['hours_per_week'] ?? null,
            'focus' => $inputs['focus'] ?? null,
            'course' => ($inputs['course_id'] ?? null) !== null
                ? ['id' => $inputs['course_id'], 'title' => $inputs['course_title'] ?? null]
                : null,
            'overview' => $json['overview'] ?? '',
            'progress' => $this->resource->taskProgress(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];

        if ($this->summary) {
            return $data;
        }

        return $data + [
            'basis' => $json['basis'] ?? null,
            'stages' => $json['stages'] ?? [],
            'tips' => $json['tips'] ?? [],
            'model' => $json['model'] ?? null,
            'generated_at' => $json['generated_at'] ?? null,
        ];
    }
}
