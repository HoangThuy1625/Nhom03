<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/admin/access – xác nhận từ phía server rằng người dùng hiện tại được vào khu vực quản trị.
 * Frontend gọi khi mở trang quản trị (không chỉ dựa vào role đã lưu trên trình duyệt).
 * Các API quản trị khóa học (P0.2) sẽ dùng chung nhóm route và middleware role:admin này.
 */
class AdminAccessController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => ['role' => 'admin']]);
    }
}
