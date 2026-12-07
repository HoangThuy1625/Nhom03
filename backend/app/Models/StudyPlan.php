<?php

namespace App\Models;

use App\Enums\StudyPlanLevel;
use Database\Factories\StudyPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lộ trình học cá nhân hóa do AI tạo (migration 2026_11_06_143307; ROADMAP-B). Dữ liệu riêng của sinh viên: chỉ chủ sở
 * hữu đọc/sửa/xóa qua API sinh viên, không có API admin. Không cột nào được gán hàng loạt.
 *
 * plan_json (do StudyPlanService ghi, đã qua StudyPlanValidator):
 *  { version, inputs{course_id, course_title, hours_per_week, focus}, basis{…hồ sơ học tập đã dùng…}, overview,
 *    stages[{id, title, week_start, week_end, objective, tasks[{id, title, description, type, minutes, ref, done,
 *    done_at}]}], tips[], model, generated_at }
 */
#[Hidden(['user_id'])]
class StudyPlan extends Model
{
    /** @use HasFactory<StudyPlanFactory> */
    use HasFactory;

    public const PLAN_VERSION = 1;

    /** Số lộ trình lưu tối đa mỗi sinh viên – chặn tạo tràn lan. */
    public const MAX_PER_USER = 20;

    /** Số lần gọi AI tạo lộ trình tối đa mỗi sinh viên trong 24 giờ (kể cả lần lỗi) – giới hạn chi phí. */
    public const DAILY_GENERATION_LIMIT = 10;

    public const SUBJECT_MAX_LENGTH = 150;

    public const FOCUS_MAX_LENGTH = 500;

    public const MIN_WEEKS = 1;

    public const MAX_WEEKS = 16;

    public const MIN_HOURS_PER_WEEK = 1;

    public const MAX_HOURS_PER_WEEK = 40;

    /**
     * @var list<string>
     */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'level' => StudyPlanLevel::class,
            'duration_weeks' => 'integer',
            'plan_json' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array{done: int, total: int, percent: int}
     */
    public function taskProgress(): array
    {
        $done = 0;
        $total = 0;
        foreach ($this->plan_json['stages'] ?? [] as $stage) {
            foreach ($stage['tasks'] ?? [] as $task) {
                $total++;
                $done += ! empty($task['done']) ? 1 : 0;
            }
        }

        return ['done' => $done, 'total' => $total, 'percent' => $total === 0 ? 0 : intdiv($done * 100, $total)];
    }
}
