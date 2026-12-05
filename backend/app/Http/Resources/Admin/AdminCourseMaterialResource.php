<?php

namespace App\Http\Resources\Admin;

use App\Models\CourseDocument;
use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Học liệu trong khóa học cho admin (liệt kê tường minh từng trường).
 *
 * `id` là ID tài liệu – trùng tham số {document} của route. Không bao giờ trả file_path, user_id, content hay
 * summary_text. Document phải được nạp bằng withContentFlags() (chỉ cột nhẹ).
 *
 * @mixin CourseDocument
 */
class AdminCourseMaterialResource extends JsonResource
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
        /** @var Document $document */
        $document = $this->document;

        return [
            'id' => $document->id,
            'course_id' => $this->course_id,
            'title' => $document->title,
            'subject' => $document->subject,
            'material_type' => $document->material_type?->value,
            'original_name' => $document->original_name,
            'mime_type' => $document->mime_type,
            'file_type' => $document->fileType(),
            'file_size' => $document->file_size,
            'sort_order' => $this->sort_order,
            'status' => $this->isRetired() ? 'retired' : 'active',
            'retired_at' => $this->retired_at?->toIso8601String(),
            'retired_by' => $this->whenLoaded('retiredBy', fn () => $this->retiredBy
                ? ['id' => $this->retiredBy->id, 'full_name' => $this->retiredBy->full_name]
                : null),
            'retired_reason' => $this->retired_reason,
            'has_content' => $document->contentState() === Document::CONTENT_TEXT,
            // P0.5 V-2: chỉ học liệu video có khối này (tài liệu giữ nguyên cấu trúc cũ); URL luôn ở dạng chuẩn
            $this->mergeWhen($document->isVideo(), fn () => ['video' => [
                'provider' => 'youtube',
                'video_id' => $document->youtubeVideoId(),
                'video_url' => $document->video_url,
                'duration_seconds' => $document->duration_seconds,
            ]]),
            $this->mergeWhen($this->processing !== null, fn () => $this->processing),
            'attached_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
