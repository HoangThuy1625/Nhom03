<?php

namespace App\Http\Resources\Student;

use App\Models\Enrollment;
use App\Services\Courses\EnrollmentProgressCalculator;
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
            // P2-3: { completed_count, total_count, percent } – chỉ khi controller đã tính trước theo lô
            // (EnrollmentProgressCalculator::preload); chưa tính → bỏ khóa này, không tự truy vấn (tránh N+1).
            'progress' => $this->when(
                $this->resource->relationLoaded(EnrollmentProgressCalculator::PRELOADED),
                fn () => $this->resource->getRelation(EnrollmentProgressCalculator::PRELOADED),
            ),
            // P0.3-3C: { id, status, issued_at, revoked_at } | null – chỉ khi controller đã eager load `certificate`
            // (không tự truy vấn). status 'revoked' không được hiển thị như chứng chỉ còn hiệu lực.
            'certificate' => $this->whenLoaded('certificate', fn () => $this->certificate
                ? StudentCertificateResource::summary($this->certificate)
                : null),
        ];
    }
}
