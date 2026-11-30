<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\ResolvesCourse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Courses\Quizzes\GenerateCourseQuizRequest;
use App\Http\Requests\Admin\Courses\Quizzes\RejectCourseQuizRequest;
use App\Http\Resources\Admin\AdminAiQuizResource;
use App\Models\Course;
use App\Models\Quiz;
use App\Services\Ai\CourseQuizGenerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Quiz do AI tạo từ học liệu của khóa học (AI-MVP; route auth:sanctum + role:admin, CoursePolicy::manageStructure).
 * {course}, {quiz} nhận dạng chuỗi số, tìm trong phạm vi khóa học (không route binding). Gắn quiz đã duyệt vào khóa học
 * dùng API sẵn có POST /admin/courses/{course}/quizzes.
 */
class AdminCourseAiQuizController extends Controller
{
    use ResolvesCourse;

    public function __construct(private readonly CourseQuizGenerationService $service) {}

    /**
     * GET /api/admin/courses/{course}/ai-quizzes – quiz AI có nguồn là học liệu của khóa học, mới nhất trước.
     */
    public function index(string $course): AnonymousResourceCollection
    {
        $found = $this->authorizedCourse($course);

        return AdminAiQuizResource::collection(
            $this->service->quizzesOf($found)->with(['document:id,title', 'courseQuiz'])->latest('id')->get()
        );
    }

    /**
     * GET /api/admin/courses/{course}/ai-quizzes/{quiz} – xem trước kèm câu hỏi, đáp án đúng, giải thích.
     */
    public function show(string $course, string $quiz): AdminAiQuizResource
    {
        return new AdminAiQuizResource($this->findQuiz($this->authorizedCourse($course), $quiz)->load(['document:id,title', 'courseQuiz', 'questions']));
    }

    /**
     * POST /api/admin/courses/{course}/ai-quizzes {document_id, question_count} → 201 quiz pending kèm câu hỏi.
     */
    public function store(GenerateCourseQuizRequest $request, string $course): JsonResponse
    {
        $found = $this->authorizedCourse($course);
        $quiz = $this->service->generate($found, $request->user(), (int) $request->validated('document_id'), (int) $request->validated('question_count'));

        return (new AdminAiQuizResource($quiz->load(['document:id,title', 'courseQuiz'])))->response()->setStatusCode(201);
    }

    /**
     * POST /api/admin/courses/{course}/ai-quizzes/{quiz}/approve – chỉ khi đang pending.
     */
    public function approve(Request $request, string $course, string $quiz): AdminAiQuizResource
    {
        $found = $this->authorizedCourse($course);
        $approved = $this->service->approve($found, $this->findQuiz($found, $quiz), $request->user());

        return new AdminAiQuizResource($approved->load(['document:id,title', 'courseQuiz']));
    }

    /**
     * POST /api/admin/courses/{course}/ai-quizzes/{quiz}/reject {review_note} – chỉ khi đang pending.
     */
    public function reject(RejectCourseQuizRequest $request, string $course, string $quiz): AdminAiQuizResource
    {
        $found = $this->authorizedCourse($course);
        $rejected = $this->service->reject($found, $this->findQuiz($found, $quiz), $request->user(), trim((string) $request->validated('review_note')));

        return new AdminAiQuizResource($rejected->load(['document:id,title', 'courseQuiz']));
    }

    private function authorizedCourse(string $course): Course
    {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);

        return $found;
    }

    private function findQuiz(Course $course, string $quiz): Quiz
    {
        $id = filter_var(ltrim($quiz, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return ($id === false ? null : $this->service->quizzesOf($course)->whereKey($id)->first())
            ?? abort(404, 'Không tìm thấy quiz AI của khóa học.');
    }
}
