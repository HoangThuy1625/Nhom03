<?php

namespace App\Http\Requests\Student\StudyPlans;

use App\Enums\StudyPlanLevel;
use App\Models\StudyPlan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/student/study-plans (ROADMAP-B) – { subject, course_id?, level, duration_weeks, hours_per_week, focus? }.
 * user_id lấy từ người gọi; quyền với course_id (đã ghi danh) do StudyPlanService kiểm tra.
 */
class StoreStudyPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'subject' => is_string($this->input('subject')) ? trim($this->input('subject')) : $this->input('subject'),
            'focus' => is_string($this->input('focus')) ? (trim($this->input('focus')) ?: null) : $this->input('focus'),
        ]);
    }

    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'min:2', 'max:'.StudyPlan::SUBJECT_MAX_LENGTH],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'level' => ['required', 'string', Rule::in(StudyPlanLevel::values())],
            'duration_weeks' => ['required', 'integer', 'min:'.StudyPlan::MIN_WEEKS, 'max:'.StudyPlan::MAX_WEEKS],
            'hours_per_week' => ['required', 'integer', 'min:'.StudyPlan::MIN_HOURS_PER_WEEK, 'max:'.StudyPlan::MAX_HOURS_PER_WEEK],
            'focus' => ['nullable', 'string', 'max:'.StudyPlan::FOCUS_MAX_LENGTH],
        ];
    }

    public function messages(): array
    {
        return [
            'subject.required' => 'Vui lòng nhập môn học hoặc chủ đề.',
            'subject.min' => 'Môn học cần ít nhất :min ký tự.',
            'subject.max' => 'Môn học tối đa :max ký tự.',
            'course_id.integer' => 'Khóa học không hợp lệ.',
            'course_id.min' => 'Khóa học không hợp lệ.',
            'level.required' => 'Vui lòng chọn trình độ.',
            'level.in' => 'Trình độ không hợp lệ.',
            'duration_weeks.required' => 'Vui lòng chọn thời lượng.',
            'duration_weeks.integer' => 'Thời lượng phải là số tuần.',
            'duration_weeks.min' => 'Thời lượng tối thiểu :min tuần.',
            'duration_weeks.max' => 'Thời lượng tối đa :max tuần.',
            'hours_per_week.required' => 'Vui lòng nhập số giờ học mỗi tuần.',
            'hours_per_week.integer' => 'Số giờ mỗi tuần phải là số nguyên.',
            'hours_per_week.min' => 'Tối thiểu :min giờ mỗi tuần.',
            'hours_per_week.max' => 'Tối đa :max giờ mỗi tuần.',
            'focus.max' => 'Ghi chú tối đa :max ký tự.',
        ];
    }

    /**
     * @return array{subject: string, course_id: int|null, level: string, duration_weeks: int, hours_per_week: int, focus: string|null}
     */
    public function planInput(): array
    {
        return [
            'subject' => (string) $this->validated('subject'),
            'course_id' => $this->validated('course_id') !== null ? (int) $this->validated('course_id') : null,
            'level' => (string) $this->validated('level'),
            'duration_weeks' => (int) $this->validated('duration_weeks'),
            'hours_per_week' => (int) $this->validated('hours_per_week'),
            'focus' => $this->validated('focus'),
        ];
    }
}
