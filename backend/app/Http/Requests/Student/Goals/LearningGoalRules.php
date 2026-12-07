<?php

namespace App\Http\Requests\Student\Goals;

use App\Models\LearningGoal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;
use Throwable;

/**
 * Quy tắc và thông báo dùng chung cho tạo/sửa mục tiêu học tập.
 */
final class LearningGoalRules
{
    public const MESSAGES = [
        'goal.required' => 'Vui lòng nhập nội dung mục tiêu.',
        'goal.string' => 'Nội dung mục tiêu không hợp lệ.',
        'goal.min' => 'Nội dung mục tiêu cần ít nhất :min ký tự.',
        'goal.max' => 'Nội dung mục tiêu tối đa :max ký tự.',
        'start_date.required' => 'Vui lòng chọn ngày bắt đầu.',
        'start_date.date_format' => 'Ngày bắt đầu không hợp lệ.',
        'start_date.after_or_equal' => 'Ngày bắt đầu không hợp lệ.',
        'start_date.before_or_equal' => 'Ngày bắt đầu không hợp lệ.',
        'end_date.required' => 'Vui lòng chọn ngày kết thúc.',
        'end_date.date_format' => 'Ngày kết thúc không hợp lệ.',
        'end_date.after_or_equal' => 'Ngày kết thúc phải từ ngày bắt đầu trở đi.',
        'end_date.before_or_equal' => 'Ngày kết thúc không hợp lệ.',
    ];

    public const END_BEFORE_START = 'Ngày kết thúc phải từ ngày bắt đầu trở đi.';

    public const TOO_LONG = 'Mục tiêu kéo dài tối đa '.LearningGoal::MAX_DURATION_DAYS.' ngày.';

    /**
     * Thêm lỗi end_date khi khoảng thời gian vượt giới hạn (chỉ khi cả hai ngày đã hợp lệ về định dạng).
     */
    public static function checkDuration(Validator $validator, mixed $start, mixed $end): void
    {
        if ($validator->errors()->hasAny(['start_date', 'end_date'])) {
            return;
        }
        $message = self::durationError($start, $end);
        if ($message !== null) {
            $validator->errors()->add('end_date', $message);
        }
    }

    /**
     * null nếu hợp lệ; ngược lại là thông báo lỗi cho end_date.
     */
    public static function durationError(mixed $start, mixed $end): ?string
    {
        try {
            $from = CarbonImmutable::createFromFormat('!Y-m-d', (string) $start);
            $to = CarbonImmutable::createFromFormat('!Y-m-d', (string) $end);
        } catch (Throwable) {
            return null;
        }
        if ($to->lt($from)) {
            return self::END_BEFORE_START;
        }

        return $from->diffInDays($to) > LearningGoal::MAX_DURATION_DAYS ? self::TOO_LONG : null;
    }
}
