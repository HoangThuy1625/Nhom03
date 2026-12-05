<?php

namespace App\Http\Resources\Student\Chat;

use App\Models\AiMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Tin nhắn trợ lý AI: { id, role, content, sources: [{document_id, title}], created_at }.
 * sources chỉ có ở tin nhắn assistant (user → []); do máy chủ xác định từ ngữ cảnh đã dùng.
 *
 * @mixin AiMessage
 */
class ChatMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sources = [];
        if ($this->role === AiMessage::ROLE_ASSISTANT && is_array($this->sources)) {
            foreach ($this->sources as $source) {
                if (is_array($source) && isset($source['document_id'], $source['title'])) {
                    $sources[] = ['document_id' => (int) $source['document_id'], 'title' => (string) $source['title']];
                }
            }
        }

        return [
            'id' => $this->id,
            'role' => $this->role,
            'content' => $this->content,
            'sources' => $sources,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
