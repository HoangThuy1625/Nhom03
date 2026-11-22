<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\CourseCompletionRequirementResource;
use App\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Khóa học trong API quản trị. Liệt kê tường minh các trường; về lượt đăng ký chỉ có SỐ LƯỢNG tổng hợp (R5) –
 * không bao giờ trả danh sách sinh viên, tiến độ, điểm hay bài làm. Không trả cover_image_path (F6).
 *
 * @mixin Course
 */
class AdminCourseResource extends JsonResource
{
    /**
     * @var array{publishable: bool, failed_conditions: list<array<string, mixed>>}|null
     */
    private ?array $publication = null;

    /**
     * @param  list<array<string, mixed>>  $failedConditions
     */
    public function withPublication(array $failedConditions): static
    {
        $this->publication = ['publishable' => $failedConditions === [], 'failed_conditions' => $failedConditions];

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'subject' => $this->subject,
            'level' => $this->level,
            'status' => $this->status->value,
            'published_at' => $this->published_at?->toIso8601String(),
            'created_by' => $this->whenLoaded('creator', fn () => [
                'id' => $this->creator->id,
                'full_name' => $this->creator->full_name,
            ]),
            'enrollments_count' => $this->whenCounted('enrollments'),
            'completion_requirement' => $this->whenLoaded(
                'completionRequirement',
                fn () => $this->completionRequirement ? new CourseCompletionRequirementResource($this->completionRequirement) : null,
            ),
            $this->mergeWhen($this->publication !== null, fn () => ['publication' => $this->publication]),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
