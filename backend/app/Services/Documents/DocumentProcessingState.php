<?php

namespace App\Services\Documents;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * Trạng thái xử lý tạm thời của tài liệu, lưu trong Cache (CACHE_STORE=database, dùng chung cho
 * web server và queue worker). Không thêm cột database: kết quả bền vững nằm ở documents.content.
 *
 * Khóa:
 *  - documents:{id}:extraction       {status: processing|failed, ...}
 *  - documents:{id}:extraction-lock  khóa chống trích xuất song song
 */
class DocumentProcessingState
{
    public const PROCESSING = 'processing';

    public const FAILED = 'failed';

    public function extraction(int $documentId): ?array
    {
        $state = Cache::get($this->extractionKey($documentId));

        return is_array($state) ? $state : null;
    }

    public function markExtractionProcessing(int $documentId): void
    {
        Cache::put(
            $this->extractionKey($documentId),
            ['status' => self::PROCESSING, 'started_at' => now()->toIso8601String()],
            $this->processingTtl(),
        );
    }

    public function markExtractionFailed(int $documentId, string $code, string $message): void
    {
        Cache::put(
            $this->extractionKey($documentId),
            ['status' => self::FAILED, 'code' => $code, 'message' => $message, 'failed_at' => now()->toIso8601String()],
            (int) config('documents.state.failed_ttl'),
        );
    }

    public function clearExtraction(int $documentId): void
    {
        Cache::forget($this->extractionKey($documentId));
    }

    public function extractionLock(int $documentId): Lock
    {
        return Cache::lock("documents:{$documentId}:extraction-lock", $this->processingTtl());
    }

    /**
     * Xóa mọi trạng thái tạm của tài liệu (khi tài liệu bị xóa).
     */
    public function forget(int $documentId): void
    {
        $this->clearExtraction($documentId);
        $this->extractionLock($documentId)->forceRelease();
    }

    private function extractionKey(int $documentId): string
    {
        return "documents:{$documentId}:extraction";
    }

    private function processingTtl(): int
    {
        return (int) config('documents.state.extraction_processing_ttl');
    }
}
