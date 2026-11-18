<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesOwnedDocument;
use App\Http\Controllers\Controller;
use App\Http\Requests\Documents\ListDocumentsRequest;
use App\Http\Requests\Documents\StoreDocumentRequest;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Services\Documents\DocumentProcessingState;
use App\Services\Documents\DocumentStatusResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Quản lý tài liệu học tập của sinh viên đang đăng nhập.
 * Mọi truy vấn đi qua $request->user()->documents() nên tài liệu của người khác luôn trả 404.
 */
class DocumentController extends Controller
{
    use ResolvesOwnedDocument;

    /**
     * GET /api/documents – danh sách có tìm kiếm, lọc theo môn học/loại tệp và phân trang.
     * Chỉ chọn cột nhẹ: không nạp documents.content / summary_text vào bộ nhớ.
     */
    public function index(ListDocumentsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $documents = $request->user()->documents()->withContentFlags();

        if (filled($filters['q'] ?? null)) {
            $keyword = '%'.addcslashes($filters['q'], '%_\\').'%';
            $documents->where(function ($query) use ($keyword) {
                $query->where('title', 'like', $keyword)
                    ->orWhere('original_name', 'like', $keyword)
                    ->orWhere('subject', 'like', $keyword);
            });
        }

        if (filled($filters['subject'] ?? null)) {
            $documents->where('subject', $filters['subject']);
        }

        if (filled($filters['type'] ?? null)) {
            $documents->where('mime_type', Document::ALLOWED_TYPES[$filters['type']]);
        }

        $page = $documents
            ->latest()
            ->latest('id')
            ->paginate($filters['per_page'] ?? ListDocumentsRequest::DEFAULT_PER_PAGE)
            ->withQueryString();

        // Danh sách môn học được tổng hợp từ tài liệu của chính sinh viên (không có bảng subjects)
        $subjects = $request->user()->documents()->distinct()->orderBy('subject')->pluck('subject');

        return DocumentResource::collection($page)->additional([
            'meta' => ['subjects' => $subjects],
        ]);
    }

    /**
     * POST /api/documents – tải tài liệu lên disk private.
     */
    public function store(StoreDocumentRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();
        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());

        // Tên vật lý do server sinh ngẫu nhiên; không dùng tên file của người dùng
        $path = $file->storeAs(
            Document::storageDirectoryFor($user->id),
            Str::uuid().'.'.$extension,
            Document::STORAGE_DISK,
        );

        if ($path === false) {
            return response()->json(['message' => 'Không thể lưu tệp lên máy chủ. Vui lòng thử lại.'], 500);
        }

        try {
            $document = DB::transaction(fn () => $user->documents()->create([
                'title' => filled($validated['title'] ?? null)
                    ? $validated['title']
                    : pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
                'subject' => $validated['subject'],
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => Document::ALLOWED_TYPES[$extension],
                'file_size' => $file->getSize(),
            ]));
        } catch (Throwable $exception) {
            // Không để lại file mồ côi khi lưu thông tin vào database thất bại
            Storage::disk(Document::STORAGE_DISK)->delete($path);
            report($exception);

            return response()->json(['message' => 'Không thể lưu thông tin tài liệu. Vui lòng thử lại.'], 500);
        }

        return (new DocumentResource($document))->response()->setStatusCode(201);
    }

    /**
     * GET /api/documents/{document}
     */
    public function show(Request $request, string $document, DocumentStatusResolver $resolver): DocumentResource
    {
        $owned = $this->findOwnedDocument($request, $document);

        return (new DocumentResource($owned))->withProcessing($resolver->extraction($owned));
    }

    /**
     * DELETE /api/documents/{document} – xóa bản ghi rồi xóa file vật lý của chính bản ghi đó.
     */
    public function destroy(Request $request, string $document, DocumentProcessingState $state): JsonResponse
    {
        $owned = $this->findOwnedDocument($request, $document);
        $path = $owned->file_path;

        DB::transaction(fn () => $owned->delete());
        $state->forget($owned->id);

        // Chỉ xóa file nằm trong thư mục của chính sinh viên này
        $ownDirectory = Document::storageDirectoryFor($request->user()->id).'/';
        if (str_starts_with($path, $ownDirectory) && ! str_contains($path, '..')) {
            if (! Storage::disk(Document::STORAGE_DISK)->delete($path)) {
                Log::warning('Không xóa được file của tài liệu đã xóa.', ['document_id' => $owned->id]);
            }
        } else {
            Log::warning('Bỏ qua xóa file nằm ngoài thư mục của sinh viên.', ['document_id' => $owned->id]);
        }

        return response()->json(['message' => 'Đã xóa tài liệu.']);
    }
}
