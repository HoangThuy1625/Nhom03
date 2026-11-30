<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Resources\Student\StudentQuizAttemptResource;
use App\Services\Quizzes\QuizAttemptResolver;
use Illuminate\Http\Request;

/**
 * Quiz khóa học dành cho sinh viên (P0.3-1; route: auth:sanctum + role:student). {course}, {quiz} nhận dạng chuỗi số và
 * được tìm trong QuizAttemptResolver (không dùng route binding). Không nhận user_id/enrollment_id từ client.
 */
class StudentQuizController extends Controller
{
    /**
     * GET /api/student/courses/{course}/quizzes/{quiz} – đề bài (không có đáp án, giải thích); không hợp lệ → 404.
     */
    public function show(Request $request, string $course, string $quiz, QuizAttemptResolver $resolver): StudentQuizAttemptResource
    {
        return new StudentQuizAttemptResource($resolver->resolve($request->user(), $course, $quiz));
    }
}
