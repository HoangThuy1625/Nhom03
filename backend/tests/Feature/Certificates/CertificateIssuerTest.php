<?php

namespace Tests\Feature\Certificates;

use App\Enums\CertificateAction;
use App\Enums\CertificateStatus;
use App\Enums\EnrollmentStatus;
use App\Exceptions\CertificateIssuanceException;
use App\Models\Certificate;
use App\Models\CertificateStatusHistory;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Certificates\CertificateCodeGenerator;
use App\Services\Certificates\CertificateIssuer;
use App\Services\Certificates\CertificateIssueResult;
use App\Services\Courses\CompletionEvaluation;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PDOException;
use RuntimeException;
use Tests\Feature\Certificates\Concerns\BuildsCompletableCourse;
use Tests\TestCase;

/**
 * P0.3-3B – CertificateIssuer (ERD_DATABASE_STATUS.md mục 4.8). SQLite in-memory: lỗi/va chạm/request song song được
 * MÔ PHỎNG bằng sự kiện model, bộ sinh mã cố định và TransactionRolledBack – không chứng minh hành vi khóa của MySQL.
 */
class CertificateIssuerTest extends TestCase
{
    use BuildsCompletableCourse, RefreshDatabase;

    private User $student;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->student = User::factory()->create(['full_name' => 'Nguyễn Văn Học']);
        $this->course = Course::factory()->published()->create(['title' => 'Cơ sở dữ liệu']);
    }

    private function issuer(): CertificateIssuer
    {
        return app(CertificateIssuer::class);
    }

    private function assertNothingIssued(Enrollment $enrollment): void
    {
        $this->assertSame(0, Certificate::query()->where('enrollment_id', $enrollment->id)->count());
        $this->assertSame(0, CertificateStatusHistory::query()
            ->whereHas('certificate', fn ($q) => $q->where('enrollment_id', $enrollment->id))->count());
        $fresh = $enrollment->fresh();
        $this->assertSame(EnrollmentStatus::InProgress, $fresh->status);
        $this->assertNull($fresh->completed_at);
    }

    /** Chứng chỉ của một enrollment khác mang đuôi mã cho trước (để tạo va chạm). */
    private function existingCertificate(string $suffix, ?string $year = null): Certificate
    {
        return Certificate::factory()->withCode($suffix, $year)->create();
    }

    // ---------------------------------------------------------------- cấp thành công

    public function test_eligible_enrollment_gets_exactly_one_certificate_history_and_completion(): void
    {
        $enrollment = $this->eligibleEnrollment();
        Carbon::setTestNow('2026-12-01 09:30:00');

        $result = $this->issuer()->issue($enrollment->id);

        $this->assertSame(CertificateIssueResult::ISSUED, $result->outcome);
        $this->assertTrue($result->evaluation->eligible);
        $this->assertSame(1, Certificate::count());
        $certificate = Certificate::query()->sole();
        $this->assertTrue($certificate->is($result->certificate));
        $this->assertSame($enrollment->id, $certificate->enrollment_id);
        $this->assertSame($this->student->id, $certificate->user_id);
        $this->assertSame($this->course->id, $certificate->course_id);
        $this->assertSame('Nguyễn Văn Học', $certificate->student_name_snapshot);
        $this->assertSame('Cơ sở dữ liệu', $certificate->course_title_snapshot);
        $this->assertSame('80.00', $certificate->final_score);
        $this->assertSame(100, $certificate->learning_material_percent);
        $this->assertSame(CertificateStatus::Issued, $certificate->status);
        $this->assertNull($certificate->file_path);
        $this->assertNull($certificate->revoked_at);
        $this->assertTrue(CertificateCodeGenerator::isValid($certificate->certificate_code, $certificate->certificate_code_suffix));
        $this->assertStringStartsWith('EDUAI-2026-', $certificate->certificate_code);
        $this->assertSame('2026-12-01 09:30:00', $certificate->issued_at->format('Y-m-d H:i:s'));

        $history = CertificateStatusHistory::query()->sole();
        $this->assertSame($certificate->id, $history->certificate_id);
        $this->assertSame(CertificateAction::Issue, $history->action);
        $this->assertNull($history->performed_by);
        $this->assertNull($history->from_status);
        $this->assertSame(CertificateStatus::Issued, $history->to_status);
        $this->assertNull($history->reason);
        $this->assertTrue($history->performed_at->equalTo($certificate->issued_at));

        $fresh = $enrollment->fresh();
        $this->assertSame(EnrollmentStatus::Completed, $fresh->status);
        $this->assertTrue($fresh->completed_at->equalTo($certificate->issued_at));
    }

    public function test_snapshot_keeps_names_at_issue_time(): void
    {
        $enrollment = $this->eligibleEnrollment();
        $this->issuer()->issue($enrollment->id);

        $this->student->forceFill(['full_name' => 'Tên mới'])->save();
        $this->course->forceFill(['title' => 'Tiêu đề mới'])->save();

        $certificate = Certificate::query()->sole();
        $this->assertSame('Nguyễn Văn Học', $certificate->student_name_snapshot);
        $this->assertSame('Cơ sở dữ liệu', $certificate->course_title_snapshot);
    }

    public function test_code_year_follows_app_timezone(): void
    {
        $enrollment = $this->eligibleEnrollment();
        config(['app.timezone' => 'Asia/Ho_Chi_Minh']);
        Carbon::setTestNow(Carbon::parse('2026-12-31 18:00:00', 'UTC')); // = 2027-01-01 01:00 giờ Việt Nam

        $this->issuer()->issue($enrollment->id);

        $this->assertStringStartsWith('EDUAI-2027-', Certificate::query()->sole()->certificate_code);
    }

    public function test_second_call_is_idempotent(): void
    {
        $enrollment = $this->eligibleEnrollment();
        $first = $this->issuer()->issue($enrollment->id);
        $completedAt = $enrollment->fresh()->completed_at;
        Carbon::setTestNow(now()->addHour());

        $second = $this->issuer()->issue($enrollment->id);

        $this->assertSame(CertificateIssueResult::ALREADY_ISSUED, $second->outcome);
        $this->assertTrue($second->certificate->is($first->certificate));
        $this->assertSame(1, Certificate::count());
        $this->assertSame(1, CertificateStatusHistory::count());
        $this->assertTrue($enrollment->fresh()->completed_at->equalTo($completedAt));
    }

    public function test_existing_certificate_on_in_progress_enrollment_is_not_touched(): void
    {
        // Dữ liệu bất thường: không tự sửa – chỉ trả already_issued, không ghi gì
        $enrollment = $this->eligibleEnrollment();
        $certificate = Certificate::factory()->create([
            'enrollment_id' => $enrollment->id, 'user_id' => $enrollment->user_id, 'course_id' => $enrollment->course_id,
        ]);

        $result = $this->issuer()->issue($enrollment->id);

        $this->assertSame(CertificateIssueResult::ALREADY_ISSUED, $result->outcome);
        $this->assertTrue($result->certificate->is($certificate));
        $this->assertSame(0, CertificateStatusHistory::count());
        $this->assertSame(EnrollmentStatus::InProgress, $enrollment->fresh()->status);
    }

    // ---------------------------------------------------------------- không cấp

    public function test_not_eligible_writes_nothing(): void
    {
        $this->requirements();
        $link = $this->link();
        $quiz = $this->quiz();
        $enrollment = $this->enroll();
        $this->completeMaterial($enrollment, $link);
        $this->submission($enrollment, $quiz, '69.99');

        $result = $this->issuer()->issue($enrollment->id);

        $this->assertSame(CertificateIssueResult::NOT_ELIGIBLE, $result->outcome);
        $this->assertSame(CompletionEvaluation::SCORE_BELOW_MIN, $result->evaluation->reason);
        $this->assertNull($result->certificate);
        $this->assertNothingIssued($enrollment);
    }

    public function test_missing_required_quiz_is_not_issued(): void
    {
        $this->requirements();
        $link = $this->link();
        $done = $this->quiz();
        $this->quiz();
        $enrollment = $this->enroll();
        $this->completeMaterial($enrollment, $link);
        $this->submission($enrollment, $done, '100.00');

        $result = $this->issuer()->issue($enrollment->id);

        $this->assertSame(CertificateIssueResult::NOT_ELIGIBLE, $result->outcome);
        $this->assertSame(CompletionEvaluation::MISSING_REQUIRED_QUIZ, $result->evaluation->reason);
        $this->assertNothingIssued($enrollment);
    }

    public function test_empty_material_scope_is_not_issued(): void
    {
        $this->requirements('0.00', 0);
        CourseDocument::factory()->for($this->course)->retired(at: now()->subDay())->create();
        $quiz = $this->quiz();
        $enrollment = $this->enroll();
        $this->submission($enrollment, $quiz, '100.00');

        $result = $this->issuer()->issue($enrollment->id);

        $this->assertSame(CertificateIssueResult::NOT_ELIGIBLE, $result->outcome);
        $this->assertSame(CompletionEvaluation::NO_MATERIAL_SCOPE, $result->evaluation->reason);
        $this->assertNothingIssued($enrollment);
    }

    public function test_optional_quiz_does_not_affect_issuance(): void
    {
        $enrollment = $this->eligibleEnrollment();
        $this->quiz(required: false); // quiz không bắt buộc chưa làm

        $this->assertSame(CertificateIssueResult::ISSUED, $this->issuer()->issue($enrollment->id)->outcome);
        $this->assertSame('80.00', Certificate::query()->sole()->final_score);
    }

    public function test_optional_quiz_score_does_not_count(): void
    {
        $this->requirements();
        $link = $this->link();
        $required = $this->quiz();
        $optional = $this->quiz(required: false);
        $enrollment = $this->enroll();
        $this->completeMaterial($enrollment, $link);
        $this->submission($enrollment, $required, '60.00');
        $this->submission($enrollment, $optional, '100.00');

        $this->assertSame(CertificateIssueResult::NOT_ELIGIBLE, $this->issuer()->issue($enrollment->id)->outcome);
        $this->assertNothingIssued($enrollment);
    }

    public function test_practice_submission_does_not_count(): void
    {
        $this->requirements();
        $link = $this->link();
        $quiz = $this->quiz();
        $enrollment = $this->enroll();
        $this->completeMaterial($enrollment, $link);
        $this->submission($enrollment, $quiz, '100.00', practice: true);

        $result = $this->issuer()->issue($enrollment->id);

        $this->assertSame(CertificateIssueResult::NOT_ELIGIBLE, $result->outcome);
        $this->assertSame(CompletionEvaluation::MISSING_REQUIRED_QUIZ, $result->evaluation->reason);
        $this->assertNothingIssued($enrollment);
    }

    public function test_completed_enrollment_without_certificate_is_not_in_progress(): void
    {
        $this->requirements('0.00', 0);
        $this->link();
        $this->quiz();
        $enrollment = Enrollment::factory()->for($this->student)->for($this->course)->completed()->create();

        $result = $this->issuer()->issue($enrollment->id);

        $this->assertSame(CertificateIssueResult::NOT_IN_PROGRESS, $result->outcome);
        $this->assertSame(0, Certificate::count());
        $this->assertSame(0, CertificateStatusHistory::count());
    }

    public function test_unknown_enrollment_is_not_found(): void
    {
        $this->assertSame(CertificateIssueResult::NOT_FOUND, $this->issuer()->issue(999_999)->outcome);
        $this->assertSame(0, Certificate::count());
    }

    // ---------------------------------------------------------------- rollback toàn bộ

    public function test_history_insert_failure_rolls_back_certificate_and_enrollment(): void
    {
        $enrollment = $this->eligibleEnrollment();
        CertificateStatusHistory::creating(fn () => throw new RuntimeException('history failed'));

        try {
            $this->issuer()->issue($enrollment->id);
            $this->fail('Phải ném lỗi khi ghi lịch sử thất bại.');
        } catch (RuntimeException $exception) {
            $this->assertSame('history failed', $exception->getMessage());
        }

        $this->assertSame(0, Certificate::count());
        $this->assertSame(0, CertificateStatusHistory::count());
        $this->assertNothingIssued($enrollment);
    }

    public function test_enrollment_update_failure_rolls_back_certificate_and_history(): void
    {
        $enrollment = $this->eligibleEnrollment();
        Enrollment::updating(fn () => throw new RuntimeException('enrollment failed'));

        try {
            $this->issuer()->issue($enrollment->id);
            $this->fail('Phải ném lỗi khi cập nhật enrollment thất bại.');
        } catch (RuntimeException $exception) {
            $this->assertSame('enrollment failed', $exception->getMessage());
        }

        $this->assertSame(0, Certificate::count());
        $this->assertSame(0, CertificateStatusHistory::count());
        $this->assertNothingIssued($enrollment);
    }

    // ---------------------------------------------------------------- mã chứng chỉ

    public function test_code_collision_is_retried_with_a_new_code(): void
    {
        $this->existingCertificate('TAKEN001');
        $this->existingCertificate('TAKEN002', '2025'); // cùng đuôi, khác năm → vẫn trùng UNIQUE đuôi
        $enrollment = $this->eligibleEnrollment();
        $codes = $this->fixedCodes(['TAKEN001', 'TAKEN002', 'FRESH003']);

        $result = $this->issuer()->issue($enrollment->id);

        $this->assertSame(CertificateIssueResult::ISSUED, $result->outcome);
        $this->assertSame(3, $codes->calls);
        $this->assertSame('FRESH003', $result->certificate->certificate_code_suffix);
        $this->assertSame(3, Certificate::count());
        $this->assertSame(EnrollmentStatus::Completed, $enrollment->fresh()->status);
    }

    public function test_more_than_five_collisions_rolls_back(): void
    {
        $this->existingCertificate('TAKEN001');
        $enrollment = $this->eligibleEnrollment();
        $codes = $this->fixedCodes(['TAKEN001']);

        try {
            $this->issuer()->issue($enrollment->id);
            $this->fail('Phải ném lỗi khi hết số lần sinh mã.');
        } catch (CertificateIssuanceException $exception) {
            $this->assertStringNotContainsString('TAKEN001', $exception->getMessage());
        }

        $this->assertSame(CertificateIssuer::CODE_ATTEMPTS, $codes->calls);
        $this->assertSame(1, Certificate::count());
        $this->assertSame(0, CertificateStatusHistory::count());
        $this->assertNothingIssued($enrollment);
    }

    public function test_unrelated_database_error_is_not_retried(): void
    {
        $enrollment = $this->eligibleEnrollment();
        $codes = $this->fixedCodes(['FRESH001', 'FRESH002']);
        Certificate::creating(fn () => throw new QueryException('sqlite', 'insert into "certificates"', [], new PDOException('disk I/O error')));

        $this->expectException(QueryException::class);
        try {
            $this->issuer()->issue($enrollment->id);
        } finally {
            $this->assertSame(1, $codes->calls);
            $this->assertSame(0, Certificate::count());
            $this->assertNothingIssued($enrollment);
        }
    }

    public function test_unrelated_unique_violation_is_not_retried(): void
    {
        $enrollment = $this->eligibleEnrollment();
        $codes = $this->fixedCodes(['FRESH001', 'FRESH002']);
        Certificate::creating(fn () => throw new UniqueConstraintViolationException(
            'sqlite', 'insert into "certificates"', [], new PDOException('UNIQUE constraint failed: other_table.code'),
        ));

        $this->expectException(UniqueConstraintViolationException::class);
        try {
            $this->issuer()->issue($enrollment->id);
        } finally {
            $this->assertSame(1, $codes->calls);
            $this->assertNothingIssued($enrollment);
        }
    }

    // ---------------------------------------------------------------- trùng enrollment_id (request song song)

    public function test_duplicate_enrollment_conflict_returns_competitor_certificate(): void
    {
        $enrollment = $this->eligibleEnrollment();
        $this->simulateCompetitorOnEnrollmentConflict($enrollment, insertCompetitor: true);

        $result = $this->issuer()->issue($enrollment->id);

        $this->assertSame(CertificateIssueResult::ALREADY_ISSUED, $result->outcome);
        $this->assertSame('COMPET01', $result->certificate->certificate_code_suffix);
        $this->assertSame(1, Certificate::count());
    }

    public function test_duplicate_enrollment_conflict_without_certificate_is_rethrown(): void
    {
        $enrollment = $this->eligibleEnrollment();
        $this->simulateCompetitorOnEnrollmentConflict($enrollment, insertCompetitor: false);

        $this->expectException(UniqueConstraintViolationException::class);
        try {
            $this->issuer()->issue($enrollment->id);
        } finally {
            $this->assertSame(0, Certificate::count());
            $this->assertNothingIssued($enrollment);
        }
    }

    /**
     * INSERT chứng chỉ báo trùng UNIQUE(enrollment_id) như MySQL khi request song song đã commit trước; sau khi
     * transaction cấp rollback, (tùy chọn) ghi chứng chỉ của "request thắng" bằng câu lệnh thô.
     */
    private function simulateCompetitorOnEnrollmentConflict(Enrollment $enrollment, bool $insertCompetitor): void
    {
        Certificate::creating(fn () => throw new UniqueConstraintViolationException(
            'mysql', 'insert into `certificates`', [],
            new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '{$enrollment->id}' for key 'certificates.certificates_enrollment_id_unique'"),
        ));

        $done = false;
        Event::listen(TransactionRolledBack::class, function () use ($enrollment, $insertCompetitor, &$done) {
            if ($done || ! $insertCompetitor) {
                return;
            }
            $done = true;
            DB::table('certificates')->insert([
                'enrollment_id' => $enrollment->id,
                'user_id' => $enrollment->user_id,
                'course_id' => $enrollment->course_id,
                'certificate_code' => 'EDUAI-2026-COMPET01',
                'certificate_code_suffix' => 'COMPET01',
                'student_name_snapshot' => 'x',
                'course_title_snapshot' => 'y',
                'final_score' => '80.00',
                'learning_material_percent' => 100,
                'issued_at' => now(),
                'status' => 'issued',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }
}
