<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Document;
use Illuminate\Http\Request;

/**
 * Tìm tài liệu CÁ NHÂN (scope = personal, chưa xóa mềm) của sinh viên đang đăng nhập; không thuộc quyền sở hữu,
 * là học liệu khóa học hay đã xóa mềm thì trả 404 (không tiết lộ tài liệu có tồn tại hay không).
 * Chỉ nạp các cột nhẹ (không nạp content/summary_text).
 */
trait ResolvesOwnedDocument
{
    /**
     * ID nhận dạng chuỗi: ID vượt giới hạn số nguyên của PHP (vd: 99999999999999999999) không thể
     * là khóa chính hợp lệ nên trả 404 ngay, thay vì gây TypeError/HTTP 500.
     */
    protected function findOwnedDocument(Request $request, string $documentId): Document
    {
        // Bỏ số 0 ở đầu để "007" vẫn tìm tài liệu 7 như khi ép kiểu int trước đây
        $id = filter_var(ltrim($documentId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $document = $id === false
            ? null
            : $request->user()->documents()->personal()->withContentFlags()->find($id);

        return $document ?? abort(404, 'Không tìm thấy tài liệu.');
    }
}
