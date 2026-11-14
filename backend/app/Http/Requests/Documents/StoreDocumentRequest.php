<?php

namespace App\Http\Requests\Documents;

use App\Models\Document;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Chỉ nhận file PDF, DOCX, PPTX, TXT tối đa 20 MB. "extensions" kiểm tra đuôi file; nội dung thật
     * (finfo) được kiểm tra theo từng loại:
     *  - PDF, DOCX, PPTX: "mimes" và loại suy ra từ nội dung phải trùng đúng với đuôi file.
     *  - TXT: nội dung phải là văn bản (MIME "text/*"), vì ghi chú chứa code C, Python, CSV, HTML
     *    được finfo nhận là text/x-c, text/csv, text/html... Tệp nhị phân đổi đuôi .txt vẫn bị từ chối.
     * Không nhận user_id: chủ sở hữu luôn là người dùng đang đăng nhập.
     */
    public function rules(): array
    {
        $types = implode(',', array_keys(Document::ALLOWED_TYPES));
        // Gửi "file[]" (mảng) thì không phải UploadedFile; rule "file" bên dưới sẽ từ chối với 422
        $upload = $this->file('file');
        $isText = $upload instanceof UploadedFile
            && strtolower($upload->getClientOriginalExtension()) === 'txt';
        $binaryTypes = implode(',', array_diff(array_keys(Document::ALLOWED_TYPES), ['txt']));

        return [
            'file' => [
                'bail',
                'required',
                'file',
                'max:'.Document::MAX_FILE_SIZE_KB,
                "extensions:{$types}",
                $isText ? 'mimetypes:text/*' : "mimes:{$binaryTypes}",
                function (string $attribute, mixed $value, Closure $fail) use ($isText) {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }
                    if (! $isText && strtolower($value->getClientOriginalExtension()) !== $value->guessExtension()) {
                        $fail('Nội dung tệp không khớp với phần mở rộng của tệp.');
                    }
                    if (mb_strlen($value->getClientOriginalName()) > 255) {
                        $fail('Tên tệp không được vượt quá 255 ký tự.');
                    }
                },
            ],
            'title' => ['nullable', 'string', 'max:255'],
            'subject' => ['required', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Vui lòng chọn tệp tài liệu.',
            'file.file' => 'Tệp tải lên không hợp lệ.',
            'file.uploaded' => 'Không tải được tệp lên máy chủ. Tệp có thể vượt quá giới hạn 20 MB.',
            'file.max' => 'Tệp không được vượt quá 20 MB.',
            'file.extensions' => 'Chỉ chấp nhận tệp PDF, DOCX, PPTX hoặc TXT.',
            'file.mimes' => 'Chỉ chấp nhận tệp PDF, DOCX, PPTX hoặc TXT.',
            'file.mimetypes' => 'Tệp .txt phải có nội dung văn bản, không phải tệp nhị phân.',
            'title.string' => 'Tên tài liệu không hợp lệ.',
            'title.max' => 'Tên tài liệu không được vượt quá 255 ký tự.',
            'subject.required' => 'Vui lòng nhập môn học.',
            'subject.string' => 'Môn học không hợp lệ.',
            'subject.max' => 'Tên môn học không được vượt quá 100 ký tự.',
        ];
    }
}
