<?php

namespace Tests\Feature\Certificates\Concerns;

use App\Models\Course;
use App\Models\CourseCompletionRequirement;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\Submission;
use App\Models\User;
use App\Services\Certificates\CertificateCodeGenerator;
use Carbon\CarbonInterface;

/**
 * Dữ liệu kiểm thử chung cho P0.3-3B: khóa học có điều kiện hoàn thành, học liệu, quiz bắt buộc/không bắt buộc,
 * enrollment, tiến độ và bài nộp. Lớp dùng trait phải khai báo $student, $course (khởi tạo trong setUp).
 */
trait BuildsCompletableCourse
{
    protected function requirements(string $minScore = '70.00', int $materialPercent = 100, ?Course $course = null): void
    {
        CourseCompletionRequirement::factory()->for($course ?? $this->course)->create([
            'min_final_score' => $minScore,
            'required_learning_material_percent' => $materialPercent,
            'video_watch_threshold_percent' => 80,
        ]);
    }

    protected function link(?Course $course = null): CourseDocument
    {
        return CourseDocument::factory()->for($course ?? $this->course)->create();
    }

    /**
     * Quiz khóa học đã duyệt, gắn vào khóa học; có 5 câu hỏi hợp lệ (đáp án đúng 'A') để làm bài qua API.
     */
    protected function quiz(bool $required = true, ?Course $course = null): Quiz
    {
        $quiz = Quiz::factory()->approved()->create(['question_count' => 5]);
        Question::factory()->count(5)->for($quiz)->create(['correct_answer' => 'A']);
        CourseQuiz::factory()->for($course ?? $this->course)->for($quiz)->create(['is_required' => $required]);

        return $quiz;
    }

    protected function enroll(?User $user = null, ?Course $course = null): Enrollment
    {
        return Enrollment::factory()->for($user ?? $this->student)->for($course ?? $this->course)->create();
    }

    /**
     * Ghi tiến độ trực tiếp (không qua API – không kích hoạt xét cấp chứng chỉ).
     */
    protected function completeMaterial(Enrollment $enrollment, CourseDocument $link): void
    {
        (new EnrollmentDocumentProgress)->forceFill([
            'enrollment_id' => $enrollment->id,
            'document_id' => $link->document_id,
            'is_completed' => true,
            'completion_method' => 'student_confirmation',
            'completed_at' => now(),
        ])->save();
    }

    /**
     * Bài nộp ghi trực tiếp (không qua API – không kích hoạt xét cấp chứng chỉ).
     */
    protected function submission(Enrollment $enrollment, Quiz $quiz, string $score, bool $practice = false): Submission
    {
        $factory = Submission::factory();

        return ($practice ? $factory->practice() : $factory)->create([
            'enrollment_id' => $enrollment->id,
            'quiz_id' => $quiz->id,
            'score' => $score,
        ]);
    }

    /**
     * Enrollment đủ điều kiện: 1 học liệu đã hoàn thành, 1 quiz bắt buộc 80 điểm, ngưỡng 70 / 100%.
     */
    protected function eligibleEnrollment(?User $user = null, ?Course $course = null): Enrollment
    {
        $course ??= $this->course;
        $this->requirements('70.00', 100, $course);
        $link = $this->link($course);
        $quiz = $this->quiz(course: $course);
        $enrollment = $this->enroll($user, $course);
        $this->completeMaterial($enrollment, $link);
        $this->submission($enrollment, $quiz, '80.00');

        return $enrollment;
    }

    /**
     * Bộ sinh mã trả lần lượt các đuôi cho trước (lặp lại đuôi cuối khi hết) và đếm số lần gọi.
     *
     * @param  list<string>  $suffixes
     */
    protected function fixedCodes(array $suffixes): CertificateCodeGenerator
    {
        $generator = new class($suffixes) extends CertificateCodeGenerator
        {
            public int $calls = 0;

            /** @param list<string> $suffixes */
            public function __construct(private array $suffixes) {}

            public function generate(CarbonInterface $issuedAt): array
            {
                $suffix = $this->suffixes[min($this->calls, count($this->suffixes) - 1)];
                $this->calls++;

                return ['code' => self::compose($issuedAt, $suffix), 'suffix' => $suffix];
            }
        };
        $this->app->instance(CertificateCodeGenerator::class, $generator);

        return $generator;
    }
}
