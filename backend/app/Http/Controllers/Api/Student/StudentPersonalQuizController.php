<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\PersonalQuizzes\StorePersonalQuizRequest;
use App\Http\Requests\Student\Quizzes\SubmitQuizRequest;
use App\Http\Resources\Student\PersonalQuizzes\PersonalQuizResource;
use App\Http\Resources\Student\PersonalQuizzes\PersonalQuizSubmissionResource;
use App\Models\Quiz;
use App\Models\Submission;
use App\Services\Quizzes\PersonalQuizService;
use App\Services\Quizzes\PersonalQuizSubmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Quiz cá nhân do AI tạo (route: auth:sanctum + role:student – admin nhận 403, không có API admin). Quiz chỉ được tìm
 * trong phạm vi created_by = người gọi và scope = personal (của người khác, quiz khóa học hay đã xóa → 404).
 * Bài làm luôn là `practice` không gắn enrollment: không tính tiến độ, điểm hay chứng chỉ khóa học.
 */
class StudentPersonalQuizController extends Controller
{
    public function __construct(
        private readonly PersonalQuizService $quizzes,
        private readonly PersonalQuizSubmissionService $submissions,
    ) {}

    /**
     * GET /api/student/personal-quizzes – mới nhất trước, kèm thống kê bài làm và số lượt tạo AI còn lại hôm nay.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $quizzes = $this->quizzes->ownedQuery($user)->with('document:id,title,deleted_at')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(PersonalQuizService::MAX_PER_USER)->get();
        $stats = $this->quizzes->statsFor($user, $quizzes->modelKeys());

        return response()->json([
            'data' => $quizzes->map(fn (Quiz $quiz) => (new PersonalQuizResource($quiz, $stats[$quiz->id] ?? null))->resolve($request))->all(),
            'meta' => [
                'max_quizzes' => PersonalQuizService::MAX_PER_USER,
                'daily_limit' => PersonalQuizService::DAILY_GENERATION_LIMIT,
                'remaining_generations' => PersonalQuizService::remainingGenerations($user),
            ],
        ]);
    }

    /**
     * GET /api/student/personal-quizzes/sources – tài liệu cá nhân và học liệu khóa học đã ghi danh có văn bản.
     */
    public function sources(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->quizzes->sources($request->user())]);
    }

    /**
     * POST /api/student/personal-quizzes – gọi AI một lần → 201 với quiz (chưa kèm đề).
     */
    public function store(StorePersonalQuizRequest $request): JsonResponse
    {
        $quiz = $this->quizzes->generate($request->user(), $request->quizInput());

        return (new PersonalQuizResource($quiz->refresh()->load('document:id,title,deleted_at')))
            ->response()->setStatusCode(201);
    }

    /**
     * GET /api/student/personal-quizzes/{quiz} – đề để làm bài (không có đáp án/giải thích) + thống kê.
     */
    public function show(Request $request, string $quiz): PersonalQuizResource
    {
        $user = $request->user();
        $model = $this->quizzes->findOwned($user, $quiz)->load('document:id,title,deleted_at');

        return new PersonalQuizResource(
            $model,
            $this->quizzes->statsFor($user, [$model->id])[$model->id] ?? null,
            $this->quizzes->questionsOf($model),
        );
    }

    /**
     * DELETE /api/student/personal-quizzes/{quiz} – xóa mềm, giữ lịch sử bài làm.
     */
    public function destroy(Request $request, string $quiz): JsonResponse
    {
        $this->quizzes->delete($this->quizzes->findOwned($request->user(), $quiz));

        return response()->json(null, 204);
    }

    /**
     * POST /api/student/personal-quizzes/{quiz}/submissions – 201 bài mới; 200 replay cùng token và nội dung.
     */
    public function submit(SubmitQuizRequest $request, string $quiz): JsonResponse
    {
        [$submission, $created] = $this->submissions->submit($request->user(), $quiz, $request->validated());

        return (new PersonalQuizSubmissionResource($submission))->response()->setStatusCode($created ? 201 : 200);
    }

    /**
     * GET /api/student/personal-quizzes/{quiz}/submissions – lịch sử bài làm (tóm tắt, mới nhất trước).
     */
    public function history(Request $request, string $quiz): JsonResponse
    {
        $user = $request->user();
        $model = $this->quizzes->findOwned($user, $quiz);

        return response()->json([
            'data' => $this->submissions->history($user, $model)
                ->map(fn (Submission $submission) => (new PersonalQuizSubmissionResource($submission, false))->resolve($request))
                ->all(),
        ]);
    }

    /**
     * GET /api/student/personal-quizzes/{quiz}/submissions/{submission} – xem lại bài làm kèm đáp án và giải thích.
     */
    public function showSubmission(Request $request, string $quiz, string $submission): PersonalQuizSubmissionResource
    {
        $user = $request->user();
        $model = $this->quizzes->findOwned($user, $quiz);

        return new PersonalQuizSubmissionResource($this->submissions->findSubmission($user, $model, $submission));
    }
}
