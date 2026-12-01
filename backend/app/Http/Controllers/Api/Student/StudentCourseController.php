<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\QuizScope;
use App\Http\Controllers\Concerns\ResolvesStudentCourse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Student\Courses\ListStudentCoursesRequest;
use App\Http\Resources\Student\StudentCourseQuizResource;
use App\Http\Resources\Student\StudentCourseResource;
use App\Http\Resources\Student\StudentEnrollmentResource;
use App\Models\Course;
use App\Models\CourseQuiz;
use App\Services\Courses\EnrollmentProgressCalculator;
use App\Services\Courses\StudentEnrollmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Khóa học dành cho sinh viên (P0.2b-5; route: auth:sanctum + role:student). Mọi dữ liệu cá nhân lấy theo
 * $request->user(); không nhận user_id/enrollment_id từ client.
 */
class StudentCourseController extends Controller
{
    use ResolvesStudentCourse;

    /**
     * P2-3: mọi enrollment trả về đều kèm `progress` tính theo lô (một truy vấn cho cả trang).
     * P0.3-3C: và kèm tóm tắt `certificate` (eager load – một truy vấn cho cả trang, không N+1).
     */
    public function __construct(private readonly EnrollmentProgressCalculator $progress) {}

    /**
     * GET /api/student/courses – danh mục: chỉ khóa học published, chưa xóa mềm; có phân trang.
     */
    public function index(ListStudentCoursesRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $query = Course::query()->published()->with('completionRequirement')
            ->with(['enrollments' => fn ($q) => $q->where('user_id', $request->user()->id)->with('certificate')]);

        if (filled($filters['q'] ?? null)) {
            $keyword = '%'.addcslashes($filters['q'], '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('title', 'like', $keyword)->orWhere('subject', 'like', $keyword));
        }
        if (filled($filters['subject'] ?? null)) {
            $query->where('subject', $filters['subject']);
        }

        $page = $query->latest('published_at')->latest('id')
            ->paginate($filters['per_page'] ?? ListStudentCoursesRequest::DEFAULT_PER_PAGE)
            ->withQueryString();

        $this->progress->preload($page->getCollection()->flatMap(fn (Course $c) => $c->enrollments));

        return StudentCourseResource::collection($page);
    }

    /**
     * GET /api/student/courses/{course} – published, hoặc đã đăng ký (kể cả đã gỡ công bố); còn lại 404.
     */
    public function show(Request $request, string $course): StudentCourseResource
    {
        $found = $this->findVisibleCourse($course)->load([
            'completionRequirement',
            'enrollments' => fn ($q) => $q->where('user_id', $request->user()->id)->with('certificate'),
        ]);
        $this->progress->preload($found->enrollments);

        return new StudentCourseResource($found);
    }

    /**
     * POST /api/student/courses/{course}/enroll – lần đầu 201; đã đăng ký 200 với enrollment hiện có (F14).
     */
    public function enroll(Request $request, string $course, StudentEnrollmentService $service): JsonResponse
    {
        $found = $this->findVisibleCourse($course);

        [$enrollment, $created] = $service->enroll($request->user(), $found);
        $this->progress->preload($enrollment->load(['course.completionRequirement', 'certificate']));

        return (new StudentEnrollmentResource($enrollment))
            ->response()->setStatusCode($created ? 201 : 200);
    }

    /**
     * GET /api/student/my-courses – enrollment của chính người gọi (kể cả khóa học đã gỡ công bố).
     */
    public function myCourses(ListStudentCoursesRequest $request): AnonymousResourceCollection
    {
        $page = $request->user()->enrollments()
            ->with(['course.completionRequirement', 'certificate'])
            ->latest('enrolled_at')->latest('id')
            ->paginate($request->validated('per_page') ?? ListStudentCoursesRequest::DEFAULT_PER_PAGE)
            ->withQueryString();

        $this->progress->preload($page->getCollection());

        return StudentEnrollmentResource::collection($page);
    }

    /**
     * GET /api/student/courses/{course}/quizzes – chỉ khi đã đăng ký; chỉ quiz approved, scope course, chưa xóa mềm.
     */
    public function quizzes(Request $request, string $course): AnonymousResourceCollection
    {
        $found = $this->findVisibleCourse($course);
        $this->ownEnrollment($request->user(), $found, 'Không tìm thấy quiz của khóa học.');

        $links = CourseQuiz::query()
            ->where('course_id', $found->id)
            ->whereHas('quiz', fn (Builder $q) => $q->withoutTrashed()->approved()->where('scope', QuizScope::Course->value))
            ->with('quiz:id,title,question_count')
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        return StudentCourseQuizResource::collection($links);
    }
}
