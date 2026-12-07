<?php

namespace App\Http\Requests\Student\Goals;

use App\Enums\LearningGoalStatus;
use App\Models\LearningGoal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /api/student/learning-goals/{goal} (ANALYTICS-GOALS-A) – cập nhật một phần { goal?, start_date?, end_date?,
 * status? }. Quan hệ start_date ≤ end_date (kể cả khi chỉ gửi một trong hai) kiểm tra ở controller với giá trị hiện có.
 */
class UpdateLearningGoalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'goal' => ['sometimes', 'required', 'string', 'min:3', 'max:'.LearningGoal::GOAL_MAX_LENGTH],
            'start_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2099-12-31'],
            'end_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2099-12-31'],
            'status' => ['sometimes', 'required', 'string', Rule::in(LearningGoalStatus::values())],
        ];
    }

    public function messages(): array
    {
        return LearningGoalRules::MESSAGES + [
            'status.required' => 'Vui lòng chọn trạng thái.',
            'status.in' => 'Trạng thái mục tiêu không hợp lệ.',
        ];
    }
}
