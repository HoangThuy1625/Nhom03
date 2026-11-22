<?php

namespace App\Services\Courses;

use App\Enums\QuizScope;
use App\Exceptions\CourseRuleException;
use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\Quiz;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Liên kết quiz – khóa học do admin quản lý (P0.2b-4; ERD_DATABASE_STATUS.md mục 4.2, 4.2.1, 4.4; F10, C2).
 *
 * Thứ tự khóa dòng: courses → course_quizzes → quizzes (cùng quy ước CourseStructureGuard: khóa khóa học TRƯỚC, mọi kiểm
 * tra và thao tác ghi trong cùng transaction). Nguồn học liệu được kiểm tra trên các liên kết course_documents của
 * CHÍNH khóa học đang bị khóa, nên không thể bị gỡ/ngừng sử dụng xen giữa (các thao tác đó cũng khóa dòng courses).
 *
 * Không tạo/sao chép quiz, không sửa nội dung quiz, câu hỏi, tài liệu nguồn, người tạo hay trạng thái duyệt.
 * Điều kiện quiz bắt buộc dùng CoursePublicationChecker::requiredQuizFailures() – cùng một bộ quy tắc với công bố.
 */
class CourseQuizService
{
    /**
     * Một thông báo chung cho quiz không tồn tại, đã xóa mềm, là quiz cá nhân hoặc không do AI tạo (không tiết lộ loại nào).
     */
    public const ATTACH_NOT_FOUND = 'Không tìm thấy quiz khóa học có thể gắn.';

    public function __construct(
        private readonly CourseStructureGuard $guard,
        private readonly CoursePublicationChecker $checker,
    ) {}

    /**
     * Gắn quiz đã có vào khóa học (POST). Chỉ tạo dòng course_quizzes.
     *
     *  - quiz không tồn tại / đã xóa mềm / scope personal / không do AI tạo → 422 validation (thông báo chung);
     *  - quiz đã thuộc một khóa học (UNIQUE quiz_id) → 409;
     *  - tài liệu nguồn không phải học liệu ĐANG DÙNG của khóa học này → 422 course_quiz_source_invalid;
     *  - is_required = true: đủ điều kiện 7–9 (approved, 5–20 câu, mọi câu hợp lệ, nguồn) → nếu không 422 kèm
     *    failed_conditions;
     *  - sau enrollment đầu tiên (C2, mục 4.2.1): không thêm quiz bắt buộc (422 course_structure_locked); quiz không bắt
     *    buộc phải đã duyệt (422 course_quiz_requires_approval).
     */
    public function attach(Course $course, int $quizId, bool $isRequired, ?int $sortOrder): CourseQuiz
    {
        try {
            return DB::transaction(function () use ($course, $quizId, $isRequired, $sortOrder): CourseQuiz {
                $lockedCourse = $this->guard->lockCourse($course);
                $enrolled = $this->guard->hasEnrollments($lockedCourse);
                if ($enrolled && $isRequired) {
                    throw CourseRuleException::structureLocked();
                }

                $quiz = Quiz::query()
                    ->whereKey($quizId)
                    ->where('scope', QuizScope::Course->value)
                    ->where('generated_by_ai', true)
                    ->lockForUpdate()
                    ->first();
                if ($quiz === null) {
                    throw ValidationException::withMessages(['quiz_id' => self::ATTACH_NOT_FOUND]);
                }
                if (CourseQuiz::query()->where('quiz_id', $quiz->id)->exists()) {
                    throw CourseRuleException::quizAlreadyLinked();
                }
                if ($enrolled && ! $quiz->isApproved()) {
                    throw CourseRuleException::quizRequiresApproval();
                }
                $this->assertSourceIsActiveMaterial($lockedCourse, $quiz);
                if ($isRequired) {
                    $this->assertEligibleAsRequired($lockedCourse, $quiz);
                }

                $link = new CourseQuiz(['sort_order' => $sortOrder ?? $this->nextSortOrder($lockedCourse)]);
                $link->forceFill(['course_id' => $lockedCourse->id, 'quiz_id' => $quiz->id, 'is_required' => $isRequired])->save();

                return $link;
            });
        } catch (UniqueConstraintViolationException) {
            throw CourseRuleException::quizAlreadyLinked();
        }
    }

