<?php

namespace App\Services\Courses;

use App\Enums\EnrollmentStatus;
use App\Enums\MaterialType;
use App\Exceptions\CourseRuleException;
use App\Http\Controllers\Concerns\ResolvesStudentCourse;
use App\Models\CourseDocument;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\User;
use App\Services\Certificates\CertificateIssuer;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Sinh viên xác nhận đã hoàn thành một học liệu (P2-3; ERD mục 4.3.2, P3-D5 – không bắt buộc đã mở/đọc nội dung).
 *
 *  1. Quyền: đúng chuỗi của API đọc học liệu (StudentCourseMaterialController::findMaterial) – khóa học sinh viên được
 *     xem → enrollment của CHÍNH người gọi → liên kết của khóa học theo document_id → CourseDocumentPolicy::view
 *     (tài liệu scope course chưa xóa mềm, retired_at IS NULL OR enrolled_at < retired_at). Không đạt → 404.
 *  2. Học liệu video → 422 material_completion_not_supported (hoàn thành theo thời gian xem – P0.3-4).
 *  3. DB::transaction: khóa dòng enrollments (cùng thứ tự khóa với nộp bài – mục 4.2.2) → kiểm tra lại chủ sở hữu và
 *     trạng thái (completed → 409 enrollment_completed, không ghi) → đọc có khóa dòng tiến độ (enrollment, document):
 *       - đã hoàn thành → giữ nguyên (không đổi completed_at) → created = false (200);
 *       - có dòng chưa hoàn thành → đánh dấu hoàn thành → created = true (201);
 *       - chưa có → tạo dòng hoàn thành → created = true (201).
 *  4. Ngoài transaction: trùng UNIQUE(enrollment_id, document_id) hoặc lỗi tranh chấp do request song song → đọc lại;
 *     dòng đã hoàn thành → kết quả idempotent (200), không có bản ghi trùng. Lỗi khác ném lại nguyên trạng.
 *
 *  5. Chứng chỉ (P0.3-3B, mục 4.8): sau khi có kết quả 201 hoặc 200 (kể cả nhánh đọc lại ở bước 4), gọi
 *     CertificateIssuer trong transaction RIÊNG qua DB::afterCommit (chạy ngay khi không còn transaction mở; hoãn tới
 *     khi commit nếu có transaction bao ngoài). Lỗi cấp chứng chỉ chỉ ghi log an toàn (issueSafely) – không đổi HTTP
 *     status, không ảnh hưởng tiến độ đã lưu. Nhánh lỗi (404/409/422) không gọi.
 *
 * Không bao giờ đặt is_completed = false; service này không tự đổi trạng thái enrollment (chỉ CertificateIssuer đặt
 * completed khi cấp chứng chỉ). Học liệu ngoài mốc progress_scope_link_id vẫn được ghi nhận nhưng không tính vào tiến
 * độ (P3-D6).
 */
class MaterialCompletionService
{
    use ResolvesStudentCourse;

    public const NOT_FOUND = 'Không tìm thấy học liệu.';

    public const TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private readonly ConcurrencyErrorDetector $concurrency,
        private readonly CertificateIssuer $certificates,
    ) {}

    /**
     * @return array{progress: EnrollmentDocumentProgress, link: CourseDocument, enrollment: Enrollment, created: bool}
     */
    public function complete(User $student, string $courseId, string $documentId): array
    {
        $result = $this->record($student, $courseId, $documentId);

        $enrollmentId = (int) $result['enrollment']->id;
        DB::afterCommit(fn () => $this->certificates->issueSafely($enrollmentId));

        return $result;
    }

    /**
     * Ghi nhận hoàn thành (bước 1–4) – chỉ trả về sau khi transaction đã commit hoặc đã rollback và đọc lại dòng đã
     * commit của request song song.
     *
     * @return array{progress: EnrollmentDocumentProgress, link: CourseDocument, enrollment: Enrollment, created: bool}
     */
    private function record(User $student, string $courseId, string $documentId): array
    {
        [$enrollment, $link] = $this->resolve($student, $courseId, $documentId);

        if ($link->document->material_type === MaterialType::Video) {
            throw CourseRuleException::materialCompletionNotSupported();
        }

        try {
            [$progress, $created, $enrollment] = DB::transaction(function () use ($student, $enrollment, $link): array {
                $locked = Enrollment::query()->whereKey($enrollment->id)->lockForUpdate()->first();
                if ($locked === null || (int) $locked->user_id !== (int) $student->id) {
                    abort(404, self::NOT_FOUND);
                }
                if ($locked->status === EnrollmentStatus::Completed) {
                    throw CourseRuleException::enrollmentCompleted();
                }

                $progress = EnrollmentDocumentProgress::query()
                    ->where('enrollment_id', $locked->id)
                    ->where('document_id', $link->document_id)
                    ->lockForUpdate()
                    ->first();
                if ($progress?->is_completed === true) {
                    return [$progress, false, $locked];
                }

                $progress ??= (new EnrollmentDocumentProgress)->forceFill([
                    'enrollment_id' => $locked->id,
                    'document_id' => $link->document_id,
                ]);
                $progress->forceFill([
                    'is_completed' => true,
                    'completion_method' => 'student_confirmation',
                    'completed_at' => now(),
                ])->save();

                return [$progress, true, $locked];
            }, self::TRANSACTION_ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            // Request song song đã tạo dòng trước (transaction này đã rollback): đọc lại bằng câu SELECT mới
            $progress = $this->completedRow($enrollment, $link) ?? throw $exception;
            $created = false;
        } catch (QueryException|DeadlockException $exception) {
            if (! $this->concurrency->causedByConcurrencyError($exception)) {
                throw $exception;
            }
            $progress = $this->completedRow($enrollment, $link) ?? throw $exception;
            $created = false;
        }

        return ['progress' => $progress, 'link' => $link, 'enrollment' => $enrollment, 'created' => $created];
    }

    /**
     * Học liệu đã hoàn thành có thuộc mẫu số và tử số tiến độ của enrollment không (công thức C1 –
     * EnrollmentProgressCalculator). Với liên kết đã qua CourseDocumentPolicy::view (E được xem, tài liệu scope course
     * chưa xóa mềm) và ĐÃ hoàn thành, điều kiện C1 còn lại duy nhất là nằm trong mốc: đang dùng hay đã ngừng sử dụng
     * đều được tính khi đã hoàn thành. Kiểm thử đối chiếu với kết quả của calculator.
     */
    public function countsTowardProgress(Enrollment $enrollment, CourseDocument $link, EnrollmentDocumentProgress $progress): bool
    {
        return $progress->is_completed && $link->id <= $enrollment->progress_scope_link_id;
    }

    /**
     * @return array{Enrollment, CourseDocument}
     */
    private function resolve(User $student, string $courseId, string $documentId): array
    {
        $course = $this->findVisibleCourse($courseId);
        $enrollment = $this->ownEnrollment($student, $course, self::NOT_FOUND);

        $id = filter_var(ltrim($documentId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $link = $id === false ? null : CourseDocument::query()
            ->where('course_id', $course->id)
            ->where('document_id', $id)
            ->with('document')
            ->first();
        if ($link === null) {
            abort(404, self::NOT_FOUND);
        }
        Gate::forUser($student)->authorize('view', $link); // enrollment + scope + chưa xóa mềm + quy tắc retire → 404

        return [$enrollment, $link];
    }

    private function completedRow(Enrollment $enrollment, CourseDocument $link): ?EnrollmentDocumentProgress
    {
        return EnrollmentDocumentProgress::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('document_id', $link->document_id)
            ->where('is_completed', true)
            ->first();
    }
}
