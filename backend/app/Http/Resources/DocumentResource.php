<?php

namespace App\Http\Resources;

use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Thông tin tài liệu trả về cho frontend. Không bao giờ chứa file_path (đường dẫn nội bộ)
 * hay content/summary_text (văn bản dài).
 *
 * Danh sách chỉ có cờ has_content/has_summary (tính bằng SQL); trang chi tiết có thêm
 * extraction_status/extraction_error qua withProcessing().
 *
 * @mixin Document
 */
class DocumentResource extends JsonResource
{
    /**
     * @var array{extraction_status: string, extraction_error: array{code: string, message: string}|null}|null
     */
    private ?array $processing = null;

    /**
     * @param  array{extraction_status: string, extraction_error: array{code: string, message: string}|null}  $processing
     */
    public function withProcessing(array $processing): static
    {
        $this->processing = $processing;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'subject' => $this->subject,
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'file_type' => $this->fileType(),
            'file_size' => $this->file_size,
            'has_content' => $this->contentState() === Document::CONTENT_TEXT,
            'has_summary' => $this->hasSummary(),
            $this->mergeWhen($this->processing !== null, fn () => $this->processing),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
