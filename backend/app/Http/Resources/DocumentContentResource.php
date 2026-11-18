<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Nội dung văn bản đã trích xuất để hiển thị (văn bản thuần, không phải HTML).
 *
 * - truncated_for_display: chỉ trả về display_limit ký tự đầu.
 * - truncated_at_storage: nội dung đã bị cắt khi lưu (độ dài đúng bằng giới hạn lưu trữ).
 */
class DocumentContentResource extends JsonResource
{
    public function __construct(private readonly string $content)
    {
        parent::__construct($content);
    }

    public function toArray(Request $request): array
    {
        $displayLimit = (int) config('documents.display_max_chars');
        $storageLimit = (int) config('documents.extraction.content_max_chars');
        $storedChars = mb_strlen($this->content, 'UTF-8');
        $text = $storedChars > $displayLimit
            ? mb_substr($this->content, 0, $displayLimit, 'UTF-8')
            : $this->content;

        return [
            'text' => $text,
            'stored_chars' => $storedChars,
            'returned_chars' => mb_strlen($text, 'UTF-8'),
            'display_limit' => $displayLimit,
            'storage_limit' => $storageLimit,
            'truncated_for_display' => $storedChars > $displayLimit,
            'truncated_at_storage' => $storedChars >= $storageLimit,
        ];
    }
}
