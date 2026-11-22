<?php

namespace App\Http\Requests\Admin\Courses;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/admin/courses/{course}/completion-requirements – khớp CHECK của migration 2026_11_20_000004:
 * min_final_score 0–100 (DECIMAL(5,2)), required_learning_material_percent 0–100, video_watch_threshold_percent 1–100.
 */
class UpdateCompletionRequirementsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'min_final_score' => ['required', 'numeric', 'decimal:0,2', 'between:0,100'],
            'required_learning_material_percent' => ['required', 'integer', 'between:0,100'],
            'video_watch_threshold_percent' => ['required', 'integer', 'between:1,100'],
        ];
    }

    public function messages(): array
    {
        return [
            'min_final_score.required' => 'Vui lòng nhập điểm tối thiểu.',
            'min_final_score.numeric' => 'Điểm tối thiểu phải là số.',
            'min_final_score.decimal' => 'Điểm tối thiểu có tối đa 2 chữ số thập phân.',
            'min_final_score.between' => 'Điểm tối thiểu phải từ 0 đến 100.',
            'required_learning_material_percent.required' => 'Vui lòng nhập tỷ lệ học liệu phải hoàn thành.',
            'required_learning_material_percent.integer' => 'Tỷ lệ học liệu phải là số nguyên.',
            'required_learning_material_percent.between' => 'Tỷ lệ học liệu phải từ 0 đến 100.',
            'video_watch_threshold_percent.required' => 'Vui lòng nhập ngưỡng xem video.',
            'video_watch_threshold_percent.integer' => 'Ngưỡng xem video phải là số nguyên.',
            'video_watch_threshold_percent.between' => 'Ngưỡng xem video phải từ 1 đến 100.',
        ];
    }
}
