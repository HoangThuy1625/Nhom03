<?php

namespace App\Http\Resources\Student;

use App\Models\CourseQuiz;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Quiz của khóa học cho sinh viên (mục 4.4): chỉ tiêu đề, số câu, bắt buộc hay không. Không có câu hỏi, đáp án,
 * giải thích, ai_model, dữ liệu duyệt hay tài liệu nguồn. Làm bài: P0.3.
 *
 * @mixin CourseQuiz
 */
class StudentCourseQuizResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->quiz->id,
            'title' => $this->quiz->title,
            'question_count' => $this->quiz->question_count,
            'is_required' => $this->is_required,
            'sort_order' => $this->sort_order,
        ];
    }
}
