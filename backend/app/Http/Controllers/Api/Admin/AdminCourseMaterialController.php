<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\CourseRuleException;
use App\Exceptions\DocumentStateConflictException;
use App\Http\Controllers\Concerns\ResolvesCourse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Courses\Materials\AttachCourseMaterialRequest;
use App\Http\Requests\Admin\Courses\Materials\RetireCourseMaterialRequest;
use App\Http\Requests\Admin\Courses\Materials\StoreCourseMaterialRequest;
use App\Http\Requests\Admin\Courses\Materials\StoreCourseVideoRequest;
use App\Http\Requests\Admin\Courses\Materials\UpdateCourseMaterialRequest;
use App\Http\Resources\Admin\AdminCourseMaterialResource;
use App\Http\Resources\DocumentContentResource;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Services\Courses\CourseMaterialService;
use App\Services\Documents\DocumentExtractionService;
use App\Services\Documents\DocumentStatusResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * API quản lý học liệu của một khóa học (P0.2b-3; route: auth:sanctum + role:admin).
 *
 * {course} và {document} được tìm trong controller sau middleware role (không route binding). {document} là ID tài
 * liệu và luôn được tìm TRONG phạm vi khóa học: tài liệu không gắn với khóa học này (của khóa học khác, tài liệu cá
 * nhân, không tồn tại) → 404 "Không tìm thấy học liệu.".
 */
class AdminCourseMaterialController extends Controller
{
    use ResolvesCourse;

    public function __construct(private readonly CourseMaterialService $materials) {}

    /**
     * GET /api/admin/courses/{course}/materials – mọi liên kết (kể cả đã ngừng sử dụng), theo sort_order.
     */
    public function index(string $course): AnonymousResourceCollection
    {
        $found = $this->findCourse($course);
        Gate::authorize('view', $found);

        $links = $this->linksOf($found)->orderBy('sort_order')->orderBy('id')->get();

        return AdminCourseMaterialResource::collection($links);
    }

    /**
     * POST /api/admin/courses/{course}/materials – multipart: file, title?, sort_order?.
     */
    public function store(StoreCourseMaterialRequest $request, string $course): JsonResponse
    {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);

        try {
            $link = $this->materials->upload($found, $request->user(), $request->file('file'), $request->safe()->only(['title', 'sort_order']));
        } catch (HttpExceptionInterface|CourseRuleException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // File vừa ghi đã được service xóa; không trả chi tiết lỗi nội bộ
            report($exception);

            return response()->json(['message' => 'Không thể lưu học liệu. Vui lòng thử lại.'], 500);
        }

