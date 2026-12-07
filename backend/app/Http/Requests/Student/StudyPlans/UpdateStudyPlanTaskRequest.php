<?php

namespace App\Http\Requests\Student\StudyPlans;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/student/study-plans/{plan}/tasks/{task} (ROADMAP-B) – { done: boolean }.
 */
class UpdateStudyPlanTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['done' => ['required', 'boolean']];
    }

    public function messages(): array
    {
        return ['done.required' => 'Thiếu trạng thái nhiệm vụ.', 'done.boolean' => 'Trạng thái nhiệm vụ không hợp lệ.'];
    }
}
