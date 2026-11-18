<?php

namespace App\Services\Documents;

use App\Models\Document;

/**
 * Suy ra trạng thái trích xuất từ dữ liệu bền vững (documents.content) và trạng thái tạm (Cache).
 *
 * | Điều kiện (xét theo thứ tự)            | Trạng thái   |
 * |----------------------------------------|--------------|
 * | content có văn bản                     | completed    |
 * | content = ''                           | empty        |
 * | content NULL và Cache = processing     | processing   |
 * | content NULL và Cache = failed         | failed       |
 * | content NULL                           | not_started  |
 *
 * documents.content là nguồn sự thật: đã lưu thì không còn báo "processing" dù Cache chưa kịp xóa (vd: tiến
 * trình dừng ngay sau khi ghi database).
 */
class DocumentStatusResolver
{
    public const NOT_STARTED = 'not_started';

    public const PROCESSING = 'processing';

    public const COMPLETED = 'completed';

    public const EMPTY = 'empty';

    public const FAILED = 'failed';

    public function __construct(private readonly DocumentProcessingState $state) {}

    /**
     * @return array{extraction_status: string, extraction_error: array{code: string, message: string}|null}
     */
    public function extraction(Document $document): array
    {
        $contentState = $document->contentState();
        if ($contentState === Document::CONTENT_TEXT) {
            return $this->result(self::COMPLETED);
        }
        if ($contentState === Document::CONTENT_EMPTY) {
            return $this->result(self::EMPTY);
        }

        $cached = $this->state->extraction($document->id);

        return match ($cached['status'] ?? null) {
            DocumentProcessingState::PROCESSING => $this->result(self::PROCESSING),
            DocumentProcessingState::FAILED => $this->result(self::FAILED, [
                'code' => (string) ($cached['code'] ?? ''),
                'message' => (string) ($cached['message'] ?? ''),
            ]),
            default => $this->result(self::NOT_STARTED),
        };
    }

    /**
     * @param  array{code: string, message: string}|null  $error
     * @return array{extraction_status: string, extraction_error: array{code: string, message: string}|null}
     */
    private function result(string $status, ?array $error = null): array
    {
        return ['extraction_status' => $status, 'extraction_error' => $error];
    }
}
