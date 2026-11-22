<?php

namespace Database\Factories;

use App\Enums\DocumentScope;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Tài liệu cá nhân (mặc định) hoặc học liệu khóa học (state courseMaterial). Chỉ tạo bản ghi, không tạo file.
 *
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    protected $model = Document::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'scope' => DocumentScope::Personal->value,
            'material_type' => 'document',
            'title' => fake()->sentence(3),
            'subject' => fake()->randomElement(['Toán rời rạc', 'Cơ sở dữ liệu', 'Lập trình web']),
            'file_path' => fn (array $attributes) => Document::storageDirectoryFor((int) $attributes['user_id']).'/'.Str::uuid().'.pdf',
            'original_name' => 'tai-lieu.pdf',
            'mime_type' => Document::ALLOWED_TYPES['pdf'],
            'file_size' => 1024,
        ];
    }

    /**
     * Học liệu khóa học: do admin tải lên, lưu trong course-materials/{course_id} (F1).
     */
    public function courseMaterial(?int $courseId = null): static
    {
        return $this->state(fn (array $attributes) => [
            'user_id' => User::factory()->admin(),
            'scope' => DocumentScope::Course->value,
            'file_path' => Document::courseMaterialDirectoryFor($courseId ?? 0).'/'.Str::uuid().'.pdf',
        ]);
    }
}
