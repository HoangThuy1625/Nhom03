<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;

/**
 * Xác định /Type của một từ điển object cho việc đếm trang và nhận diện /ObjStm.
 *
 * smalot đọc /Type theo hai cách khác nhau (smalot/pdfparser 2.13.1):
 *  - Parser::parseHeader() dựng Header bằng `$elements[$name] = …` → lần xuất hiện CUỐI CÙNG thắng. Header
 *    này quyết định object là Page (PDFObject::factory) và có phải /ObjStm không (Parser::parseObject).
 *  - RawDataParser::getHeaderValue() trả về lần xuất hiện ĐẦU TIÊN → chỉ dùng để quyết định bỏ qua dữ liệu
 *    ảnh. Quy tắc ảnh vì vậy nằm riêng trong PdfComplexityInspector (đọc lần đầu), không dùng lớp này.
 *
 * Để không phụ thuộc vào thứ tự: xét MỌI lần xuất hiện của /Type.
 *  - Mọi giá trị giống nhau → dùng giá trị đó.
 *  - Có giá trị không phải tên (vd: tham chiếu gián tiếp) → không xác định an toàn → từ chối.
 *  - Các giá trị mâu thuẫn mà có liên quan Page hoặc ObjStm → từ chối (có thể dùng để giấu trang/object).
 *  - Mâu thuẫn không liên quan Page/ObjStm → trả null (không phải trang, không phải ObjStm).
 */
final class PdfObjectType
{
    private const CRITICAL = ['Page', 'ObjStm'];

    /**
     * @param  array<string, list<array>>  $dictionary  Từ điển cấp ngoài cùng do PdfSyntaxReader trả về
     *
     * @throws DocumentExtractionException
     */
    public static function resolve(array $dictionary): ?string
    {
        $values = $dictionary['Type'] ?? [];
        if ($values === []) {
            return null;
        }

        $names = [];
        foreach ($values as $value) {
            if ($value[0] !== 'name') {
                throw DocumentExtractionException::tooComplex();
            }
            $names[$value[1]] = true;
        }

        if (count($names) === 1) {
            return array_key_first($names);
        }

        if (array_intersect(array_keys($names), self::CRITICAL) !== []) {
            throw DocumentExtractionException::tooComplex();
        }

        return null;
    }
}
