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
        $documents = $request->user()->documents()->personal()->withContentFlags();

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
        $subjects = $request->user()->documents()->personal()->distinct()->orderBy('subject')->pluck('subject');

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
     * DELETE /api/documents/{document} – quy tắc F5 (ERD_DATABASE_STATUS.md mục 4.3):
     *  - chưa có quiz nào tham chiếu (kể cả quiz đã xóa mềm) → xóa hẳn bản ghi rồi xóa file vật lý;
     *  - đã có quiz tham chiếu → xóa mềm, GIỮ file (quiz và bài làm vẫn trỏ tới tài liệu; FK là RESTRICT).
     * Với sinh viên, cả hai trường hợp đều là "đã xóa": tài liệu biến mất khỏi mọi API cá nhân.
     */
    public function destroy(Request $request, string $document, DocumentProcessingState $state): JsonResponse
    {
        $owned = $this->findOwnedDocument($request, $document);
        $userId = $request->user()->id;

        // Transaction chỉ thao tác database: khóa dòng tài liệu rồi mới kiểm tra quiz tham chiếu, để không xóa cứng
        // đúng lúc một quiz vừa được tạo từ nó. file_path lấy từ bản ghi ĐÃ KHÓA.
        [$hardDeleted, $lockedFilePath] = DB::transaction(function () use ($owned, $userId): array {
            $locked = Document::query()
                ->personal()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->find($owned->id) ?? abort(404, 'Không tìm thấy tài liệu.');

            if ($locked->isReferencedByQuizzes()) {
                $locked->delete();

                return [false, null];
            }

            $locked->forceDelete();

            return [true, $locked->file_path];
        });

        $state->forget($owned->id);

        // Chỉ xóa file khi đã xóa hẳn bản ghi, và chỉ sau khi transaction NGOÀI CÙNG commit: không có transaction
        // bao ngoài thì chạy ngay (transaction trên đã commit); có thì chờ commit, rollback thì không bao giờ chạy.
        if ($hardDeleted) {
            DB::afterCommit(fn () => $this->deleteStoredFile($lockedFilePath, $owned->id, $userId));
        }

        return response()->json(['message' => 'Đã xóa tài liệu.']);
    }

    /**
     * Xóa file vật lý của tài liệu đã xóa hẳn. Chỉ xóa file trong thư mục của chính sinh viên.
     * Bản ghi đã mất nên mọi trường hợp không xóa được đều ghi log kèm đường dẫn nội bộ (không phải nội dung)
     * để có thể tìm và dọn file mồ côi.
     */
    private function deleteStoredFile(string $path, int $documentId, int $userId): void
    {
        $context = ['document_id' => $documentId, 'user_id' => $userId, 'disk' => Document::STORAGE_DISK];
        $ownDirectory = Document::storageDirectoryFor($userId).'/';

        if (! str_starts_with($path, $ownDirectory) || str_contains($path, '..')) {
            Log::warning('Bỏ qua xóa file nằm ngoài thư mục của sinh viên.', $context + ['file_path' => $path]);

            return;
        }

        $context['orphan_file'] = $path;

        try {
            $deleted = Storage::disk(Document::STORAGE_DISK)->delete($path);
            $error = null;
        } catch (Throwable $exception) {
            $deleted = false;
            $error = $exception::class;
        }

        if (! $deleted) {
            Log::warning('Không xóa được file của tài liệu đã xóa – file mồ côi cần dọn thủ công.', $context + ['error' => $error]);
        }
    }
}
