<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\CertificateStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Student\StudentCertificateResource;
use App\Models\Certificate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Chứng chỉ của sinh viên (P0.3-3C; route: auth:sanctum + role:student). Chỉ đọc – không có API sửa, xóa, thu hồi,
 * khôi phục hay tạo file (file_path luôn NULL; sinh viên in trang HTML bằng trình duyệt – P3-D8).
 */
class StudentCertificateController extends Controller
{
    /**
     * GET /api/student/certificates – chứng chỉ đang hiệu lực (issued) của chính người gọi, mới cấp trước.
     * Không phân trang: mỗi enrollment tối đa một chứng chỉ nên số lượng bị chặn bởi số khóa học đã hoàn thành.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $certificates = Certificate::query()
            ->where('user_id', $request->user()->id)
            ->where('status', CertificateStatus::Issued->value)
            ->latest('issued_at')->latest('id')
            ->get();

        return StudentCertificateResource::collection($certificates);
    }

    /**
     * GET /api/student/certificates/{certificate} – chứng chỉ của chính người gọi (kể cả đã thu hồi: chỉ trạng thái);
     * của người khác hoặc không tồn tại → 404 như nhau.
     */
    public function show(Request $request, string $certificate): StudentCertificateResource
    {
        $id = filter_var(ltrim($certificate, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $found = $id === false ? null : Certificate::query()->where('user_id', $request->user()->id)->find($id);
        if ($found === null) {
            abort(404, 'Không tìm thấy chứng chỉ.');
        }
        Gate::forUser($request->user())->authorize('view', $found);

        return new StudentCertificateResource($found);
    }
}
