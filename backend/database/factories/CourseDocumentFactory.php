<?php

namespace Database\Factories;

use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CourseDocument>
 */
class CourseDocumentFactory extends Factory
{
    protected $model = CourseDocument::class;

    public function definition(): array
    {
        return [
            'course_id' => Course::factory(),
            'document_id' => fn (array $attributes) => Document::factory()->courseMaterial((int) $attributes['course_id']),
            'sort_order' => 0,
        ];
    }

    /**
     * Học liệu đã ngừng sử dụng (ba cột retired_* cùng có giá trị).
     */
    public function retired(?User $by = null, mixed $at = null): static
    {
        return $this->state(fn () => [
            'retired_at' => $at ?? now(),
            'retired_by' => $by?->id ?? User::factory()->admin(),
            'retired_reason' => 'Học liệu có lỗi nội dung',
        ]);
    }
}
