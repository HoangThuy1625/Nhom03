<?php

namespace App\Http\Resources\Student;

use App\Models\Enrollment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Enrollment của chính sinh viên đang đăng nhập (không có user_id hay thông tin người dùng).
 *
 * @mixin Enrollment
 */
class StudentEnrollmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'course_id' => $this->course_id,
            'status' => $this->status?->value,
            'enrolled_at' => $this->enrolled_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'course' => $this->whenLoaded('course', fn () => new StudentCourseResource($this->course)),
        ];
    }
}
