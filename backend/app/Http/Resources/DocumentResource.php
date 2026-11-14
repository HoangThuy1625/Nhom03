<?php

namespace App\Http\Resources;

use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Thông tin tài liệu trả về cho frontend. Không bao giờ chứa file_path (đường dẫn nội bộ)
 * hay content (văn bản trích xuất, có thể rất lớn).
 *
 * @mixin Document
 */
class DocumentResource extends JsonResource
{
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
            // Chuẩn bị cho Sprint AI: cho biết đã có bản tóm tắt hay chưa
            'has_summary' => filled($this->summary_text),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
