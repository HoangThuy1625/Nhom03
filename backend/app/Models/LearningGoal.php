<?php

namespace App\Models;

use App\Enums\LearningGoalStatus;
use Database\Factories\LearningGoalFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mục tiêu học tập cá nhân của sinh viên (migration 2026_11_06_143313; ANALYTICS-GOALS-A). Dữ liệu riêng: chỉ chủ sở
 * hữu đọc/sửa/xóa qua API sinh viên, không có API admin. Không cột nào được gán hàng loạt – controller đặt giá trị đã
 * kiểm tra bằng forceFill; user_id luôn lấy từ người gọi.
 */
#[Hidden(['user_id'])]
class LearningGoal extends Model
{
    /** @use HasFactory<LearningGoalFactory> */
    use HasFactory;

    /** Độ dài tối đa nội dung mục tiêu (cột VARCHAR(255)). */
    public const GOAL_MAX_LENGTH = 255;

    /** Số mục tiêu tối đa mỗi sinh viên (mọi trạng thái) – chặn tạo tràn lan. */
    public const MAX_PER_USER = 50;

    /** Khoảng thời gian tối đa của một mục tiêu (ngày). */
    public const MAX_DURATION_DAYS = 730;

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $attributes = [
        'status' => 'in_progress',
    ];

    protected function casts(): array
    {
        return [
            'status' => LearningGoalStatus::class,
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
