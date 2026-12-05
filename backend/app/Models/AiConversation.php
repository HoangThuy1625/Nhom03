<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Cuộc trò chuyện với trợ lý AI của MỘT sinh viên về MỘT khóa học (CHATBOT-MVP).
 *
 * Chỉ chủ sở hữu (user_id) được xem/gửi tin – kiểm tra ở controller (truy vấn theo user_id), không có API cho admin.
 * Không gán hàng loạt: mọi giá trị do service ghi bằng forceFill. Thời gian do PHP/Laravel ghi (không dựa vào DEFAULT
 * của MySQL).
 *
 * @property int $id
 * @property int $user_id
 * @property int $course_id
 * @property string $title
 * @property Carbon $started_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AiConversation extends Model
{
    public const TITLE_MAX_LENGTH = 120;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'course_id' => 'integer',
            'started_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Kể cả khóa học đã xóa mềm – để hiển thị tên trong lịch sử */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class)->withTrashed();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AiMessage::class, 'conversation_id')->orderBy('id');
    }
}
