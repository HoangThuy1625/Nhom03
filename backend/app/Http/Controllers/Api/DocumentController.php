<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Documents\ListDocumentsRequest;
use App\Http\Requests\Documents\StoreDocumentRequest;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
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
    /**
     * GET /api/documents – danh sách có tìm kiếm, lọc theo môn học/loại tệp và phân trang.
     */
    public function index(ListDocumentsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $documents = $request->user()->documents();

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
    public function show(Request $request, string $document): DocumentResource
    {
        return new DocumentResource($this->findOwnedDocument($request, $document));
    }

    /**
     * DELETE /api/documents/{document} – xóa bản ghi rồi xóa file vật lý của chính bản ghi đó.
     */
    public function destroy(Request $request, string $document): JsonResponse
    {
        $owned = $this->findOwnedDocument($request, $document);
        $path = $owned->file_path;

        DB::transaction(fn () => $owned->delete());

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

    /**
     * Tìm tài liệu trong phạm vi sinh viên đang đăng nhập; không thuộc quyền sở hữu thì trả 404
     * (không tiết lộ tài liệu có tồn tại hay không).
     *
     * ID nhận dạng chuỗi: ID vượt giới hạn số nguyên của PHP (vd: 99999999999999999999) không thể
     * là khóa chính hợp lệ nên trả 404 ngay, thay vì gây TypeError/HTTP 500.
     */
    private function findOwnedDocument(Request $request, string $documentId): Document
    {
        // Bỏ số 0 ở đầu để "007" vẫn tìm tài liệu 7 như khi ép kiểu int trước đây
        $id = filter_var(ltrim($documentId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $document = $id === false ? null : $request->user()->documents()->find($id);

        return $document ?? abort(404, 'Không tìm thấy tài liệu.');
    }
}
