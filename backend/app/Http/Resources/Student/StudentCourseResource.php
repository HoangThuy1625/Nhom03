<?php

namespace App\Http\Resources\Student;

use App\Http\Resources\CourseCompletionRequirementResource;
use App\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Khóa học cho sinh viên (allowlist). Không có created_by, cover_image_path, số/danh sách enrollment hay dữ liệu
 * của sinh viên khác. Điều kiện hoàn thành được công khai (quyết định F10 của P0.2b). `enrollment` chỉ là
 * enrollment của CHÍNH người gọi (khi được nạp).
 *
 * @mixin Course
 */
class StudentCourseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'subject' => $this->subject,
            'level' => $this->level,
            // Khóa học đã gỡ công bố vẫn hiện trong "khóa học của tôi" nhưng không nhận đăng ký mới
            'is_published' => $this->isPublished(),
            'published_at' => $this->published_at?->toIso8601String(),
            'completion_requirement' => $this->whenLoaded('completionRequirement', fn () => $this->completionRequirement
                ? new CourseCompletionRequirementResource($this->completionRequirement)
                : null),
            'enrollment' => $this->when($this->relationLoaded('enrollments'), fn () => ($own = $this->enrollments->first())
                ? new StudentEnrollmentResource($own)
                : null),
        ];
    }
}
