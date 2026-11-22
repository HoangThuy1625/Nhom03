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
        ];
    }
}
