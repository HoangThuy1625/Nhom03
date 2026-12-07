<?php

namespace App\Http\Requests\Student\Goals;

use App\Models\LearningGoal;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/student/learning-goals (ANALYTICS-GOALS-A) – { goal, start_date, end_date }. Trạng thái mới luôn là
 * in_progress; user_id lấy từ người gọi; trường khác bị bỏ qua.
 */
class StoreLearningGoalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'goal' => ['required', 'string', 'min:3', 'max:'.LearningGoal::GOAL_MAX_LENGTH],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2099-12-31'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date', 'before_or_equal:2099-12-31'],
        ];
    }

    public function after(): array
    {
        return [fn ($validator) => LearningGoalRules::checkDuration(
            $validator,
            $this->input('start_date'),
            $this->input('end_date'),
        )];
    }

    public function messages(): array
    {
        return LearningGoalRules::MESSAGES;
    }
}
