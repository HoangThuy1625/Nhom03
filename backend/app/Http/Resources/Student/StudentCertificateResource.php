<?php

namespace App\Http\Resources\Student;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Chứng chỉ của CHÍNH sinh viên đang đăng nhập (P0.3-3C; ERD mục 4.8). Liệt kê tường minh – không trả cả model:
 * không có user_id, enrollment_id, file_path, certificate_code_suffix, timestamps nội bộ.
 *
 * Chứng chỉ revoked không được hiển thị như còn hiệu lực: chỉ trả trạng thái, mã, tên khóa học, ngày cấp/thu hồi;
 * các trường in được (tên sinh viên, điểm cuối, tỷ lệ học liệu) là null.
 *
 * @mixin Certificate
 */
class StudentCertificateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $issued = $this->status === CertificateStatus::Issued;

        return [
            'id' => $this->id,
            'course_id' => $this->course_id,
            'certificate_code' => $this->certificate_code,
            'status' => $this->status->value,
            'course_title' => $this->course_title_snapshot,
            'student_name' => $issued ? $this->student_name_snapshot : null,
            'final_score' => $issued ? $this->final_score : null,
            'learning_material_percent' => $issued ? $this->learning_material_percent : null,
            'issued_at' => $this->issued_at?->toIso8601String(),
            'revoked_at' => $this->revoked_at?->toIso8601String(),
        ];
    }

    /**
     * Tóm tắt kèm trong StudentEnrollmentResource – đủ để hiển thị trạng thái và liên kết tới trang chứng chỉ.
     *
     * @return array{id: int, status: string, issued_at: ?string, revoked_at: ?string}
     */
    public static function summary(Certificate $certificate): array
    {
        return [
            'id' => $certificate->id,
            'status' => $certificate->status->value,
            'issued_at' => $certificate->issued_at?->toIso8601String(),
            'revoked_at' => $certificate->revoked_at?->toIso8601String(),
        ];
    }
}
