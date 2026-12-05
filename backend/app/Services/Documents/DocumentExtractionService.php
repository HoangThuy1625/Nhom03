<?php

namespace App\Services\Documents;

use App\Exceptions\CourseRuleException;
use App\Exceptions\DocumentExtractionException;
use App\Exceptions\DocumentStateConflictException;
use App\Models\Document;
use App\Services\Documents\Extraction\DocumentTextExtractor;
use App\Services\Documents\Extraction\ExtractionResult;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Điều phối một lần trích xuất (đồng bộ, do sinh viên bấm nút):
 * kiểm tra trạng thái → khóa chống chạy song song → trích xuất → lưu documents.content.
 * Lỗi được ghi vào trạng thái tạm (Cache) để giao diện hiển thị lý do và cho phép thử lại.
 */
class DocumentExtractionService
{
    public function __construct(
        private readonly DocumentTextExtractor $extractor,
        private readonly DocumentProcessingState $state,
        private readonly DocumentStatusResolver $resolver,
        private readonly ExtractionShutdownGuard $shutdownGuard,
    ) {}

    /**
     * @throws DocumentStateConflictException
     * @throws DocumentExtractionException
     */
    public function extract(Document $document): ExtractionResult
    {
        $this->assertCanExtract($document);

        $lock = $this->state->extractionLock($document->id);
        if (! $lock->get()) {
            throw DocumentStateConflictException::extractionInProgress();
        }

        $lockLost = false;

        try {
            // Kiểm tra lại sau khi có khóa: một request khác có thể vừa trích xuất xong
            $current = Document::query()->withContentFlags()->whereKey($document->id)->first();
            if ($current === null || $current->contentState() !== Document::CONTENT_NONE) {
                throw DocumentStateConflictException::alreadyExtracted();
            }

            $this->state->markExtractionProcessing($document->id);
            $this->shutdownGuard->arm($document->id, $lock);

            $result = $this->extractor->extract($current);

            // Không chỉ dựa vào thời hạn Cache: trước khi ghi, xác nhận khóa vẫn thuộc về request này. Nếu khóa
            // đã hết hạn (vd: một bước không ngắt được chạy quá lâu) và request khác đã lấy, bỏ kết quả – không
            // ghi đè dữ liệu và không đụng vào trạng thái của request kia.
            if (! $this->stillOwns($lock)) {
                $lockLost = true;
                throw DocumentExtractionException::timeLimitExceeded();
            }

            // Ghi trực tiếp bằng query: content không nằm trong $fillable và không nạp lại vào model.
            // "whereNull('content')" làm phép ghi nguyên tử ở tầng database: nếu giữa lúc kiểm tra khóa và lúc ghi
            // có request khác đã lưu nội dung (hoặc tài liệu bị xóa), UPDATE không đổi dòng nào → không ghi đè.
            $updated = Document::query()->whereKey($document->id)->whereNull('content')->update(['content' => $result->text]);
            if ($updated !== 1) {
                throw DocumentStateConflictException::alreadyExtracted();
            }
            $this->state->clearExtraction($document->id);

            return $result;
        } catch (DocumentStateConflictException $exception) {
            throw $exception;
        } catch (DocumentExtractionException $exception) {
            if (! $lockLost) {
                $this->state->markExtractionFailed($document->id, $exception->errorCode, $exception->getMessage());
            }
            $this->logFailure($document->id, $exception, $lockLost);

            throw $exception;
        } catch (Throwable $exception) {
            $failure = DocumentExtractionException::unexpected($exception);
            $this->state->markExtractionFailed($document->id, $failure->errorCode, $failure->getMessage());
            report($exception);

            throw $failure;
        } finally {
            $this->shutdownGuard->disarm();
            $lock->release();
        }
    }

    /**
     * Ghi log nội bộ (không bao giờ trả về API): mã lỗi, lớp và thông điệp của nguyên nhân gốc đã được
     * làm sạch (bỏ đường dẫn lưu trữ, cắt ngắn), không ghi nội dung tài liệu. Lỗi lập trình (\Error) được
     * report kèm stack trace để có thể sửa – trước đây chúng bị che dưới mã file_corrupted.
     */
    private function logFailure(int $documentId, DocumentExtractionException $exception, bool $lockLost = false): void
    {
        $cause = $exception->getPrevious();

        Log::warning('Trích xuất tài liệu thất bại.', [
            'document_id' => $documentId,
            'code' => $exception->errorCode,
            'lock_lost' => $lockLost,
            'cause' => $cause ? $cause::class : null,
            'cause_message' => $cause ? $this->sanitize($cause->getMessage()) : null,
        ]);

        if ($cause instanceof \Error) {
            report($cause);
        }
    }

    /**
     * Khóa Cache của Laravel cho biết chủ sở hữu hiện tại; driver không hỗ trợ thì coi như còn sở hữu
     * (giữ hành vi cũ, vẫn được bảo vệ bởi hạn chót nhỏ hơn thời hạn khóa).
     */
    private function stillOwns(Lock $lock): bool
    {
        if (! $lock instanceof CacheLock) {
            return true;
        }

        try {
            return $lock->isOwnedByCurrentProcess();
        } catch (Throwable) {
            return false; // không xác minh được thì không ghi, theo hướng an toàn
        }
    }

    private function sanitize(string $message): string
    {
        $root = rtrim(Storage::disk(Document::STORAGE_DISK)->path(''), '\\/');
        $message = str_replace([$root, str_replace('\\', '/', $root)], '[storage]', $message);

        return mb_substr($message, 0, 300);
    }

    private function assertCanExtract(Document $document): void
    {
        // P0.5 V-2: học liệu video không có tệp để trích xuất – chặn ở service cho mọi đường gọi
        if ($document->isVideo()) {
            throw CourseRuleException::materialNotDocument();
        }

        $status = $this->resolver->extraction($document)['extraction_status'];

        if ($status === DocumentStatusResolver::PROCESSING) {
            throw DocumentStateConflictException::extractionInProgress();
        }
        if ($status === DocumentStatusResolver::COMPLETED || $status === DocumentStatusResolver::EMPTY) {
            throw DocumentStateConflictException::alreadyExtracted();
        }
    }
}
