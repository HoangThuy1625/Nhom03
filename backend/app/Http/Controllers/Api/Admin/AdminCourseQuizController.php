<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\ResolvesCourse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Courses\Quizzes\AttachCourseQuizRequest;
use App\Http\Requests\Admin\Courses\Quizzes\UpdateCourseQuizRequest;
use App\Http\Resources\Admin\AdminCourseQuizResource;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\CourseQuiz;
use App\Services\Courses\CourseQuizService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * API quản lý quiz của một khóa học (P0.2b-4; route: auth:sanctum + role:admin).
 *
 * {course} và {quiz} được tìm trong controller sau middleware role (không route binding). {quiz} là ID quiz và luôn
 * được tìm TRONG phạm vi khóa học: quiz không gắn với khóa học này (khóa học khác, quiz cá nhân, không tồn tại) → 404.
 */
class AdminCourseQuizController extends Controller
{
    use ResolvesCourse;

    public function __construct(private readonly CourseQuizService $quizzes) {}

    /**
     * GET /api/admin/courses/{course}/quizzes – theo sort_order.
     */
    public function index(string $course): AnonymousResourceCollection
    {
        $found = $this->findCourse($course);
        Gate::authorize('view', $found);

        $links = $this->linksOf($found)->orderBy('sort_order')->orderBy('id')->get();
        $collection = AdminCourseQuizResource::collection($links);
        $materials = $this->materialsOf($found);
        $collection->collection->each(fn (AdminCourseQuizResource $resource) => $resource->withCourseMaterials($materials));

        return $collection;
    }

    /**
     * POST /api/admin/courses/{course}/quizzes – {quiz_id, is_required?, sort_order?} → 201.
     */
    public function store(AttachCourseQuizRequest $request, string $course): JsonResponse
    {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);

        $sortOrder = $request->validated('sort_order');
        $link = $this->quizzes->attach(
            $found,
            (int) $request->validated('quiz_id'),
            $request->boolean('is_required'),
            $sortOrder === null ? null : (int) $sortOrder,
        );

        return $this->resource($found, $link)->response()->setStatusCode(201);
    }

    /**
     * PATCH /api/admin/courses/{course}/quizzes/{quiz} – chỉ is_required, sort_order.
     */
    public function update(UpdateCourseQuizRequest $request, string $course, string $quiz): AdminCourseQuizResource
    {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);
        $link = $this->findLink($found, $quiz);

        $validated = $request->validated();
        $this->quizzes->update(
            $found,
            $link,
            array_key_exists('is_required', $validated) ? $request->boolean('is_required') : null,
            array_key_exists('sort_order', $validated) ? (int) $validated['sort_order'] : null,
        );

        return $this->resource($found, $link);
    }

    /**
     * DELETE /api/admin/courses/{course}/quizzes/{quiz} – chỉ gỡ liên kết; quiz và câu hỏi giữ nguyên.
     */
    public function destroy(string $course, string $quiz): JsonResponse
    {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);
        $link = $this->findLink($found, $quiz);

        $this->quizzes->detach($found, $link);

        return response()->json(['message' => 'Đã gỡ quiz khỏi khóa học.']);
    }

    /**
     * Liên kết quiz của khóa học, kèm quiz (kể cả đã xóa mềm), số câu thực tế và tài liệu nguồn (chỉ cột nhẹ).
     */
    private function linksOf(Course $course): Builder
    {
        return CourseQuiz::query()
            ->where('course_id', $course->id)
            ->with(['quiz' => fn ($q) => $q->withCount('questions')->with('document:id,scope,title,deleted_at')]);
    }

    private function findLink(Course $course, string $quizId): CourseQuiz
    {
        $id = filter_var(ltrim($quizId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $link = $id === false ? null : $this->linksOf($course)->where('quiz_id', $id)->first();

        return $link ?? abort(404, 'Không tìm thấy quiz trong khóa học.');
    }

    private function resource(Course $course, CourseQuiz $link): AdminCourseQuizResource
    {
        $fresh = $this->linksOf($course)->whereKey($link->id)->firstOrFail();

        return (new AdminCourseQuizResource($fresh))->withCourseMaterials($this->materialsOf($course));
    }

    /**
     * @return Collection<int, CourseDocument>
     */
    private function materialsOf(Course $course): Collection
    {
        return CourseDocument::query()->where('course_id', $course->id)->get(['document_id', 'retired_at'])->keyBy('document_id');
    }
}
