<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Resources\Student\MaterialCompletionResource;
use App\Services\Courses\EnrollmentProgressCalculator;
use App\Services\Courses\MaterialCompletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sinh viên xác nhận hoàn thành học liệu (P2-3; route: auth:sanctum + role:student). Không nhận body; mọi dữ liệu cá
 * nhân lấy theo $request->user().
 */
class StudentMaterialCompletionController extends Controller
{
    /**
     * POST /api/student/courses/{course}/materials/{document}/completion
     * 201 lần đầu ghi nhận; 200 khi đã hoàn thành từ trước (giữ nguyên completed_at). Kèm `progress` mới nhất của
     * enrollment (EnrollmentProgressCalculator – cùng khối với my-courses/courses).
     */
    public function store(
        Request $request,
        string $course,
        string $document,
        MaterialCompletionService $service,
        EnrollmentProgressCalculator $calculator,
    ): JsonResponse {
        $result = $service->complete($request->user(), $course, $document);
        $counts = $service->countsTowardProgress($result['enrollment'], $result['link'], $result['progress']);

        return (new MaterialCompletionResource($result['progress'], $counts))
            ->additional(['progress' => $calculator->forEnrollment($result['enrollment'])])
            ->response()
            ->setStatusCode($result['created'] ? 201 : 200);
    }
}
