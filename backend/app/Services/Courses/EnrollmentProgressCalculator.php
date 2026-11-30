<?php

namespace App\Services\Courses;

use App\Enums\DocumentScope;
use App\Models\CourseDocument;
use App\Models\Enrollment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;

/**
 * Tỷ lệ hoàn thành học liệu của lượt đăng ký (P2-3; ERD_DATABASE_STATUS.md mục 4.3.1–4.3.2, công thức C1). CHỈ ĐỌC.
 *
 * Phạm vi của enrollment E – liên kết course_documents L thỏa đồng thời:
 *  - L.course_id = E.course_id và L.id ≤ E.progress_scope_link_id (học liệu thêm sau khi đăng ký không tính – P3-D6);
 *  - E được xem L: L.retired_at IS NULL OR E.enrolled_at < L.retired_at (cùng điều kiện
 *    CourseDocument::scopeVisibleToEnrollment / CourseDocumentPolicy::view, ở dạng so sánh cột để tính theo lô);
 *  - tài liệu chưa xóa mềm và scope = course (cùng điều kiện StudentCourseMaterialController::visibleLinks).
 * Trong phạm vi:
 *  - mẫu số D(E) = liên kết đang dùng + liên kết đã ngừng sử dụng mà E đã hoàn thành;
 *  - tử số N(E) = số liên kết trong D(E) mà E đã hoàn thành (enrollment_document_progress.is_completed = true);
 *  - percent = floor(N / D × 100); D = 0 → null.
 * Ngừng sử dụng học liệu vì thế không bao giờ làm tỷ lệ giảm. Trạng thái hoàn thành của học liệu ngoài phạm vi vẫn
 * được lưu nhưng không tính.
 *
 * Mọi đường tính (một hay nhiều enrollment) dùng CÙNG một câu truy vấn gộp: một truy vấn cho cả lô, không phụ thuộc
 * số enrollment (không N+1); lô rỗng → không truy vấn.
 */
class EnrollmentProgressCalculator
{
    /**
     * Khóa lưu kết quả đã tính trên model Enrollment (setRelation – chỉ trong bộ nhớ, không phải cột, không ghi DB) để
     * StudentEnrollmentResource đọc mà không truy vấn thêm.
     */
    public const PRELOADED = 'progress';

    /**
     * @return array{completed_count: int, total_count: int, percent: int|null}
     */
    public function forEnrollment(Enrollment $enrollment): array
    {
        return $this->forEnrollments(collect([$enrollment]))[$enrollment->getKey()];
    }

    /**
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array<int, array{completed_count: int, total_count: int, percent: int|null}> theo enrollment id
     */
    public function forEnrollments(Collection $enrollments): array
    {
        $ids = $enrollments->map(fn (Enrollment $enrollment) => (int) $enrollment->getKey())->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $counts = CourseDocument::query()
            ->join('enrollments', fn (JoinClause $join) => $join
                ->on('enrollments.course_id', '=', 'course_documents.course_id')
                ->on('course_documents.id', '<=', 'enrollments.progress_scope_link_id'))
            ->leftJoin('enrollment_document_progress', fn (JoinClause $join) => $join
                ->on('enrollment_document_progress.enrollment_id', '=', 'enrollments.id')
                ->on('enrollment_document_progress.document_id', '=', 'course_documents.document_id')
                ->where('enrollment_document_progress.is_completed', '=', true))
            ->whereIn('enrollments.id', $ids->all())
            // E được xem liên kết: retired_at IS NULL OR enrolled_at < retired_at
            ->where(fn (Builder $q) => $q
                ->whereNull('course_documents.retired_at')
                ->orWhereColumn('course_documents.retired_at', '>', 'enrollments.enrolled_at'))
            ->whereHas('document', fn (Builder $q) => $q
                ->whereNull($q->getModel()->qualifyColumn('deleted_at'))
                ->where($q->getModel()->qualifyColumn('scope'), DocumentScope::Course->value))
            ->groupBy('enrollments.id')
            ->toBase()
            ->selectRaw('enrollments.id AS enrollment_id')
            ->selectRaw('SUM(CASE WHEN course_documents.retired_at IS NULL OR enrollment_document_progress.id IS NOT NULL'
                .' THEN 1 ELSE 0 END) AS total_count')
            ->selectRaw('COUNT(enrollment_document_progress.id) AS completed_count')
            ->get()
            ->keyBy('enrollment_id');

        $result = [];
        foreach ($ids as $id) {
            $row = $counts->get($id);
            $result[$id] = self::summary((int) ($row->completed_count ?? 0), (int) ($row->total_count ?? 0));
        }

        return $result;
    }

    /**
     * Tính theo lô rồi gắn kết quả vào từng model (khóa PRELOADED) cho StudentEnrollmentResource.
     *
     * @param  Enrollment|Collection<int, Enrollment>  $enrollments
     */
    public function preload(Enrollment|Collection $enrollments): void
    {
        $models = $enrollments instanceof Enrollment ? collect([$enrollments]) : $enrollments;
        $results = $this->forEnrollments($models);
        foreach ($models as $enrollment) {
            $enrollment->setRelation(self::PRELOADED, $results[$enrollment->getKey()]);
        }
    }

    /**
     * @return array{completed_count: int, total_count: int, percent: int|null}
     */
    private static function summary(int $completed, int $total): array
    {
        return [
            'completed_count' => $completed,
            'total_count' => $total,
            'percent' => $total === 0 ? null : intdiv($completed * 100, $total),
        ];
    }
}
