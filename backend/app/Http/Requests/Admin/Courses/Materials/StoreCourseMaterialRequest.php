<?php

namespace App\Http\Requests\Admin\Courses\Materials;

use App\Http\Requests\Documents\StoreDocumentRequest;

/**
 * POST /api/admin/courses/{course}/materials – tải học liệu lên.
 *
 * Dùng lại đúng quy tắc tệp của tài liệu cá nhân (PDF/DOCX/PPTX/TXT, tối đa 20 MB, kiểm tra nội dung thật).
 * Không nhận subject (lấy theo khóa học) và không nhận các trường hệ thống: user_id, scope, material_type,
 * course_id, document_id, file_path, retired_* – validated() chỉ trả file, title, sort_order.
 */
class StoreCourseMaterialRequest extends StoreDocumentRequest
{
    public const MAX_SORT_ORDER = 100000;

    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['subject']);

        return $rules + [
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_SORT_ORDER],
        ];
    }

    public function messages(): array
    {
        $messages = array_filter(
            parent::messages(),
            fn (string $key) => ! str_starts_with($key, 'subject.'),
            ARRAY_FILTER_USE_KEY,
        );

        return $messages + [
            'file.required' => 'Vui lòng chọn tệp học liệu.',
            'title.max' => 'Tên học liệu không được vượt quá 255 ký tự.',
        ] + SortOrderMessages::all();
    }
}
