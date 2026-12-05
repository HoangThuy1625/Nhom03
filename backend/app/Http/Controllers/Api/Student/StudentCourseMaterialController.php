<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\DocumentScope;
use App\Exceptions\CourseRuleException;
use App\Exceptions\DocumentStateConflictException;
use App\Http\Controllers\Concerns\ResolvesStudentCourse;
use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentContentResource;
use App\Http\Resources\Student\StudentCourseMaterialResource;
use App\Models\Course;
use App\Models\CourseCompletionRequirement;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\EnrollmentDocumentProgress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Học liệu khóa học cho sinh viên (P0.2b-5; route: auth:sanctum + role:student).
 *
 * Quyền: enrollment của CHÍNH người gọi trong khóa học, học liệu scope = course chưa xóa mềm và
 * `retired_at IS NULL OR enrolled_at < retired_at` (mục 4.3.1). Chi tiết/nội dung kiểm tra bằng
 * CourseDocumentPolicy::view (một nguồn quy tắc); danh sách dùng CourseDocument::scopeVisibleToEnrollment (cùng điều kiện
 * ở dạng SQL). Không được phép → 404 "Không tìm thấy học liệu.". Không có API tải file gốc (quyết định F7 của P0.2b).
 */
class StudentCourseMaterialController extends Controller
{
    use ResolvesStudentCourse;

    private const NOT_FOUND = 'Không tìm thấy học liệu.';

    /**
     * GET /api/student/courses/{course}/materials
     */
    public function index(Request $request, string $course): AnonymousResourceCollection
    {
        $found = $this->findVisibleCourse($course);
        $enrollment = $this->ownEnrollment($request->user(), $found, self::NOT_FOUND);

        $links = $this->visibleLinks($found, $enrollment)->orderBy('sort_order')->orderBy('id')->get();
        $this->withCompletion($links, $enrollment);

        return StudentCourseMaterialResource::collection($links);
    }

    /**
     * GET /api/student/courses/{course}/materials/{document}
     */
    public function show(Request $request, string $course, string $document): StudentCourseMaterialResource
    {
        $link = $this->findMaterial($request, $course, $document, $enrollment);
        $this->withCompletion(new Collection([$link]), $enrollment);

        return new StudentCourseMaterialResource($link);
    }

    /**
     * GET /api/student/courses/{course}/materials/{document}/content – văn bản đã trích xuất (không phải file gốc).
     */
    public function content(Request $request, string $course, string $document): DocumentContentResource
    {
        $link = $this->findMaterial($request, $course, $document);

        if ($link->document->isVideo()) {
            throw CourseRuleException::materialNotDocument();
        }
        if ($link->document->contentState() !== Document::CONTENT_TEXT) {
            throw DocumentStateConflictException::contentNotReady();
        }

        return new DocumentContentResource((string) Document::query()->whereKey($link->document_id)->value('content'));
    }

    /**
     * @param-out Enrollment $enrollment enrollment của chính người gọi (dùng lại, không truy vấn thêm)
     */
    private function findMaterial(Request $request, string $course, string $documentId, ?Enrollment &$enrollment = null): CourseDocument
    {
        $found = $this->findVisibleCourse($course);
        $enrollment = $this->ownEnrollment($request->user(), $found, self::NOT_FOUND);

        $id = filter_var(ltrim($documentId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $link = $id === false ? null : CourseDocument::query()
            ->where('course_id', $found->id)
            ->where('document_id', $id)
            ->with(['document' => fn ($q) => $q->withContentFlags()])
            ->first();
        if ($link === null) {
            abort(404, self::NOT_FOUND);
        }

        Gate::authorize('view', $link); // enrollment + scope + chưa xóa mềm + quy tắc retire → 404

        return $link;
    }

    /**
     * P2-3: gắn trạng thái hoàn thành của enrollment CHÍNH người gọi vào từng liên kết – một truy vấn cho cả danh sách.
     * Các liên kết ở đây đều đã là liên kết E được xem, tài liệu scope course chưa xóa mềm (visibleLinks / Policy), nên
     * theo công thức C1 (EnrollmentProgressCalculator) một liên kết thuộc mẫu số D(E) khi: nằm trong mốc
     * (id ≤ progress_scope_link_id) VÀ (đang dùng HOẶC E đã hoàn thành). Với học liệu đã hoàn thành, giá trị này trùng
     * MaterialCompletionService::countsTowardProgress (phản hồi của API xác nhận).
     *
     * P0.5c V-4B2: học liệu video có thêm khối `video_progress` lấy từ CÙNG dòng tiến độ (đã nạp theo lô) – số giây đã
     * xem, % đã xem, ngưỡng của khóa học, vị trí xem tiếp. Chưa xem → 0/0/null (không tạo dòng). Ngưỡng đọc MỘT lần
     * cho cả danh sách và chỉ khi có video (không N+1); thiếu điều kiện hoàn thành → null.
     *
     * @param  Collection<int, CourseDocument>  $links
     */
    private function withCompletion(Collection $links, Enrollment $enrollment): void
    {
        if ($links->isEmpty()) {
            return;
        }

        $rows = EnrollmentDocumentProgress::query()
            ->where('enrollment_id', $enrollment->id)
            ->whereIn('document_id', $links->pluck('document_id')->all())
            ->get()
            ->keyBy('document_id');

        $hasVideo = $links->contains(fn (CourseDocument $link) => $link->document?->isVideo() === true);
        $threshold = $hasVideo
            ? CourseCompletionRequirement::query()->where('course_id', $enrollment->course_id)->value('video_watch_threshold_percent')
            : null;

        foreach ($links as $link) {
            $row = $rows->get($link->document_id);
            $completed = $row?->is_completed === true;
            $completion = [
                'is_completed' => $completed,
                'completed_at' => $completed ? $row->completed_at?->toIso8601String() : null,
                'counts_toward_progress' => $link->id <= $enrollment->progress_scope_link_id
                    && ($completed || ! $link->isRetired()),
            ];
            if ($link->document?->isVideo() === true) {
                $completion['video_progress'] = [
                    'watched_seconds' => (int) ($row?->watched_seconds ?? 0),
                    'progress_percent' => (int) ($row?->progress_percent ?? 0),
                    'threshold_percent' => $threshold === null ? null : (int) $threshold,
                    'resume_position_seconds' => $row?->last_position_seconds,
                ];
            }
            $link->setRelation(StudentCourseMaterialResource::COMPLETION, $completion);
        }
    }

    private function visibleLinks(Course $course, Enrollment $enrollment): Builder
    {
        return CourseDocument::query()
            ->where('course_id', $course->id)
            ->visibleToEnrollment($enrollment)
            ->whereHas('document', fn (Builder $q) => $q
                ->whereNull($q->getModel()->qualifyColumn('deleted_at'))
                ->where($q->getModel()->qualifyColumn('scope'), DocumentScope::Course->value))
            ->with(['document' => fn ($q) => $q->withContentFlags()]);
    }
}