    /**
     * Sửa is_required và/hoặc sort_order (PATCH). Trường khác không đổi.
     *
     *  - đổi is_required sau enrollment đầu tiên → 422 course_structure_locked (C2);
     *  - false → true: kiểm tra lại TOÀN BỘ điều kiện 7–9 trên dữ liệu thật (kể cả nguồn) → 422 kèm failed_conditions;
     *  - true → false trên khóa học published khi là quiz bắt buộc cuối cùng → 422 course_quiz_last_required;
     *  - sort_order: được phép ở mọi trạng thái (không thuộc danh sách bị khóa của mục 4.2.1).
     * Khóa học published: thao tác không được làm phát sinh điều kiện công bố mới chưa đạt.
     */
    public function update(Course $course, CourseQuiz $link, ?bool $isRequired, ?int $sortOrder): CourseQuiz
    {
        return DB::transaction(function () use ($course, $link, $isRequired, $sortOrder): CourseQuiz {
            $lockedCourse = $this->guard->lockCourse($course);
            $locked = $this->lockLink($lockedCourse, $link);
            $before = $this->publicationFailuresIfPublished($lockedCourse);

            if ($isRequired !== null && $isRequired !== $locked->is_required) {
                $this->guard->assertStructureUnlocked($lockedCourse);

                if ($isRequired) {
                    $quiz = Quiz::withTrashed()->whereKey($locked->quiz_id)->lockForUpdate()->first();
                    $this->assertEligibleAsRequired($lockedCourse, $quiz);
                } else {
                    $this->assertNotLastRequiredOfPublishedCourse($lockedCourse, $locked);
                }
                $locked->forceFill(['is_required' => $isRequired]);
            }
            if ($sortOrder !== null) {
                $locked->forceFill(['sort_order' => $sortOrder]);
            }

            $locked->save();
            $this->assertPublicationPreserved($lockedCourse, $before);

            return $locked;
        });
    }

    /**
     * Gỡ liên kết (DELETE): chỉ xóa dòng course_quizzes; quiz, câu hỏi, tài liệu nguồn và file giữ nguyên.
     *
     *  - khóa học đã có enrollment → 422 course_structure_locked. Quiz bắt buộc: theo C2. Quiz KHÔNG bắt buộc: thiết kế
     *    (mục 4.2.1) chưa nêu rõ được gỡ hay không sau enrollment → chặn (không tự mở rộng quyền), chờ quyết định;
     *  - quiz bắt buộc cuối cùng của khóa học published → 422 course_quiz_last_required.
     */
    public function detach(Course $course, CourseQuiz $link): void
    {
        DB::transaction(function () use ($course, $link): void {
            $lockedCourse = $this->guard->lockCourse($course);
            $this->guard->assertStructureUnlocked($lockedCourse);
            $locked = $this->lockLink($lockedCourse, $link);
            $before = $this->publicationFailuresIfPublished($lockedCourse);

            if ($locked->is_required) {
                $this->assertNotLastRequiredOfPublishedCourse($lockedCourse, $locked);
            }

            $locked->delete();
            $this->assertPublicationPreserved($lockedCourse, $before);
        });
    }

    private function lockLink(Course $course, CourseQuiz $link): CourseQuiz
    {
        return CourseQuiz::query()
            ->whereKey($link->getKey())
            ->where('course_id', $course->id)
            ->lockForUpdate()
            ->first() ?? abort(404, 'Không tìm thấy quiz trong khóa học.');
    }

    /**
     * Mục 4.1 của P0.2b-4: tài liệu nguồn tồn tại, chưa xóa mềm, scope = course, có liên kết course_documents CHƯA
     * ngừng sử dụng với CHÍNH khóa học này (cùng định nghĩa "học liệu đang dùng" của điều kiện công bố 5 và 9).
     */
    private function assertSourceIsActiveMaterial(Course $course, Quiz $quiz): void
    {
        if (! $this->checker->activeMaterials($course)->where('document_id', $quiz->document_id)->exists()) {
            throw CourseRuleException::quizSourceInvalid();
        }
    }

    private function assertEligibleAsRequired(Course $course, ?Quiz $quiz): void
    {
        if ($quiz === null) {
            abort(404, 'Không tìm thấy quiz trong khóa học.');
        }

        $failures = $this->checker->requiredQuizFailures($course, $quiz);
        if ($failures !== []) {
            throw CourseRuleException::quizNotEligibleRequired($failures);
        }
    }

    private function assertNotLastRequiredOfPublishedCourse(Course $course, CourseQuiz $link): void
    {
        if (! $course->isPublished()) {
            return;
        }

        $hasOtherRequired = $course->courseQuizzes()
            ->where('is_required', true)
            ->whereKeyNot($link->id)
            ->exists();
        if (! $hasOtherRequired) {
            throw CourseRuleException::lastRequiredQuiz();
        }
    }

    /**
     * @return list<array{code: string, message: string, quiz_id?: int}>|null
     */
    private function publicationFailuresIfPublished(Course $course): ?array
    {
        return $course->isPublished() ? $this->checker->failures($course) : null;
    }

    /**
     * Lớp bảo vệ cuối cho khóa học published (mục 4.2): sau thao tác không được có điều kiện công bố MỚI chưa đạt.
     * (So với trước thao tác, để dữ liệu lệch có sẵn không chặn các thao tác vô hại như sắp xếp.)
     *
     * @param  list<array{code: string, message: string, quiz_id?: int}>|null  $before
     */
    private function assertPublicationPreserved(Course $course, ?array $before): void
    {
        if ($before === null) {
            return;
        }

        $key = fn (array $failure): string => $failure['code'].'#'.($failure['quiz_id'] ?? '');
        $known = array_map($key, $before);
        $introduced = array_values(array_filter(
            $this->checker->failures($course),
            fn (array $failure) => ! in_array($key($failure), $known, true),
        ));

        if ($introduced !== []) {
            throw CourseRuleException::notPublishable($introduced);
        }
    }

    private function nextSortOrder(Course $course): int
    {
        return (int) $course->courseQuizzes()->max('sort_order') + 1;
    }
}
