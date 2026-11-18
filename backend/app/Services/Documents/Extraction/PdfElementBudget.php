<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;

/**
 * Ngân sách phần tử cấu trúc dùng chung cho CẢ một tệp PDF (không đặt lại theo từng object).
 *
 * Cách đếm (không trùng, không bỏ sót):
 *  - mỗi phần tử của một mảng: +1 (kể cả phần tử là mảng/từ điển con – nội dung con được đếm tiếp);
 *  - mỗi cặp khóa–giá trị của một từ điển: +1 (token lạ đứng ở vị trí khóa cũng +1);
 *  - áp dụng cho object thường, object trong /ObjStm (sau giải nén) và mọi cấp lồng nhau;
 *  - chỉ đếm ở lượt đọc chính; các lần đọc lại để giải tham chiếu gián tiếp không đếm thêm.
 * Đúng giới hạn được phép; vượt 1 phần tử → pdf_too_complex. Không có tràn số: kiểm tra trước khi cộng.
 */
final class PdfElementBudget
{
    private int $used = 0;

    public function __construct(private readonly int $limit) {}

    public function add(int $elements = 1): void
    {
        if ($elements < 0 || $elements > $this->limit - $this->used) {
            throw DocumentExtractionException::tooComplex();
        }
        $this->used += $elements;
    }

    public function used(): int
    {
        return $this->used;
    }
}
