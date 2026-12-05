<?php

namespace App\Http\Resources\Student;

use App\Models\CourseDocument;
use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Học liệu khóa học cho sinh viên (allowlist). `id` là ID tài liệu. Không có file_path, user_id, content,
 * retired_by/retired_reason (dữ liệu quản trị). Document phải được nạp bằng withContentFlags().
 *
 * @mixin CourseDocument
 */
class StudentCourseMaterialResource extends JsonResource
{
    /**
     * Khóa lưu { is_completed, completed_at, counts_toward_progress } trên model (setRelation – chỉ trong bộ nhớ).
     */
    public const COMPLETION = 'completion';

    public function toArray(Request $request): array
    {
        /** @var Document $document */
        $document = $this->document;

        return [
            'id' => $document->id,
            'course_id' => $this->course_id,
            'title' => $document->title,
            'material_type' => $document->material_type?->value,
            'original_name' => $document->original_name,
            'mime_type' => $document->mime_type,
            'file_type' => $document->fileType(),
            'file_size' => $document->file_size,
            'sort_order' => $this->sort_order,
            'is_retired' => $this->isRetired(),
            'has_content' => $document->contentState() === Document::CONTENT_TEXT,
            // P0.5 V-2 (D11): sinh viên chỉ nhận ID video để nhúng player – KHÔNG nhận video_url; chỉ học liệu video có
            // khối này (tài liệu giữ nguyên cấu trúc cũ)
            $this->mergeWhen($document->isVideo(), fn () => ['video' => [
                'provider' => 'youtube',
                'video_id' => $document->youtubeVideoId(),
                'duration_seconds' => $document->duration_seconds,
            ]]),
            // P2-3: trạng thái hoàn thành của enrollment CHÍNH người gọi – chỉ khi controller đã nạp theo lô
            // (StudentCourseMaterialController::withCompletion); chưa nạp → bỏ các khóa này, không tự truy vấn.
            $this->mergeWhen($this->resource->relationLoaded(self::COMPLETION),
                fn () => $this->resource->getRelation(self::COMPLETION)),
        ];
    }
}
