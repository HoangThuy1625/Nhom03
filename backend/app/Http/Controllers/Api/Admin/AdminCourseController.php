<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\ResolvesCourse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Courses\ListCoursesRequest;
use App\Http\Requests\Admin\Courses\StoreCourseRequest;
use App\Http\Requests\Admin\Courses\UnpublishCourseRequest;
use App\Http\Requests\Admin\Courses\UpdateCompletionRequirementsRequest;
use App\Http\Requests\Admin\Courses\UpdateCourseRequest;
use App\Http\Resources\Admin\AdminCourseResource;
use App\Http\Resources\Admin\CourseStatusHistoryResource;
use App\Http\Resources\CourseCompletionRequirementResource;
use App\Models\Course;
use App\Services\Courses\CourseLifecycleService;
use App\Services\Courses\CoursePublicationChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * API quản lý khóa học của admin (route: auth:sanctum + role:admin; policy kiểm tra trên từng khóa học).
 * Lỗi nghiệp vụ do CourseRuleException trả về { message, code } (409/422).
 */
class AdminCourseController extends Controller
{
    use ResolvesCourse;

    public function __construct(private readonly CourseLifecycleService $courses) {}

    /**
     * GET /api/admin/courses
     */
    public function index(ListCoursesRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Course::class);
        $filters = $request->validated();

        $query = Course::query()->with('creator:id,full_name')->withCount('enrollments');

        if (filled($filters['status'] ?? null)) {
            $query->where('status', $filters['status']);
        }
        if (filled($filters['q'] ?? null)) {
            $keyword = '%'.addcslashes($filters['q'], '%_\\').'%';
            $query->where(fn ($q) => $q->where('title', 'like', $keyword)->orWhere('subject', 'like', $keyword));
        }

        $page = $query->latest()->latest('id')
            ->paginate($filters['per_page'] ?? ListCoursesRequest::DEFAULT_PER_PAGE)
            ->withQueryString();

        return AdminCourseResource::collection($page);
    }

    /**
     * POST /api/admin/courses – created_by luôn là admin đang đăng nhập; trạng thái luôn draft.
     */
    public function store(StoreCourseRequest $request): JsonResponse
    {
        Gate::authorize('create', Course::class);

        $course = $this->courses->create($request->user(), $request->validated());

        return $this->detail($course)->response()->setStatusCode(201);
    }

    /**
     * GET /api/admin/courses/{course} – kèm kết quả kiểm tra điều kiện công bố (chỉ đọc).
     */
    public function show(string $course, CoursePublicationChecker $checker): AdminCourseResource
    {
        $found = $this->findCourse($course);
        Gate::authorize('view', $found);

        return $this->detail($found)->withPublication($checker->failures($found));
    }

    /**
     * PATCH /api/admin/courses/{course}
     */
    public function update(UpdateCourseRequest $request, string $course): AdminCourseResource
    {
        $found = $this->findCourse($course);
        Gate::authorize('update', $found);

        return $this->detail($this->courses->update($found, $request->validated()));
    }

    /**
     * DELETE /api/admin/courses/{course} – xóa mềm, chỉ khi chưa có enrollment.
     */
    public function destroy(string $course): JsonResponse
    {
        $found = $this->findCourse($course);
        Gate::authorize('delete', $found);

        $this->courses->delete($found);

        return response()->json(['message' => 'Đã xóa khóa học.']);
    }

    /**
     * PUT /api/admin/courses/{course}/completion-requirements – bị khóa từ enrollment đầu tiên.
     */
    public function updateCompletionRequirements(UpdateCompletionRequirementsRequest $request, string $course): CourseCompletionRequirementResource
    {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);

        return new CourseCompletionRequirementResource(
            $this->courses->saveCompletionRequirements($found, $request->validated()),
        );
    }

    /**
     * POST /api/admin/courses/{course}/publish
     */
    public function publish(Request $request, string $course): AdminCourseResource
    {
        $found = $this->findCourse($course);
        Gate::authorize('publish', $found);

        return $this->detail($this->courses->publish($found, $request->user()));
    }

    /**
     * POST /api/admin/courses/{course}/unpublish
     */
    public function unpublish(UnpublishCourseRequest $request, string $course): AdminCourseResource
    {
        $found = $this->findCourse($course);
        Gate::authorize('unpublish', $found);

        return $this->detail($this->courses->unpublish($found, $request->user(), $request->validated('reason')));
    }

    /**
     * GET /api/admin/courses/{course}/status-histories – theo thứ tự thời gian.
     */
    public function statusHistories(string $course): AnonymousResourceCollection
    {
        $found = $this->findCourse($course);
        Gate::authorize('viewStatusHistories', $found);

        $histories = $found->statusHistories()->with('performedBy:id,full_name')
            ->orderBy('performed_at')->orderBy('id')->get();

        return CourseStatusHistoryResource::collection($histories);
    }

    private function detail(Course $course): AdminCourseResource
    {
        return new AdminCourseResource(
            $course->fresh(['creator:id,full_name', 'completionRequirement'])->loadCount('enrollments'),
        );
    }
}
