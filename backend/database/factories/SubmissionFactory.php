<?php

namespace Database\Factories;

use App\Enums\AttemptType;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\Submission;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Bài nộp hợp lệ với schema M1 – chỉ dùng trong test (ứng dụng tạo bài nộp qua service nộp bài).
 * user_id luôn lấy từ enrollment để thỏa FK ghép (enrollment_id, user_id) → enrollments(id, user_id).
 * Mặc định quiz là quiz khóa học approved độc lập; test cần quiz thuộc đúng khóa học của enrollment thì truyền quiz_id.
 *
 * @extends Factory<Submission>
 */
class SubmissionFactory extends Factory
{
    protected $model = Submission::class;

    public function definition(): array
    {
        return [
            'enrollment_id' => Enrollment::factory(),
            'user_id' => fn (array $attributes) => Enrollment::query()->findOrFail($attributes['enrollment_id'])->user_id,
            'quiz_id' => Quiz::factory()->approved(),
            'attempt_type' => AttemptType::Official->value,
            'client_attempt_token' => strtolower((string) Str::uuid()),
            'score' => '80.00',
            'question_count_snapshot' => 5,
            'correct_count' => 4,
            'time_spent_seconds' => 120,
            'submitted_at' => now(),
        ];
    }

    public function practice(): static
    {
        return $this->state(fn () => ['attempt_type' => AttemptType::Practice->value]);
    }
}
