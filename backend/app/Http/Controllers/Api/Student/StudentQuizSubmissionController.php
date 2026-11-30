<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\Quizzes\SubmitQuizRequest;
use App\Http\Resources\Student\StudentSubmissionResultResource;
use App\Services\Quizzes\QuizSubmissionService;
use Illuminate\Http\JsonResponse;

/**
 * Nộp bài quiz khóa học (P0.3-1; route: auth:sanctum + role:student + throttle). {course}, {quiz} nhận dạng chuỗi số.
 * Thứ tự idempotency (P3-D18): Form Request chỉ kiểm định dạng → service tra token TRƯỚC mọi kiểm tra khóa học/quiz.
 * Không nhận user_id, enrollment_id, attempt_type, score, is_correct, correct_answer từ client.
 */
class StudentQuizSubmissionController extends Controller
{
    /**
     * POST /api/student/courses/{course}/quizzes/{quiz}/submissions – 201 bài mới; 200 replay cùng token và nội dung.
     */
    public function store(SubmitQuizRequest $request, string $course, string $quiz, QuizSubmissionService $service): JsonResponse
    {
        [$submission, $created] = $service->submit($request->user(), $course, $quiz, $request->validated());

        return (new StudentSubmissionResultResource($submission))->response()->setStatusCode($created ? 201 : 200);
    }
}
