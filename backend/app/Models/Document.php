<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'title',
    'subject',
    'file_path',
    'original_name',
    'mime_type',
    'file_size',
])]
// file_path là đường dẫn nội bộ trên disk private; content có thể rất lớn (văn bản trích xuất cho AI)
#[Hidden(['file_path', 'content', 'summary_text', 'content_state', 'summary_present'])]
class Document extends Model
{
    /**
     * Đĩa lưu file tài liệu: "local" = storage/app/private, không truy cập công khai.
     */
    public const STORAGE_DISK = 'local';

    /**
     * Dung lượng tối đa (KB) – khớp upload_max_filesize = 20M của PHP.
     */
    public const MAX_FILE_SIZE_KB = 20480;

    /**
     * Định dạng được phép: phần mở rộng => MIME chuẩn lưu trong database.
     */
    public const ALLOWED_TYPES = [
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'txt' => 'text/plain',
    ];

    /**
     * Trạng thái cột content (không nạp nội dung): chưa trích xuất / trích xuất rỗng / có văn bản.
     */
    public const CONTENT_NONE = 'none';

    public const CONTENT_EMPTY = 'empty';

    public const CONTENT_TEXT = 'text';

    /**
     * Các cột nhẹ dùng cho danh sách/chi tiết – KHÔNG gồm content, summary_text (có thể vài MB).
     */
    public const LIGHT_COLUMNS = [
        'id', 'user_id', 'title', 'subject', 'file_path', 'original_name', 'mime_type', 'file_size',
        'created_at', 'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
        ];
    }

    /**
     * Chỉ chọn các cột nhẹ, kèm cờ trạng thái content/summary_text tính bằng SQL để không nạp
     * văn bản dài vào bộ nhớ PHP.
     */
    public function scopeWithContentFlags(Builder $query): Builder
    {
        $table = $query->getModel()->getTable();

        return $query
            ->select(array_map(fn (string $column) => "{$table}.{$column}", self::LIGHT_COLUMNS))
            ->selectRaw(
                "case when {$table}.content is null then ? when {$table}.content = '' then ? else ? end as content_state",
                [self::CONTENT_NONE, self::CONTENT_EMPTY, self::CONTENT_TEXT],
            )
            ->selectRaw(
                "case when {$table}.summary_text is null or {$table}.summary_text = '' then 0 else 1 end as summary_present",
            );
    }

    /**
     * Trạng thái content: lấy từ cờ SQL nếu có, nếu không thì suy ra từ thuộc tính đã nạp.
     */
    public function contentState(): string
    {
        $attributes = $this->getAttributes();

        if (isset($attributes['content_state'])) {
            return (string) $attributes['content_state'];
        }

        $content = $attributes['content'] ?? null;

        return match (true) {
            $content === null => self::CONTENT_NONE,
            $content === '' => self::CONTENT_EMPTY,
            default => self::CONTENT_TEXT,
        };
    }

    public function hasSummary(): bool
    {
        $attributes = $this->getAttributes();

        if (array_key_exists('summary_present', $attributes)) {
            return (bool) $attributes['summary_present'];
        }

        return filled($attributes['summary_text'] ?? null);
    }

    /**
     * Sinh viên sở hữu tài liệu.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Thư mục lưu file của một sinh viên trên disk private.
     */
    public static function storageDirectoryFor(int $userId): string
    {
        return "documents/{$userId}";
    }

    /**
     * Loại file (pdf, docx, pptx, txt) suy ra từ MIME đã lưu.
     */
    public function fileType(): ?string
    {
        return array_search($this->mime_type, self::ALLOWED_TYPES, true) ?: null;
    }
}
