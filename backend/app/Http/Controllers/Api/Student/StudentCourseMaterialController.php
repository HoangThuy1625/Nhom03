<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\DocumentScope;
use App\Exceptions\DocumentStateConflictException;
use App\Http\Controllers\Concerns\ResolvesStudentCourse;
use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentContentResource;
use App\Http\Resources\Student\StudentCourseMaterialResource;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use Illuminate\Database\Eloquent\Builder;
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

        return StudentCourseMaterialResource::collection($links);
    }

    /**
     * GET /api/student/courses/{course}/materials/{document}
     */
    public function show(Request $request, string $course, string $document): StudentCourseMaterialResource
    {
        return new StudentCourseMaterialResource($this->findMaterial($request, $course, $document));
    }

    /**
     * GET /api/student/courses/{course}/materials/{document}/content – văn bản đã trích xuất (không phải file gốc).
     */
    public function content(Request $request, string $course, string $document): DocumentContentResource
    {
        $link = $this->findMaterial($request, $course, $document);

        if ($link->document->contentState() !== Document::CONTENT_TEXT) {
            throw DocumentStateConflictException::contentNotReady();
        }

        return new DocumentContentResource((string) Document::query()->whereKey($link->document_id)->value('content'));
    }

    private function findMaterial(Request $request, string $course, string $documentId): CourseDocument
    {
        $found = $this->findVisibleCourse($course);
        $this->ownEnrollment($request->user(), $found, self::NOT_FOUND);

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
