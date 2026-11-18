<?php

/*
|--------------------------------------------------------------------------
| Tài liệu học tập – giới hạn xử lý nội dung (Sprint 3)
|--------------------------------------------------------------------------
|
| documents.content là LONGTEXT utf8mb4 (tối đa 4.294.967.295 byte ≈ 1,07 tỷ ký tự 4 byte),
| nên 500.000 ký tự (tối đa ~2 MB) nằm rất xa giới hạn cột. Các giới hạn dưới đây chủ yếu để
| bảo vệ bộ nhớ PHP (memory_limit 128M) và thời gian xử lý.
|
*/

return [

    'extraction' => [
        // Số ký tự tối đa lưu vào documents.content (sau khi chuẩn hóa)
        'content_max_chars' => 500_000,

        // Ít hơn số chữ cái (\p{L}) này thì coi như tài liệu không có văn bản (vd: PDF scan)
        'min_letters' => 20,

        // DOCX/PPTX: tổng dung lượng giải nén tối đa của các phần XML được đọc (chống zip bomb)
        'office_max_uncompressed_bytes' => 100 * 1024 * 1024,

        // DOCX/PPTX: số node XML tối đa được duyệt (chặn file khai báo sai kích thước)
        'office_max_xml_nodes' => 10_000_000,

        // DOCX/PPTX: số mục tối đa trong file ZIP
        'office_max_entries' => 10_000,

        // PPTX: số slide tối đa được đọc; vượt quá thì chỉ lấy phần đầu và đánh dấu bị cắt
        'pptx_max_slides' => 1_000,

        // PDF: kích thước tối đa một stream được giải nén (byte), chống decompression bomb
        'pdf_decode_memory_limit' => 32 * 1024 * 1024,

        // PDF: kiểm tra trước khi phân tích (đã duyệt). Vượt một trong hai → 422 pdf_too_complex.
        // Đo thực tế với memory_limit 256M: PDF thông thường 20 MB cần tối đa ~192 MB.
        'pdf_max_pages' => 5_000,
        // Tổng dữ liệu giải nén của các stream không phải ảnh (byte)
        'pdf_max_decoded_bytes' => 100 * 1024 * 1024,
        // Tổng số object (object thường + object trong /ObjStm) – mỗi object smalot tạo vài KB trong RAM
        'pdf_max_objects' => 50_000,

        // Tổng số phần tử cấu trúc của CẢ tệp (đã duyệt): mỗi phần tử mảng + mỗi cặp khóa–giá trị của từ
        // điển, kể cả lồng nhau và cả nội dung /ObjStm. smalot tạo một đối tượng PHP cho mỗi phần tử.
        'pdf_max_structure_elements' => 100_000,
        // Độ sâu lồng tối đa của mảng/từ điển
        'pdf_max_nesting_depth' => 64,
        // Độ dài tối đa của một token tên/số/từ khóa (smalot cắt tên ở 256 byte)
        'pdf_max_token_bytes' => 256,
        // Độ dài tối đa của một chuỗi "(...)" hoặc "<...>"
        'pdf_max_string_bytes' => 1024 * 1024,
        // Nội dung giải nén tối đa của một /ObjStm được phân tích cấu trúc (lớn hơn → từ chối)
        'pdf_max_object_stream_bytes' => 8 * 1024 * 1024,
        // Dung lượng content smalot phân tích cho MỘT trang trước khi getText(): Contents + mỗi lần gọi "Do"
        // tới Form XObject (kể cả lồng nhau, tính theo số lần gọi). Xem PdfPageContentMeter.
        // Đo thực tế: getText() dùng ~17 lần dung lượng này (8 MB → +138 MB, 24 MB → +420 MB). Với 4 MB, tổ hợp
        // xấu nhất các giới hạn khác cho phép đạt 238 MB/256M → 2 MB (đã duyệt).
        'pdf_max_page_content_bytes' => 2 * 1024 * 1024,
        // Ba giới hạn Form XObject dưới đây đã được duyệt (18/11/2026); không tự tăng để xử lý PDF bị từ chối.
        // LƯU Ý: cách đếm là BẢO THỦ (cận trên) nên có thể TỪ CHỐI NHẦM PDF hợp lệ, ví dụ: chữ "Do" đứng riêng
        // trong chuỗi văn bản bị tính như lệnh gọi XObject; tên XObject không ở dạng /[A-Za-z0-9]+ thì tính theo
        // XObject lớn nhất của bảng; Form gọi lặp được tính đủ mọi lần gọi.
        // Độ sâu lồng Form XObject tối đa (smalot không giới hạn và không chặn được vòng lặp giữa các Form)
        'pdf_max_form_xobject_depth' => 12,
        // Số nút khác nhau được duyệt tối đa cho một trang (stream Contents + mỗi XObject được gọi)
        'pdf_max_form_xobjects_per_page' => 1000,
        // Số lệnh "Do" tới XObject được phân tích (Form/XObject chung, hoặc không rõ tên) tối đa của một trang.
        // Đo: 10.000 lệnh gọi Form rỗng ≈ 0,45 giây; 50.000 ≈ 6,9 giây không ngắt được (trang 2 MB thường: 1,4–2,3 giây)
        'pdf_max_xobject_invocations_per_page' => 10000,

        // Thời gian tối đa của một lần trích xuất (giây). Phải nhỏ hơn state.extraction_processing_ttl
        // để khóa và trạng thái "processing" không hết hạn khi tiến trình vẫn đang chạy.
        'max_seconds' => 120,
    ],

    // Số ký tự tối đa trả về frontend khi xem nội dung trích xuất
    'display_max_chars' => 100_000,

    /*
    | Trạng thái xử lý tạm thời lưu trong Cache (không thêm cột database).
    | Kết quả bền vững nằm ở documents.content; Cache chỉ giữ "đang xử lý" và "thất bại".
    */
    'state' => [
        // Trạng thái "đang trích xuất" và khóa chống trích xuất song song (giây)
        'extraction_processing_ttl' => 180,
        // Thông tin lỗi lần trích xuất gần nhất (giây)
        'failed_ttl' => 86_400,
    ],

];