        return (new AdminCourseMaterialResource($this->reload($found, $link)))->response()->setStatusCode(201);
    }

    /**
     * POST /api/admin/courses/{course}/materials/videos – thêm video YouTube: title, youtube_url, duration_seconds,
     * sort_order? → 201 (P0.5 V-2). URL được chuẩn hóa về https://www.youtube.com/watch?v={ID}; không gọi YouTube.
     */
    public function storeVideo(StoreCourseVideoRequest $request, string $course): JsonResponse
    {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);

        $sortOrder = $request->validated('sort_order');
        $link = $this->materials->addVideo($found, $request->user(), [
            'title' => (string) $request->validated('title'),
            'video_id' => $request->videoId(),
            'duration_seconds' => (int) $request->validated('duration_seconds'),
            'sort_order' => $sortOrder === null ? null : (int) $sortOrder,
        ]);

        return (new AdminCourseMaterialResource($this->reload($found, $link)))->response()->setStatusCode(201);
    }

    /**
     * POST /api/admin/courses/{course}/materials/attach – gắn học liệu đã có (document_id, sort_order?) → 201.
     * Không tạo tài liệu/file mới; chỉ tạo liên kết course_documents.
     */
    public function attach(AttachCourseMaterialRequest $request, string $course): JsonResponse
    {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);

        $sortOrder = $request->validated('sort_order');
        $link = $this->materials->attach($found, (int) $request->validated('document_id'), $sortOrder === null ? null : (int) $sortOrder);

        return (new AdminCourseMaterialResource($this->reload($found, $link)))->response()->setStatusCode(201);
    }

    /**
     * GET /api/admin/courses/{course}/materials/{document}
     */
    public function show(string $course, string $document, DocumentStatusResolver $resolver): AdminCourseMaterialResource
    {
        $found = $this->findCourse($course);
        Gate::authorize('view', $found);
        $link = $this->findMaterial($found, $document);
        Gate::authorize('view', $link);

        return (new AdminCourseMaterialResource($link))->withProcessing($resolver->extraction($link->document));
    }

    /**
     * PATCH /api/admin/courses/{course}/materials/{document} – chỉ sort_order.
     */
    public function update(UpdateCourseMaterialRequest $request, string $course, string $document): AdminCourseMaterialResource
    {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);
        $link = $this->findMaterial($found, $document);

        $this->materials->updateSortOrder($found, $link, (int) $request->validated('sort_order'));

        return new AdminCourseMaterialResource($this->reload($found, $link));
    }

    /**
     * POST /api/admin/courses/{course}/materials/{document}/retire – bắt buộc reason.
     */
    public function retire(RetireCourseMaterialRequest $request, string $course, string $document): AdminCourseMaterialResource
    {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);
        $link = $this->findMaterial($found, $document);

        $this->materials->retire($found, $link, $request->user(), $request->validated('reason'));

        return new AdminCourseMaterialResource($this->reload($found, $link));
    }

    /**
     * DELETE /api/admin/courses/{course}/materials/{document} – gỡ liên kết (F2); không xóa file.
     */
    public function destroy(string $course, string $document): JsonResponse
    {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);
        $link = $this->findMaterial($found, $document);

        $this->materials->detach($found, $link);

        return response()->json(['message' => 'Đã gỡ học liệu khỏi khóa học.']);
    }

    /**
     * POST /api/admin/courses/{course}/materials/{document}/extract – dùng DocumentExtractionService hiện có.
     * Học liệu đã ngừng sử dụng không trích xuất (không dùng làm nguồn mới – mục 4.3.1).
     */
    public function extract(
        string $course,
        string $document,
        DocumentExtractionService $service,
        DocumentStatusResolver $resolver,
    ): JsonResponse {
        $found = $this->findCourse($course);
        Gate::authorize('manageStructure', $found);
        $link = $this->findMaterial($found, $document);

        if ($link->isRetired()) {
            throw CourseRuleException::materialRetired();
        }

        $result = $service->extract($link->document);
        $fresh = $this->reload($found, $link);

        return response()->json([
            'data' => [
                'material' => (new AdminCourseMaterialResource($fresh))->withProcessing($resolver->extraction($fresh->document))->resolve(),
                'extraction' => [
                    'status' => $result->status,
                    'stored_chars' => $result->chars,
                    'truncated' => $result->truncated,
                ],
            ],
        ]);
    }

    /**
     * GET /api/admin/courses/{course}/materials/{document}/content – văn bản đã trích xuất (không phải file gốc).
     */
    public function content(string $course, string $document): DocumentContentResource
    {
        $found = $this->findCourse($course);
        Gate::authorize('view', $found);
        $link = $this->findMaterial($found, $document);
        Gate::authorize('view', $link);

        if ($link->document->isVideo()) {
            throw CourseRuleException::materialNotDocument();
        }
        if ($link->document->contentState() !== Document::CONTENT_TEXT) {
            throw DocumentStateConflictException::contentNotReady();
        }

        return new DocumentContentResource(
            (string) Document::query()->whereKey($link->document_id)->value('content'),
        );
    }

    /**
     * Liên kết của khóa học kèm tài liệu (chỉ cột nhẹ, kể cả đã xóa mềm) và người ngừng sử dụng.
     */
    private function linksOf(Course $course): Builder
    {
        return CourseDocument::query()
            ->where('course_id', $course->id)
            ->with(['document' => fn ($q) => $q->withContentFlags(), 'retiredBy:id,full_name']);
    }

    private function findMaterial(Course $course, string $documentId): CourseDocument
    {
        $id = filter_var(ltrim($documentId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $link = $id === false ? null : $this->linksOf($course)->where('document_id', $id)->first();

        if ($link === null || $link->document === null || $link->document->trashed()) {
            abort(404, 'Không tìm thấy học liệu.');
        }

        return $link;
    }

    private function reload(Course $course, CourseDocument $link): CourseDocument
    {
        return $this->linksOf($course)->whereKey($link->id)->firstOrFail();
    }
}
