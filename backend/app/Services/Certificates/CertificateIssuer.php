<?php

namespace App\Services\Certificates;

use App\Enums\CertificateAction;
use App\Enums\CertificateStatus;
use App\Enums\EnrollmentStatus;
use App\Exceptions\CertificateIssuanceException;
use App\Models\Certificate;
use App\Models\CertificateStatusHistory;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Courses\CompletionEvaluation;
use App\Services\Courses\CourseCompletionEvaluator;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Xét và cấp chứng chỉ hoàn thành khóa học – idempotent (P0.3-3B; ERD_DATABASE_STATUS.md mục 4.8, P3-D7/D8/D14).
 *
 * Một transaction riêng, chạy SAU khi bài nộp / xác nhận học liệu đã commit:
 *  1. khóa dòng enrollments (lockForUpdate – cùng thứ tự khóa với nộp bài và xác nhận học liệu, mục 4.8);
 *  2. đọc có khóa chứng chỉ của enrollment: đã có → already_issued (không ghi gì; không tự sửa dữ liệu bất thường);
 *  3. status ≠ in_progress → not_in_progress;
 *  4. CourseCompletionEvaluator trên dữ liệu đã commit mới nhất (trong transaction) – chưa đủ → not_eligible;
 *  5. đủ → INSERT certificates (snapshot users.full_name, courses.title, final_score, learning_material_percent,
 *     issued_at, status issued, file_path NULL) → INSERT lịch sử 'issue' (performed_by NULL) → enrollment completed +
 *     completed_at = issued_at → COMMIT CÙNG NHAU. Bất kỳ bước nào lỗi → rollback toàn bộ.
 *
 * Chống cấp trùng: khóa dòng enrollment + UNIQUE(certificates.enrollment_id). Nếu INSERT vẫn trùng enrollment_id
 * (transaction đã rollback) → đọc lại bằng câu SELECT mới; chỉ coi là already_issued khi đọc được chứng chỉ của CHÍNH
 * enrollment đó, ngược lại ném lại lỗi gốc. Trùng mã/đuôi mã → sinh mã mới, tối đa CODE_ATTEMPTS lần; mọi lỗi UNIQUE
 * khác và mọi lỗi database khác ném lại ngay (không thử lại).
 *
 * Log chỉ chứa enrollment_id và loại lỗi kỹ thuật – không có tên, email, mã chứng chỉ, nội dung bài làm hay token.
 */
class CertificateIssuer
{
    public const TRANSACTION_ATTEMPTS = 3;

    public const CODE_ATTEMPTS = 5;

    public function __construct(
        private readonly CourseCompletionEvaluator $evaluator,
        private readonly CertificateCodeGenerator $codes,
    ) {}

