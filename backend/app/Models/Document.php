<?php

namespace App\Models;

use App\Enums\DocumentScope;
use App\Enums\MaterialType;
use App\Services\Courses\YouTubeVideoId;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'title',
    'subject',
    'file_path',
    'original_name',
    'mime_type',
    'file_size',
])]
// scope, material_type, user_id KHÔNG nằm trong Fillable: do server đặt (tài liệu cá nhân mặc định 'personal';
// học liệu khóa học do API quản trị đặt tường minh).
// file_path là đường dẫn nội bộ trên disk private; content có thể rất lớn (văn bản trích xuất cho AI).
// video_url (P0.5): chỉ resource admin trả tường minh; sinh viên chỉ nhận video_id (D11).
// video_source, video_url, duration_seconds KHÔNG nằm trong Fillable: do API thêm video đặt sau khi xác thực.
#[Hidden(['file_path', 'content', 'summary_text', 'content_state', 'summary_present', 'video_url'])]
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Giá trị mặc định khớp DEFAULT của migration P0.2a, để model vừa tạo có đúng scope/material_type.
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'scope' => 'personal',
        'material_type' => 'document',
    ];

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
        'id', 'user_id', 'scope', 'material_type', 'title', 'subject', 'file_path', 'original_name', 'mime_type',
        'file_size', 'video_source', 'video_url', 'duration_seconds', 'created_at', 'updated_at', 'deleted_at',
    ];

    protected function casts(): array
    {
        return [
            'scope' => DocumentScope::class,
            'material_type' => MaterialType::class,
            'file_size' => 'integer',
            'duration_seconds' => 'integer',
        ];
    }

    /**
     * Học liệu video (P0.5) – không có tệp, không có văn bản để trích xuất/đọc.
     */
    public function isVideo(): bool
    {
        return $this->material_type === MaterialType::Video;
    }

    /**
     * ID video YouTube suy ra từ URL dạng chuẩn đã lưu; null nếu không phải video hoặc URL không đúng dạng chuẩn.
     */
    public function youtubeVideoId(): ?string
    {
        return $this->isVideo() ? YouTubeVideoId::fromCanonicalUrl($this->video_url) : null;
    }

    /**
     * Chỉ tài liệu cá nhân của sinh viên (không bao giờ là học liệu khóa học).
     */
    public function scopePersonal(Builder $query): Builder
    {
        return $query->where($query->getModel()->qualifyColumn('scope'), DocumentScope::Personal->value);
    }

    /**
     * Chỉ học liệu khóa học (do admin tải lên).
     */
    public function scopeCourseMaterial(Builder $query): Builder
    {
        return $query->where($query->getModel()->qualifyColumn('scope'), DocumentScope::Course->value);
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
     * Người tải lên / chủ sở hữu: sinh viên với tài liệu cá nhân, admin với học liệu khóa học.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Các liên kết học liệu – khóa học (chỉ có với scope = course).
     */
    public function courseDocuments(): HasMany
    {
        return $this->hasMany(CourseDocument::class);
    }

    /**
     * Quiz được tạo từ tài liệu này (không gồm quiz đã xóa mềm; dùng withTrashed() khi cần kiểm tra tham chiếu).
     */
    public function quizzes(): HasMany
    {
        return $this->hasMany(Quiz::class);
    }

    /**
     * Có quiz nào tham chiếu tài liệu (KỂ CẢ quiz đã xóa mềm) – FK quizzes.document_id là RESTRICT,
     * nên tài liệu như vậy không được xóa cứng (F5).
     */
    public function isReferencedByQuizzes(): bool
    {
        return $this->quizzes()->withTrashed()->exists();
    }

    /**
     * Thư mục lưu file của một sinh viên trên disk private.
     */
    public static function storageDirectoryFor(int $userId): string
    {
        return "documents/{$userId}";
    }

    /**
     * Thư mục lưu học liệu của một khóa học trên disk private (F1): course-materials/{course_id}.
     */
    public static function courseMaterialDirectoryFor(int $courseId): string
    {
        return "course-materials/{$courseId}";
    }

    /**
     * file_path nằm đúng thư mục được phép của tài liệu (không có "..", không thoát ra ngoài):
     *  - tài liệu cá nhân: documents/{user_id}/<tên tệp>;
     *  - học liệu khóa học: course-materials/{course_id}/<tên tệp> (F1) – {course_id} là khóa học nơi file được tải
     *    lên ban đầu (học liệu gắn sang khóa học khác vẫn giữ file tại chỗ). Tên tệp bắt đầu bằng chữ/số và chỉ gồm
     *    [A-Za-z0-9._-] (đúng quy ước {uuid}.{ext}): loại ".", khoảng trắng, ký tự điều khiển; dùng \z thay cho $
     *    để không chấp nhận ký tự xuống dòng ở cuối.
     */
    public function isStoredInOwnDirectory(): bool
    {
        $path = (string) $this->file_path;
        if ($path === '' || str_contains($path, '..') || str_contains($path, '\\')) {
            return false;
        }

        if ($this->scope === DocumentScope::Course) {
            return preg_match('#^course-materials/[1-9][0-9]*/[A-Za-z0-9][A-Za-z0-9._-]*\z#', $path) === 1;
        }

        return str_starts_with($path, self::storageDirectoryFor((int) $this->user_id).'/');
    }

    /**
     * Loại file (pdf, docx, pptx, txt) suy ra từ MIME đã lưu.
     */
    public function fileType(): ?string
    {
        return array_search($this->mime_type, self::ALLOWED_TYPES, true) ?: null;
    }
}
