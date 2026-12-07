<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\StudyPlans\StoreStudyPlanRequest;
use App\Http\Requests\Student\StudyPlans\UpdateStudyPlanTaskRequest;
use App\Http\Resources\Student\StudyPlans\StudyPlanResource;
use App\Models\StudyPlan;
use App\Services\Learning\StudyPlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Lộ trình học cá nhân hóa do AI tạo (ROADMAP-B; route: auth:sanctum + role:student – admin nhận 403, không có API
 * admin). Lộ trình chỉ được tìm trong phạm vi user_id của người gọi (của người khác → 404). Xóa là xóa hẳn: lộ trình là
 * dữ liệu riêng, không làm căn cứ cho tiến độ, điểm hay chứng chỉ.
 */
class StudentStudyPlanController extends Controller
{
    private const NOT_FOUND = 'Không tìm thấy lộ trình học.';

    public function __construct(private readonly StudyPlanService $service) {}

    /**
     * GET /api/student/study-plans – mới nhất trước, kèm số lượt tạo bằng AI còn lại trong 24 giờ.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $plans = StudyPlan::query()->where('user_id', $user->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(StudyPlan::MAX_PER_USER)->get();

        return response()->json([
            'data' => $plans->map(fn (StudyPlan $plan) => (new StudyPlanResource($plan))->summary()->resolve($request))->all(),
            'meta' => [
                'max_plans' => StudyPlan::MAX_PER_USER,
                'daily_limit' => StudyPlan::DAILY_GENERATION_LIMIT,
                'remaining_generations' => RateLimiter::remaining(StudyPlanService::rateLimitKey($user), StudyPlan::DAILY_GENERATION_LIMIT),
            ],
        ]);
    }

    public function show(Request $request, string $plan): StudyPlanResource
    {
        return new StudyPlanResource($this->findOwned($request, $plan));
    }

    /**
     * POST /api/student/study-plans – gọi AI một lần → 201 với lộ trình đầy đủ.
     */
    public function store(StoreStudyPlanRequest $request): JsonResponse
    {
        $plan = $this->service->generate($request->user(), $request->planInput());

        return (new StudyPlanResource($plan->refresh()))->response()->setStatusCode(201);
    }

    /**
     * PATCH /api/student/study-plans/{plan}/tasks/{task} – { done }
     */
    public function updateTask(UpdateStudyPlanTaskRequest $request, string $plan, string $task): StudyPlanResource
    {
        $model = $this->findOwned($request, $plan);

        return new StudyPlanResource($this->service->setTaskDone($model, $task, $request->boolean('done')));
    }

    public function destroy(Request $request, string $plan): JsonResponse
    {
        $this->findOwned($request, $plan)->delete();

        return response()->json(null, 204);
    }

    private function findOwned(Request $request, string $id): StudyPlan
    {
        return StudyPlan::query()->where('user_id', $request->user()->id)->whereKey((int) $id)->first()
            ?? abort(404, self::NOT_FOUND);
    }
}
