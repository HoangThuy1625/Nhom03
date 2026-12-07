<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\LearningGoalStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Student\Goals\LearningGoalRules;
use App\Http\Requests\Student\Goals\StoreLearningGoalRequest;
use App\Http\Requests\Student\Goals\UpdateLearningGoalRequest;
use App\Http\Resources\Student\Goals\LearningGoalResource;
use App\Models\LearningGoal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mục tiêu học tập cá nhân (ANALYTICS-GOALS-A; route: auth:sanctum + role:student – admin nhận 403, không có API admin).
 *
 * Quyền: mục tiêu chỉ được tìm trong phạm vi user_id của người gọi (của người khác → 404 như không tồn tại). Xóa là xóa
 * hẳn: mục tiêu là dữ liệu riêng, không làm căn cứ cho tiến độ, điểm hay chứng chỉ (ERD mục 8 – giữ cascade).
 */
class StudentLearningGoalController extends Controller
{
    private const NOT_FOUND = 'Không tìm thấy mục tiêu học tập.';

    private const LIMIT_REACHED = 'Bạn đã có tối đa '.LearningGoal::MAX_PER_USER.' mục tiêu. Hãy xóa bớt mục tiêu cũ trước khi tạo mới.';

    /**
     * GET /api/student/learning-goals – đang thực hiện trước (hạn gần trước), sau đó mục tiêu đã kết thúc (mới trước).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $goals = LearningGoal::query()
            ->where('user_id', $request->user()->id)
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [LearningGoalStatus::InProgress->value])
            ->orderBy('end_date')
            ->orderByDesc('id')
            ->limit(LearningGoal::MAX_PER_USER)
            ->get();

        return LearningGoalResource::collection($goals);
    }

    /**
     * POST /api/student/learning-goals – { goal, start_date, end_date } → 201
     */
    public function store(StoreLearningGoalRequest $request): JsonResponse
    {
        $userId = $request->user()->id;

        $goal = DB::transaction(function () use ($request, $userId) {
            // Khóa dòng users của người gọi để hai request song song không vượt giới hạn số mục tiêu
            DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            if (LearningGoal::query()->where('user_id', $userId)->count() >= LearningGoal::MAX_PER_USER) {
                throw ValidationException::withMessages(['goal' => self::LIMIT_REACHED]);
            }

            $goal = new LearningGoal;
            $goal->forceFill([
                'user_id' => $userId,
                'goal' => trim((string) $request->validated('goal')),
                'start_date' => $request->validated('start_date'),
                'end_date' => $request->validated('end_date'),
                'status' => LearningGoalStatus::InProgress->value,
            ])->save();

            return $goal;
        });

        return (new LearningGoalResource($goal->refresh()))->response()->setStatusCode(201);
    }

    /**
     * PATCH /api/student/learning-goals/{goal}
     */
    public function update(UpdateLearningGoalRequest $request, string $goal): LearningGoalResource
    {
        $model = $this->findOwned($request, $goal);
        $data = $request->validated();

        $start = $data['start_date'] ?? $model->start_date->toDateString();
        $end = $data['end_date'] ?? $model->end_date->toDateString();
        if (array_key_exists('start_date', $data) || array_key_exists('end_date', $data)) {
            $error = LearningGoalRules::durationError($start, $end);
            if ($error !== null) {
                throw ValidationException::withMessages(['end_date' => $error]);
            }
        }

        if (array_key_exists('goal', $data)) {
            $data['goal'] = trim((string) $data['goal']);
        }
        $model->forceFill($data)->save();

        return new LearningGoalResource($model->refresh());
    }

    /**
     * DELETE /api/student/learning-goals/{goal} → 204
     */
    public function destroy(Request $request, string $goal): JsonResponse
    {
        $this->findOwned($request, $goal)->delete();

        return response()->json(null, 204);
    }

    private function findOwned(Request $request, string $id): LearningGoal
    {
        $goal = ctype_digit($id)
            ? LearningGoal::query()->where('user_id', $request->user()->id)->find((int) $id)
            : null;

        abort_if($goal === null, 404, self::NOT_FOUND);

        return $goal;
    }
}
