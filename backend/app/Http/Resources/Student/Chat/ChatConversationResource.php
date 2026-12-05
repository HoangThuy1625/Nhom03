<?php

namespace App\Http\Resources\Student\Chat;

use App\Models\AiConversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Hội thoại trợ lý AI của CHÍNH sinh viên: { id, title, course: {id, title}, started_at, updated_at, messages_count?,
 * messages? }. Không có user_id/thông tin người khác.
 *
 * @mixin AiConversation
 */
class ChatConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'course' => [
                'id' => (int) $this->course_id,
                'title' => $this->whenLoaded('course', fn () => $this->course?->title),
            ],
            'started_at' => $this->started_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'messages_count' => $this->whenCounted('messages'),
            'messages' => ChatMessageResource::collection($this->whenLoaded('messages')),
        ];
    }
}