    public function issue(int $enrollmentId): CertificateIssueResult
    {
        try {
            return DB::transaction(fn (): CertificateIssueResult => $this->issueLocked($enrollmentId), self::TRANSACTION_ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            if (self::violatedColumn($exception) !== 'enrollment_id') {
                throw $exception;
            }
            $existing = Certificate::query()->where('enrollment_id', $enrollmentId)->first() ?? throw $exception;

            return CertificateIssueResult::alreadyIssued($existing);
        }
    }

    /**
     * Gọi từ luồng nộp bài / xác nhận học liệu sau khi dữ liệu gốc đã commit: lỗi cấp chứng chỉ KHÔNG được làm hỏng
     * phản hồi của luồng đó (bài nộp/tiến độ đã lưu). Lỗi → ghi log an toàn, trả null; reconcile sẽ cấp bù.
     */
    public function issueSafely(int $enrollmentId): ?CertificateIssueResult
    {
        try {
            return $this->issue($enrollmentId);
        } catch (Throwable $exception) {
            self::logFailure($enrollmentId, $exception);

            return null;
        }
    }

    /**
     * Ngữ cảnh log an toàn: không dùng message của exception (QueryException chứa SQL kèm giá trị bind – tên sinh viên,
     * mã chứng chỉ).
     */
    public static function logFailure(int $enrollmentId, Throwable $exception): void
    {
        Log::error('Xét cấp chứng chỉ thất bại – sẽ được xét lại ở sự kiện học tập sau hoặc certificates:reconcile.', [
            'enrollment_id' => $enrollmentId,
            'exception' => $exception::class,
            'sqlstate' => $exception instanceof QueryException ? ($exception->errorInfo[0] ?? null) : null,
        ]);
    }

    private function issueLocked(int $enrollmentId): CertificateIssueResult
    {
        $enrollment = Enrollment::query()->whereKey($enrollmentId)->lockForUpdate()->first();
        if ($enrollment === null) {
            return CertificateIssueResult::notFound();
        }

        // Đọc sau khi đã chờ khóa phải là đọc có khóa để thấy bản đã commit mới nhất (mục 4.2.2)
        $existing = Certificate::query()->where('enrollment_id', $enrollment->id)->lockForUpdate()->first();
        if ($existing !== null) {
            return CertificateIssueResult::alreadyIssued($existing);
        }
        if ($enrollment->status !== EnrollmentStatus::InProgress) {
            return CertificateIssueResult::notInProgress();
        }

        $evaluation = $this->evaluator->evaluate($enrollment);
        if (! $evaluation->eligible) {
            return CertificateIssueResult::notEligible($evaluation);
        }

        $issuedAt = now();
        $certificate = $this->insertCertificate($enrollment, $evaluation, $issuedAt);

        (new CertificateStatusHistory)->forceFill([
            'certificate_id' => $certificate->id,
            'performed_by' => null,
            'action' => CertificateAction::Issue,
            'from_status' => null,
            'to_status' => CertificateStatus::Issued,
            'reason' => null,
            'performed_at' => $issuedAt,
        ])->save();

        $enrollment->forceFill([
            'status' => EnrollmentStatus::Completed,
            'completed_at' => $issuedAt,
        ])->save();

        return CertificateIssueResult::issued($certificate, $evaluation);
    }

    private function insertCertificate(Enrollment $enrollment, CompletionEvaluation $evaluation, CarbonInterface $issuedAt): Certificate
    {
        $studentName = User::query()->whereKey($enrollment->user_id)->value('full_name');
        $courseTitle = Course::withTrashed()->whereKey($enrollment->course_id)->value('title');

        for ($attempt = 1; ; $attempt++) {
            ['code' => $code, 'suffix' => $suffix] = $this->codes->generate($issuedAt);
            if (! CertificateCodeGenerator::isValid($code, $suffix)) {
                throw CertificateIssuanceException::invalidGeneratedCode();
            }

            $certificate = (new Certificate)->forceFill([
                'enrollment_id' => $enrollment->id,
                'user_id' => $enrollment->user_id,
                'course_id' => $enrollment->course_id,
                'certificate_code' => $code,
                'certificate_code_suffix' => $suffix,
                'student_name_snapshot' => $studentName,
                'course_title_snapshot' => $courseTitle,
                'final_score' => $evaluation->finalScore,
                'learning_material_percent' => $evaluation->learningMaterialPercent,
                'issued_at' => $issuedAt,
                'file_path' => null,
                'status' => CertificateStatus::Issued,
                'revoked_at' => null,
            ]);

            try {
                $certificate->save();

                return $certificate;
            } catch (UniqueConstraintViolationException $exception) {
                // Chỉ thử lại khi trùng đúng UNIQUE của mã/đuôi mã; INSERT lỗi chỉ hoàn tác câu lệnh đó (InnoDB/SQLite)
                if (! in_array(self::violatedColumn($exception), ['certificate_code', 'certificate_code_suffix'], true)) {
                    throw $exception;
                }
                if ($attempt >= self::CODE_ATTEMPTS) {
                    throw CertificateIssuanceException::codeAttemptsExhausted(self::CODE_ATTEMPTS);
                }
            }
        }
    }

    /**
     * Cột UNIQUE của bảng certificates bị vi phạm, theo tên chỉ mục (MySQL/MariaDB: "for key
     * 'certificates.certificates_<cột>_unique'") hoặc theo cột (SQLite: "UNIQUE constraint failed: certificates.<cột>").
     * Không khớp chỉ mục nào của certificates → null. Message chỉ dùng để phân loại, không ghi log.
     */
    private static function violatedColumn(UniqueConstraintViolationException $exception): ?string
    {
        $message = $exception->getMessage();
        foreach (['certificate_code_suffix', 'certificate_code', 'enrollment_id'] as $column) {
            $mysqlKey = "/for key '(?:certificates\\.)?certificates_{$column}_unique'/";
            $sqliteColumn = "/UNIQUE constraint failed: certificates\\.{$column}(?![A-Za-z0-9_])/";
            if (preg_match($mysqlKey, $message) === 1 || preg_match($sqliteColumn, $message) === 1) {
                return $column;
            }
        }

        return null;
    }
}
