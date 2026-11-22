<?php

namespace App\Http\Resources;

use App\Models\CourseCompletionRequirement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Điều kiện hoàn thành của khóa học – thông tin khóa học, không chứa dữ liệu cá nhân (F10).
 * min_final_score trả dạng chuỗi thập phân 2 chữ số (khớp DECIMAL(5,2), tránh sai số float).
 *
 * @mixin CourseCompletionRequirement
 */
class CourseCompletionRequirementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'min_final_score' => $this->min_final_score,
            'required_learning_material_percent' => $this->required_learning_material_percent,
            'video_watch_threshold_percent' => $this->video_watch_threshold_percent,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
