<?php

namespace Tests\Feature\Certificates;

use App\Enums\EnrollmentStatus;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\Certificates\Concerns\BuildsCompletableCourse;
use Tests\TestCase;

/**
 * P0.3-3B – php artisan certificates:reconcile (ERD mục 4.8 "Thử lại" (c)). Chỉ SQLite in-memory.
 */
class ReconcileCertificatesCommandTest extends TestCase
{
    use BuildsCompletableCourse, RefreshDatabase;

    private const HEADERS = ['Chỉ số', 'Số lượng'];

    private User $student;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Document::STORAGE_DISK);
        $this->student = User::factory()->create();
        $this->course = Course::factory()->published()->create();
    }

    /**
     * @return list<array{string, int}>
     */
    private function rows(int $scanned, int $issued, int $already, int $notEligible, int $failed): array
    {
        return [
            ['scanned', $scanned], ['issued', $issued], ['already_issued', $already], ['not_eligible', $notEligible],
            ['not_in_progress', 0], ['not_found', 0], ['failed', $failed],
        ];
    }

    private function notEligibleEnrollment(): Enrollment
    {
        $course = Course::factory()->published()->create();
        $this->requirements('70.00', 100, $course);
        $this->link($course);
        $this->quiz(course: $course);

        return $this->enroll(User::factory()->create(), $course);
    }

    public function test_issues_eligible_and_skips_not_eligible_enrollments(): void
    {
        $eligible = $this->eligibleEnrollment();
        $notEligible = $this->notEligibleEnrollment();
        $alreadyCompleted = Enrollment::factory()->completed()->create(); // không quét

        $this->artisan('certificates:reconcile')
            ->expectsTable(self::HEADERS, $this->rows(2, 1, 0, 1, 0))
            ->assertSuccessful();

        $this->assertSame(EnrollmentStatus::Completed, $eligible->fresh()->status);
        $this->assertSame(1, Certificate::query()->where('enrollment_id', $eligible->id)->count());
        $this->assertSame(EnrollmentStatus::InProgress, $notEligible->fresh()->status);
        $this->assertSame(0, Certificate::query()->whereIn('enrollment_id', [$notEligible->id, $alreadyCompleted->id])->count());
    }

    public function test_second_run_issues_nothing_new(): void
    {
        $this->eligibleEnrollment();
        $this->artisan('certificates:reconcile')->assertSuccessful();

        // Enrollment đã completed không còn được quét
        $this->artisan('certificates:reconcile')->expectsTable(self::HEADERS, $this->rows(0, 0, 0, 0, 0))->assertSuccessful();
        $this->assertSame(1, Certificate::count());
    }

    public function test_in_progress_enrollment_with_certificate_is_reported_and_left_untouched(): void
    {
        $enrollment = $this->eligibleEnrollment();
        Certificate::factory()->create([
            'enrollment_id' => $enrollment->id, 'user_id' => $enrollment->user_id, 'course_id' => $enrollment->course_id,
        ]);

        $this->artisan('certificates:reconcile')->expectsTable(self::HEADERS, $this->rows(1, 0, 1, 0, 0))->assertSuccessful();
        $this->assertSame(EnrollmentStatus::InProgress, $enrollment->fresh()->status);
        $this->assertSame(1, Certificate::count());
    }

    public function test_one_failing_enrollment_does_not_stop_the_batch(): void
    {
        $failing = $this->eligibleEnrollment();
        $next = $this->eligibleEnrollment(User::factory()->create(), Course::factory()->published()->create());
        Enrollment::updating(function (Enrollment $enrollment) use ($failing) {
            if ($enrollment->id === $failing->id) {
                throw new RuntimeException('boom');
            }
        });
        Log::spy();

        $this->artisan('certificates:reconcile', ['--chunk' => 1])
            ->expectsTable(self::HEADERS, $this->rows(2, 1, 0, 0, 1))
            ->assertFailed();

        $this->assertSame(EnrollmentStatus::InProgress, $failing->fresh()->status);
        $this->assertSame(0, Certificate::query()->where('enrollment_id', $failing->id)->count());
        $this->assertSame(EnrollmentStatus::Completed, $next->fresh()->status);
        $this->assertSame(1, Certificate::query()->where('enrollment_id', $next->id)->count());
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $context === [
            'enrollment_id' => $failing->id, 'exception' => RuntimeException::class, 'sqlstate' => null,
        ]);
    }

    public function test_processes_all_enrollments_across_chunks_while_statuses_change(): void
    {
        $enrollments = collect(range(1, 3))->map(fn () => $this->eligibleEnrollment(
            User::factory()->create(), Course::factory()->published()->create(),
        ));

        $this->artisan('certificates:reconcile', ['--chunk' => 1])
            ->expectsTable(self::HEADERS, $this->rows(3, 3, 0, 0, 0))
            ->assertSuccessful();

        $this->assertSame(3, Certificate::count());
        $enrollments->each(fn (Enrollment $e) => $this->assertSame(EnrollmentStatus::Completed, $e->fresh()->status));
    }

    public function test_invalid_chunk_option_is_rejected(): void
    {
        foreach (['0', '1001', 'abc'] as $chunk) {
            $this->artisan('certificates:reconcile', ['--chunk' => $chunk])->assertExitCode(2);
        }
        $this->assertSame(0, Certificate::count());
    }
}
