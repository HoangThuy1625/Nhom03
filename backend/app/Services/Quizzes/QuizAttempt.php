<?php

namespace App\Services\Quizzes;

use App\Models\Course;
use App\Models\CourseQuiz;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use Illuminate\Support\Collection;

/**
 * Kết quả QuizAttemptResolver: một quiz khóa học sinh viên được phép làm, cùng ngữ cảnh đã kiểm tra.
 * questions sắp theo questions.id tăng dần (thứ tự hiển thị lúc làm bài – ERD mục 4.7, P3-D20).
 */
final readonly class QuizAttempt
{
    /**
     * @param  Collection<int, Question>  $questions
     */
    public function __construct(
        public Course $course,
        public Enrollment $enrollment,
        public CourseQuiz $link,
        public Quiz $quiz,
        public Collection $questions,
    ) {}
}
