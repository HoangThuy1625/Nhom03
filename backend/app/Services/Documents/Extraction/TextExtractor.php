<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;

/**
 * Đọc văn bản thô từ một loại tệp.
 */
interface TextExtractor
{
    /**
     * @param  string  $path  Đường dẫn tuyệt đối trên disk private (chỉ dùng phía server)
     * @param  int  $maxBytes  Ngân sách byte UTF-8 tối đa của văn bản thô trả về
     * @param  ExtractionDeadline|null  $deadline  Hạn chót; vòng lặp dài phải kiểm tra định kỳ
     *
     * @throws DocumentExtractionException
     */
    public function extract(string $path, int $maxBytes, ?ExtractionDeadline $deadline = null): RawText;
}
