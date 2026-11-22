<?php

namespace Database\Factories;

use App\Enums\QuizReviewStatus;
use App\Enums\QuizScope;
use App\Models\Document;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Quiz cá nhân (mặc định) hoặc quiz khóa học (forCourse, kèm pending/approved/rejected).
 * Chỉ dùng trong test: ứng dụng không có chức năng tạo quiz thủ công.
 *
 * @extends Factory<Quiz>
 */
class QuizFactory extends Factory
{
    protected $model = Quiz::class;

    public function definition(): array
    {
        return [
            'document_id' => Document::factory(),
            // Quiz cá nhân: người yêu cầu tạo là chủ tài liệu
            'created_by' => fn (array $attributes) => Document::withTrashed()->findOrFail($attributes['document_id'])->user_id,
            'scope' => QuizScope::Personal->value,
            'title' => 'Quiz '.fake()->words(3, true),
            'question_count' => 5,
            'generated_by_ai' => true,
            'ai_model' => 'test-model',
            'generated_at' => now(),
            'review_status' => null,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_note' => null,
        ];
    }

    /**
     * Quiz khóa học đang chờ duyệt, tạo từ học liệu khóa học, do admin yêu cầu.
     */
    public function forCourse(?Document $source = null): static
    {
        return $this->state(fn () => [
            'document_id' => $source?->id ?? Document::factory()->courseMaterial(),
            'created_by' => fn (array $attributes) => Document::withTrashed()->findOrFail($attributes['document_id'])->user_id,
            'scope' => QuizScope::Course->value,
            'review_status' => QuizReviewStatus::Pending->value,
        ]);
    }

    /**
     * Quiz khóa học đã duyệt; $source là học liệu nguồn (mặc định tạo học liệu khóa học mới).
     */
    public function approved(?User $reviewer = null, ?Document $source = null): static
    {
        return $this->forCourse($source)->state(fn () => [
            'review_status' => QuizReviewStatus::Approved->value,
            'reviewed_by' => $reviewer?->id ?? User::factory()->admin(),
            'reviewed_at' => now(),
        ]);
    }

    public function rejected(?User $reviewer = null, ?Document $source = null): static
    {
        return $this->forCourse($source)->state(fn () => [
            'review_status' => QuizReviewStatus::Rejected->value,
            'reviewed_by' => $reviewer?->id ?? User::factory()->admin(),
            'reviewed_at' => now(),
            'review_note' => 'Nội dung câu hỏi chưa chính xác',
        ]);
    }
}
