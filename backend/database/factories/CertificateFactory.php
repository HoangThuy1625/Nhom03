<?php

namespace Database\Factories;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\Enrollment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Chứng chỉ cho kiểm thử. Mặc định gắn với một enrollment đã completed; user_id/course_id lấy từ enrollment để khớp
 * FK ghép (enrollment_id, user_id, course_id). Mã theo mẫu EDUAI-YYYY-XXXXXXXX.
 *
 * @extends Factory<Certificate>
 */
class CertificateFactory extends Factory
{
    protected $model = Certificate::class;

    public function definition(): array
    {
        $suffix = fake()->unique()->regexify('[A-Z0-9]{8}');

        return [
            'enrollment_id' => Enrollment::factory()->completed(),
            'user_id' => fn (array $attributes) => Enrollment::query()->findOrFail($attributes['enrollment_id'])->user_id,
            'course_id' => fn (array $attributes) => Enrollment::query()->findOrFail($attributes['enrollment_id'])->course_id,
            'certificate_code' => 'EDUAI-'.now()->format('Y').'-'.$suffix,
            'certificate_code_suffix' => $suffix,
            'student_name_snapshot' => fake()->name(),
            'course_title_snapshot' => 'Khóa học '.fake()->words(2, true),
            'final_score' => '80.00',
            'learning_material_percent' => 100,
            'issued_at' => now(),
            'file_path' => null,
            'status' => CertificateStatus::Issued->value,
            'revoked_at' => null,
        ];
    }

    /**
     * Mã cố định (suffix 8 ký tự A–Z0–9) – dùng để tạo va chạm mã trong kiểm thử.
     */
    public function withCode(string $suffix, ?string $year = null): static
    {
        return $this->state(fn () => [
            'certificate_code' => 'EDUAI-'.($year ?? now()->format('Y')).'-'.$suffix,
            'certificate_code_suffix' => $suffix,
        ]);
    }
}
