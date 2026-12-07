<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Services\Learning\StudentAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Thống kê tiến độ cá nhân (ANALYTICS-GOALS-A; route: auth:sanctum + role:student). Chỉ đọc, chỉ dữ liệu của chính
 * người gọi; không có API tương ứng cho admin (admin không xem tiến độ/điểm cá nhân – ERD R5).
 */
class StudentAnalyticsController extends Controller
{
    /**
     * GET /api/student/analytics → 200 { data: Analytics } (xem StudentAnalyticsService)
     */
    public function __invoke(Request $request, StudentAnalyticsService $analytics): JsonResponse
    {
        return response()->json(['data' => $analytics->forStudent($request->user())]);
    }
}
