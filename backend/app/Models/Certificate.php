<?php

namespace App\Models;

use App\Enums\CertificateStatus;
use Database\Factories\CertificateFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Chứng chỉ hoàn thành khóa học (migration 2026_12_01_000001; ERD_DATABASE_STATUS.md mục 4.8).
 *
 * Dữ liệu dẫn xuất: chỉ CertificateIssuer tạo (cùng transaction với lịch sử 'issue' và enrollment → completed). Không
 * có cột nào được gán hàng loạt, không có API xóa. student_name_snapshot / course_title_snapshot giữ tên lúc cấp.
 * final_score, learning_material_percent là dữ liệu học tập cá nhân – resource admin không được trả (mục 4.8.1).
 */
#[Hidden(['file_path'])]
class Certificate extends Model
{
    /** @use HasFactory<CertificateFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $attributes = [
        'status' => 'issued',
    ];

    protected function casts(): array
    {
        return [
            'status' => CertificateStatus::class,
            'final_score' => 'decimal:2',
            'learning_material_percent' => 'integer',
            'issued_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class)->withTrashed();
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(CertificateStatusHistory::class)->orderBy('performed_at')->orderBy('id');
    }
}
