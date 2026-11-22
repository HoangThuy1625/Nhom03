<?php

namespace App\Http\Resources\Admin;

use App\Models\CourseStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Một dòng lịch sử trạng thái khóa học (chỉ đọc; không có API sửa/xóa).
 *
 * @mixin CourseStatusHistory
 */
class CourseStatusHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'from_status' => $this->from_status?->value,
            'to_status' => $this->to_status->value,
            'reason' => $this->reason,
            'performed_by' => $this->whenLoaded('performedBy', fn () => [
                'id' => $this->performedBy->id,
                'full_name' => $this->performedBy->full_name,
            ]),
            'performed_at' => $this->performed_at?->toIso8601String(),
        ];
    }
}
