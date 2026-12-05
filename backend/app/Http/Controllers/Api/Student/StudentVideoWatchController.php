<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Concerns\ResolvesStudentCourse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Student\Courses\CloseVideoWatchRequest;
use App\Http\Requests\Student\Courses\VideoHeartbeatRequest;
use App\Http\Resources\Student\VideoWatchResource;
use App\Models\CourseDocument;
use App\Models\Enrollment;
use App\Services\Courses\VideoWatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Theo dõi thời gian xem video của sinh viên (P0.5c V-3B-3; route: auth:sanctum + role:student, throttle riêng).
 *
 * Quyền: cùng chuỗi của API học liệu (StudentCourseMaterialController::findMaterial) – khóa học sinh viên được xem →
 * enrollment của CHÍNH người gọi → liên kết của khóa học theo document_id → CourseDocumentPolicy::view. Không đạt → 404
 * "Không tìm thấy học liệu.". Token phiên chỉ được tra SAU bước này và trong phạm vi enrollment–học liệu đó (service),
 * nên token không thể dùng để vượt kiểm tra khóa học/học liệu/enrollment. Mọi nghiệp vụ nằm trong VideoWatchService.
 */
class StudentVideoWatchController extends Controller
{
    use ResolvesStudentCourse;

    private const NOT_FOUND = 'Không tìm thấy học liệu.';

    /**
     * POST /api/student/courses/{course}/materials/{document}/watch-sessions → 201
     */
    public function open(Request $request, string $course, string $document, VideoWatchService $service): JsonResponse
    {
        [$enrollment, $link] = $this->resolve($request, $course, $document);
        $outcome = $service->open($request->user(), $enrollment, $link);

        return (new VideoWatchResource($outcome, VideoWatchResource::OPEN))->response()->setStatusCode(201);
    }

    /**
     * POST /api/student/courses/{course}/materials/{document}/watch-sessions/{token}/heartbeats → 200
     */
    public function heartbeat(
        VideoHeartbeatRequest $request,
        string $course,
        string $document,
        string $token,
        VideoWatchService $service,
    ): VideoWatchResource {
        [$enrollment, $link] = $this->resolve($request, $course, $document);
        $outcome = $service->heartbeat(
            $request->user(),
            $enrollment,
            $link,
            $token,
            $request->validated('sequence_no'),
            $request->validated('player_state'),
            $request->position('from_seconds'),
            $request->position('to_seconds'),
        );

        return new VideoWatchResource($outcome, VideoWatchResource::HEARTBEAT);
    }

    /**
     * POST /api/student/courses/{course}/materials/{document}/watch-sessions/{token}/close → 200 (idempotent)
     */
    public function close(
        CloseVideoWatchRequest $request,
        string $course,
        string $document,
        string $token,
        VideoWatchService $service,
    ): VideoWatchResource {
        [$enrollment, $link] = $this->resolve($request, $course, $document);
        $outcome = $service->close(
            $request->user(),
            $enrollment,
            $link,
            $token,
            $request->sequenceNo(),
            $request->playerState(),
            $request->position('from_seconds'),
            $request->position('to_seconds'),
        );

        return new VideoWatchResource($outcome, VideoWatchResource::CLOSE);
    }

    /**
     * @return array{Enrollment, CourseDocument}
     */
    private function resolve(Request $request, string $course, string $documentId): array
    {
        $found = $this->findVisibleCourse($course);
        $enrollment = $this->ownEnrollment($request->user(), $found, self::NOT_FOUND);

        $id = filter_var(ltrim($documentId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $link = $id === false ? null : CourseDocument::query()
            ->where('course_id', $found->id)
            ->where('document_id', $id)
            ->first();
        if ($link === null) {
            abort(404, self::NOT_FOUND);
        }
        Gate::authorize('view', $link); // enrollment + scope + chưa xóa mềm + quy tắc retire → 404

        return [$enrollment, $link];
    }
}
