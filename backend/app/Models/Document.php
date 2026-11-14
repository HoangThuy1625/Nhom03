<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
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
#[Hidden(['file_path', 'content'])]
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

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
        ];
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
