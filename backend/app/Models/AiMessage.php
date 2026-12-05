<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Tin nhắn trong cuộc trò chuyện AI (CHATBOT-MVP). Chỉ có created_at (không có updated_at); giá trị do service ghi
 * tường minh bằng giờ PHP/Laravel – không dựa vào DEFAULT CURRENT_TIMESTAMP của MySQL.
 *
 * `sources` (chỉ tin nhắn assistant): danh sách {document_id, title} học liệu đã được đưa vào ngữ cảnh khi trả lời –
 * do máy chủ xác định, không lấy từ nội dung AI tự khai.
 *
 * @property int $id
 * @property int $conversation_id
 * @property string $role
 * @property string $content
 * @property list<array{document_id: int, title: string}>|null $sources
 * @property Carbon $created_at
 */
class AiMessage extends Model
{
    public const ROLE_USER = 'user';

    public const ROLE_ASSISTANT = 'assistant';

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'conversation_id' => 'integer',
            'sources' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }
}
