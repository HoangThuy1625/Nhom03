<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseStatus;
use App\Enums\DocumentScope;
use App\Enums\EnrollmentStatus;
use App\Enums\MaterialType;
use App\Enums\QuizReviewStatus;
use App\Enums\QuizScope;
use App\Models\Course;
use App\Models\CourseCompletionRequirement;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\CourseStatusHistory;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * P0.2b-1 – model, quan hệ, cast, scope và bảo vệ gán hàng loạt (đối chiếu migration P0.2a).
 */
class CourseModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_relationships_and_casts(): void
    {
        $admin = User::factory()->admin()->create();
        $course = Course::factory()->for($admin, 'creator')->published()->create();
        $courseDocument = CourseDocument::factory()->for($course)->create();
        $courseQuiz = CourseQuiz::factory()->for($course)->create();
        $requirement = CourseCompletionRequirement::factory()->for($course)->create();
        $enrollment = Enrollment::factory()->for($course)->create();
        $history = CourseStatusHistory::factory()->for($course)->create(['performed_by' => $admin->id]);

        $course->refresh();
        $this->assertSame(CourseStatus::Published, $course->status);
        $this->assertTrue($course->isPublished());
        $this->assertInstanceOf(Carbon::class, $course->published_at);
        $this->assertTrue($course->creator->is($admin));
        $this->assertTrue($course->courseDocuments->first()->is($courseDocument));
        $this->assertTrue($course->courseQuizzes->first()->is($courseQuiz));
        $this->assertTrue($course->completionRequirement->is($requirement));
        $this->assertTrue($course->enrollments->first()->is($enrollment));
        $this->assertTrue($course->statusHistories->first()->is($history));
        $this->assertTrue($admin->createdCourses->first()->is($course));
    }

    public function test_published_scope_excludes_drafts_and_soft_deleted_courses(): void
    {
        $published = Course::factory()->published()->create();
        Course::factory()->create();
        Course::factory()->published()->create()->delete();

        $this->assertSame([$published->id], Course::published()->pluck('id')->all());
        $this->assertSame(1, Course::onlyTrashed()->count());
    }

    public function test_course_mass_assignment_only_accepts_content_fields(): void
    {
        $course = new Course;
        $course->fill([
            'title' => 'Cấu trúc dữ liệu',
            'subject' => 'Tin học',
            'status' => 'published',
            'created_by' => 1,
            'published_at' => now(),
            'cover_image_path' => 'x.png',
        ]);

        $this->assertSame('Cấu trúc dữ liệu', $course->title);
        $this->assertSame(CourseStatus::Draft, $course->status);
        $this->assertNull($course->created_by);
        $this->assertNull($course->published_at);
        $this->assertNull($course->cover_image_path);
    }

    public function test_course_document_retire_scope_and_visibility_for_enrollments(): void
    {
        $course = Course::factory()->published()->create();
        $active = CourseDocument::factory()->for($course)->create(['sort_order' => 1]);
        $retiredAt = Carbon::parse('2026-11-20 10:00:00');
        $retired = CourseDocument::factory()->for($course)->retired(at: $retiredAt)->create(['sort_order' => 2]);

        $this->assertFalse($active->isRetired());
        $this->assertTrue($retired->fresh()->isRetired());
        $this->assertInstanceOf(Carbon::class, $retired->fresh()->retired_at);
        $this->assertSame('admin', $retired->fresh()->retiredBy->role);
        $this->assertSame([$active->id], $course->courseDocuments()->active()->pluck('id')->all());

        // Đăng ký TRƯỚC thời điểm ngừng sử dụng: thấy cả hai; đăng ký SAU: chỉ thấy học liệu đang dùng
        $early = Enrollment::factory()->for($course)->create(['enrolled_at' => $retiredAt->copy()->subDay()]);
        $late = Enrollment::factory()->for($course)->create(['enrolled_at' => $retiredAt->copy()->addMinute()]);
        $sameMoment = Enrollment::factory()->for($course)->create(['enrolled_at' => $retiredAt]);

        $visible = fn (Enrollment $e) => $course->courseDocuments()->visibleToEnrollment($e->fresh())->orderBy('id')->pluck('id')->all();
        $this->assertSame([$active->id, $retired->id], $visible($early));
        $this->assertSame([$active->id], $visible($late));
        $this->assertSame([$active->id], $visible($sameMoment), 'enrolled_at = retired_at: không thấy (điều kiện là enrolled_at < retired_at)');
    }

    public function test_course_document_points_to_course_material_even_when_soft_deleted(): void
    {
        $courseDocument = CourseDocument::factory()->create();
        $document = $courseDocument->document;

        $this->assertSame(DocumentScope::Course, $document->scope);
        $this->assertStringStartsWith('course-materials/'.$courseDocument->course_id.'/', $document->file_path);
        $this->assertTrue($document->courseDocuments->first()->is($courseDocument));

        $document->delete();
        $this->assertTrue($courseDocument->fresh()->document->trashed());
    }

    public function test_course_quiz_defaults_and_relationships(): void
    {
        $courseQuiz = CourseQuiz::factory()->create();

        $this->assertFalse($courseQuiz->fresh()->is_required);
        $this->assertSame(0, $courseQuiz->fresh()->sort_order);
        $this->assertTrue($courseQuiz->quiz->courseQuiz->is($courseQuiz));

        $courseQuiz->quiz->delete();
        $this->assertTrue($courseQuiz->fresh()->quiz->trashed(), 'Liên kết vẫn trỏ tới quiz đã xóa mềm');

        $courseQuiz->fill(['course_id' => 999, 'quiz_id' => 999, 'is_required' => true, 'sort_order' => 3]);
        $this->assertNotSame(999, $courseQuiz->course_id);
        $this->assertNotSame(999, $courseQuiz->quiz_id);
        $this->assertFalse($courseQuiz->is_required, 'is_required chỉ do service đặt');
        $this->assertSame(3, $courseQuiz->sort_order);
    }

    public function test_quiz_relationships_casts_and_approved_scope(): void
    {
        $reviewer = User::factory()->admin()->create();
        $approved = Quiz::factory()->approved($reviewer)->create();
        Quiz::factory()->forCourse()->create();
        Quiz::factory()->rejected()->create();
        $personal = Quiz::factory()->create();
        Question::factory()->count(2)->for($approved)->create();

        $approved->refresh();
        $this->assertSame(QuizScope::Course, $approved->scope);
        $this->assertSame(QuizReviewStatus::Approved, $approved->review_status);
        $this->assertTrue($approved->isApproved());
        $this->assertTrue($approved->generated_by_ai);
        $this->assertSame(5, $approved->question_count);
        $this->assertInstanceOf(Carbon::class, $approved->generated_at);
        $this->assertInstanceOf(Carbon::class, $approved->reviewed_at);
        $this->assertTrue($approved->reviewer->is($reviewer));
        $this->assertSame('admin', $approved->creator->role, 'created_by là người yêu cầu tạo (admin), không phải AI');
        $this->assertSame(DocumentScope::Course, $approved->document->scope);
        $this->assertCount(2, $approved->questions);
        $this->assertSame([$approved->id], Quiz::approved()->pluck('id')->all());

        $personal->refresh();
        $this->assertSame(QuizScope::Personal, $personal->scope);
        $this->assertNull($personal->review_status);
        $this->assertTrue($personal->creator->is($personal->document->user));

        $personal->fill(['title' => 'Đổi tên', 'scope' => 'course', 'review_status' => 'approved', 'created_by' => 999, 'question_count' => 20]);
        $this->assertSame('Đổi tên', $personal->title);
        $this->assertSame(QuizScope::Personal, $personal->scope);
        $this->assertNull($personal->review_status);
        $this->assertNotSame(999, $personal->created_by);
        $this->assertSame(5, $personal->question_count);
    }

    public function test_question_hides_answer_and_explanation_and_casts_choices(): void
    {
        $question = Question::factory()->create()->fresh();

        $this->assertIsArray($question->choices_json);
        $this->assertSame(['A', 'B', 'C', 'D'], array_column($question->choices_json, 'key'));
        $this->assertSame('A', $question->correct_answer);
        $this->assertArrayNotHasKey('correct_answer', $question->toArray());
        $this->assertArrayNotHasKey('explanation', $question->toArray());
        $this->assertStringNotContainsString('Giải thích', $question->toJson());

        // Model không có cột nào được gán hàng loạt: Laravel từ chối hẳn (không lặng lẽ bỏ qua)
        try {
            $question->fill(['correct_answer' => 'B', 'quiz_id' => 999]);
            $this->fail('Câu hỏi không được gán hàng loạt');
        } catch (MassAssignmentException) {
            $this->assertSame('A', $question->correct_answer);
        }
    }

    public function test_enrollment_casts_default_status_and_unique_pair(): void
    {
        $student = User::factory()->create();
        $course = Course::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($course)->create()->fresh();

        $this->assertSame(EnrollmentStatus::InProgress, $enrollment->status);
        $this->assertInstanceOf(Carbon::class, $enrollment->enrolled_at);
        $this->assertNull($enrollment->completed_at);
        $this->assertTrue($student->enrollments->first()->is($enrollment));
        $this->assertTrue($enrollment->course->is($course));

        try {
            $enrollment->fill(['status' => 'completed', 'user_id' => 999, 'enrolled_at' => now()->subYear()]);
            $this->fail('Enrollment không được gán hàng loạt');
        } catch (MassAssignmentException) {
            $this->assertSame(EnrollmentStatus::InProgress, $enrollment->status);
            $this->assertSame($student->id, $enrollment->user_id);
        }

        $this->expectException(UniqueConstraintViolationException::class);
        Enrollment::factory()->for($student)->for($course)->create();
    }

    public function test_completion_requirement_and_status_history_casts(): void
    {
        $requirement = CourseCompletionRequirement::factory()->create(['min_final_score' => 85.5])->fresh();
        $this->assertSame('85.50', $requirement->min_final_score);
        $this->assertSame(80, $requirement->required_learning_material_percent);
        $this->assertSame(90, $requirement->video_watch_threshold_percent);

        $history = CourseStatusHistory::factory()->create(['from_status' => 'published', 'to_status' => 'draft', 'reason' => 'Cập nhật'])->fresh();
        $this->assertSame(CourseStatus::Published, $history->from_status);
        $this->assertSame(CourseStatus::Draft, $history->to_status);
        $this->assertInstanceOf(Carbon::class, $history->performed_at);
        $this->assertSame('admin', $history->performedBy->role);
        $this->assertFalse($history->usesTimestamps(), 'Bảng append-only không có created_at/updated_at');

        $this->expectException(MassAssignmentException::class);
        $history->fill(['reason' => 'Sửa lịch sử']);
    }

    public function test_document_scope_casts_defaults_soft_delete_and_quiz_reference(): void
    {
        $student = User::factory()->create();
        $personal = Document::factory()->for($student)->create()->fresh();
        $material = Document::factory()->courseMaterial()->create();

        $this->assertSame(DocumentScope::Personal, $personal->scope);
        $this->assertSame(MaterialType::Document, $personal->material_type);
        $this->assertSame([$personal->id], Document::personal()->pluck('id')->all());
        $this->assertSame([$material->id], Document::courseMaterial()->pluck('id')->all());

        // Mặc định khớp DEFAULT của migration; scope/user_id không gán hàng loạt được
        $new = new Document(['title' => 'Mới', 'scope' => 'course', 'user_id' => 999]);
        $this->assertSame(DocumentScope::Personal, $new->scope);
        $this->assertNull($new->user_id);

        // Tham chiếu từ quiz – kể cả quiz đã xóa mềm
        $this->assertFalse($personal->isReferencedByQuizzes());
        $quiz = Quiz::factory()->for($personal)->create();
        $this->assertTrue($personal->isReferencedByQuizzes());
        $quiz->delete();
        $this->assertTrue($personal->isReferencedByQuizzes());
        $this->assertCount(0, $personal->quizzes);

        // Soft delete
        $personal->delete();
        $this->assertNull(Document::find($personal->id));
        $this->assertTrue(Document::withTrashed()->find($personal->id)->trashed());
        $this->assertSame([], Document::personal()->pluck('id')->all());
    }
}
