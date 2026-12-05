<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Services\Learning\LearningAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Cảnh báo học tập của sinh viên (LEARNING-ALERTS-2, P0; route: auth:sanctum + role:student). Chỉ đọc, chỉ dữ liệu của
 * chính người gọi; tính lại theo dữ liệu hiện tại mỗi lần gọi, không lưu. Không có API tương ứng cho admin.
 */
class StudentLearningAlertController extends Controller
{
    /**
     * GET /api/student/learning-alerts → 200 { data: Alert[] }
     * Alert: { type, severity, course: { id, title }, message, data, action: { type, course_id, quiz_id? } | null }
     */
    public function __invoke(Request $request, LearningAlertService $alerts): JsonResponse
    {
        return response()->json(['data' => $alerts->forStudent($request->user())]);
    }
}
