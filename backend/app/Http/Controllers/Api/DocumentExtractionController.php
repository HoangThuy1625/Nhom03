<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DocumentStateConflictException;
use App\Http\Controllers\Concerns\ResolvesOwnedDocument;
use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentContentResource;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Services\Documents\DocumentExtractionService;
use App\Services\Documents\DocumentStatusResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Trích xuất và xem nội dung văn bản của tài liệu thuộc sinh viên đang đăng nhập.
 * Lỗi nghiệp vụ được exception tự trả về dạng { message, code } (409/422/500).
 */
class DocumentExtractionController extends Controller
{
    use ResolvesOwnedDocument;

    /**
     * POST /api/documents/{document}/extract
     */
    public function store(
        Request $request,
        string $document,
        DocumentExtractionService $service,
        DocumentStatusResolver $resolver,
    ): JsonResponse {
        $owned = $this->findOwnedDocument($request, $document);

        $result = $service->extract($owned);

        // Đọc lại trạng thái mới (chỉ cột nhẹ + cờ), không nạp content vào bộ nhớ lần nữa
        $fresh = $this->findOwnedDocument($request, $document);

        return response()->json([
            'data' => [
                'document' => (new DocumentResource($fresh))->withProcessing($resolver->extraction($fresh))->resolve($request),
                'extraction' => [
                    'status' => $result->status,
                    'stored_chars' => $result->chars,
                    'truncated' => $result->truncated,
                ],
            ],
        ]);
    }

    /**
     * GET /api/documents/{document}/content
     */
    public function show(Request $request, string $document): DocumentContentResource
    {
        $owned = $this->findOwnedDocument($request, $document);

        if ($owned->contentState() !== Document::CONTENT_TEXT) {
            throw DocumentStateConflictException::contentNotReady();
        }

        return new DocumentContentResource(
            (string) Document::query()->whereKey($owned->id)->value('content'),
        );
    }
}
