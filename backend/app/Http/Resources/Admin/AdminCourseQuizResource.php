<?php

namespace App\Http\Resources\Admin;

use App\Enums\DocumentScope;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Quiz;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * Quiz trong khóa học cho admin (liệt kê tường minh từng trường). `id` là ID quiz – trùng tham số {quiz} của route.
 *
 * Không có câu hỏi, đáp án (correct_answer), giải thích, file_path hay user_id. Nguồn học liệu chỉ trả ID/tiêu đề khi là
 * học liệu khóa học chưa xóa mềm; tài liệu cá nhân hoặc đã xóa → chỉ trạng thái "unavailable" (không lộ thông tin).
 * Quiz phải được nạp withTrashed kèm questions_count và document (cột nhẹ).
 *
 * @mixin CourseQuiz
 */
class AdminCourseQuizResource extends JsonResource
{
    /**
     * Liên kết học liệu của khóa học, theo document_id (để suy ra trạng thái nguồn).
     *
     * @var Collection<int, CourseDocument>|null
     */
    private ?Collection $courseMaterials = null;

    /**
     * @param  Collection<int, CourseDocument>  $courseMaterials  keyBy('document_id')
     */
    public function withCourseMaterials(Collection $courseMaterials): static
    {
        $this->courseMaterials = $courseMaterials;

        return $this;
    }

    public function toArray(Request $request): array
    {
        /** @var Quiz $quiz */
        $quiz = $this->quiz;

        return [
            'id' => $quiz->id,
            'course_id' => $this->course_id,
            'title' => $quiz->title,
            'question_count' => $quiz->question_count,
            'actual_question_count' => (int) $quiz->questions_count,
            'generated_by_ai' => $quiz->generated_by_ai,
            'ai_model' => $quiz->ai_model,
            'generated_at' => $quiz->generated_at?->toIso8601String(),
            'review_status' => $quiz->review_status?->value,
            'reviewed_at' => $quiz->reviewed_at?->toIso8601String(),
            'is_deleted' => $quiz->trashed(),
            'is_required' => $this->is_required,
            'sort_order' => $this->sort_order,
            'source' => $this->source($quiz),
            'attached_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{document_id: int|null, title: string|null, status: string}
     */
    private function source(Quiz $quiz): array
    {
        $document = $quiz->document;
        if ($document === null || $document->trashed() || $document->scope !== DocumentScope::Course) {
            return ['document_id' => null, 'title' => null, 'status' => 'unavailable'];
        }

        $link = $this->courseMaterials?->get($document->id);
        $status = match (true) {
            $link === null => 'not_in_course',
            $link->retired_at !== null => 'retired',
            default => 'active',
        };

        return ['document_id' => $document->id, 'title' => $document->title, 'status' => $status];
    }
}
