<?php

namespace Tests\Support;

use App\Models\Course;
use App\Models\CourseCompletionRequirement;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;

/**
 * Dựng khóa học draft đạt đủ điều kiện công bố (ERD_DATABASE_STATUS.md mục 4.2) bằng factory –
 * chỉ dùng trong test; ứng dụng không có cơ chế bỏ qua điều kiện.
 */
trait BuildsPublishableCourse
{
    /**
     * @return array{course: Course, material: CourseDocument, quiz: Quiz, link: CourseQuiz}
     */
    protected function publishableCourse(?User $admin = null, int $questionCount = 5): array
    {
        $admin ??= User::factory()->admin()->create();
        $course = Course::factory()->for($admin, 'creator')->create();
        CourseCompletionRequirement::factory()->for($course)->create();
        $material = CourseDocument::factory()->for($course)->create();
        $quiz = Quiz::factory()->approved(source: $material->document)
            ->create(['created_by' => $admin->id, 'question_count' => $questionCount]);
        Question::factory()->count($questionCount)->for($quiz)->create();
        $link = CourseQuiz::factory()->for($course)->for($quiz)->required()->create();

        return ['course' => $course->fresh(), 'material' => $material, 'quiz' => $quiz, 'link' => $link];
    }
}
