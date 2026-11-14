<?php

namespace App\Http\Requests\Documents;

use App\Models\Document;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Tham số tìm kiếm, lọc và phân trang cho GET /api/documents.
 */
class ListDocumentsRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 10;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'subject' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(array_keys(Document::ALLOWED_TYPES))],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function messages(): array
    {
        return [
            'q.max' => 'Từ khóa tìm kiếm không được vượt quá 100 ký tự.',
            'subject.max' => 'Tên môn học không được vượt quá 100 ký tự.',
            'type.in' => 'Loại tệp không hợp lệ.',
            'page.integer' => 'Số trang không hợp lệ.',
            'page.min' => 'Số trang không hợp lệ.',
            'per_page.integer' => 'Số tài liệu mỗi trang không hợp lệ.',
            'per_page.min' => 'Số tài liệu mỗi trang không hợp lệ.',
            'per_page.max' => 'Mỗi trang hiển thị tối đa 50 tài liệu.',
        ];
    }
}
