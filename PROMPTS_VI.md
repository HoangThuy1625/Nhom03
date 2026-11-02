
# Prompt mẫu sử dụng với Claude Code

## Prompt 1 — Khảo sát trước khi code
Đọc `.claude/CLAUDE.md` và các Skills liên quan. Hãy khảo sát repository hiện tại và thư mục thiết kế Stitch tôi cung cấp. Tìm `package.json`, cấu trúc frontend/backend, các file `code.html`, `screen.png`, `DESIGN.md`. Chưa sửa code ở bước này. Hãy báo cáo: công nghệ đang dùng, cách chạy hiện tại, danh sách màn hình Stitch, route/component dự kiến, phần nào đã có/chưa có và kế hoạch triển khai theo thứ tự phụ thuộc. Không đoán nếu chưa kiểm chứng.

## Prompt 2 — Chuyển thiết kế thành Vue
Dùng Skills `stitch-design-audit`, `stitch-to-vue`, `vue-frontend`, `design-system`. Đọc thiết kế Stitch và triển khai theo từng trang trong repository hiện có. Giữ đúng giao diện gốc, responsive, không xóa code hiện có. Sau mỗi phần, chạy build/lint phù hợp và báo file đã sửa cùng kết quả kiểm tra. Nếu gặp quyết định kiến trúc lớn, hãy trình bày phương án trước khi áp dụng.

## Prompt 3 — Làm layout dùng chung
Hãy triển khai design tokens và layout dùng chung theo `DESIGN.md` và các ảnh `screen.png`. Xây dựng header/sidebar/content container và các component tái sử dụng thực sự cần thiết. Chưa kết nối backend, dùng dữ liệu mẫu có nhãn rõ. Kiểm tra desktop và mobile, không thay đổi phong cách Stitch.

## Prompt 4 — Làm từng chức năng
Triển khai chức năng [TÊN CHỨC NĂNG] theo vertical slice: UI Vue → endpoint Laravel → validation → database → xử lý lỗi → test. Khảo sát code hiện có trước khi sửa. Không giả lập API thành công. Kiểm tra quyền sở hữu dữ liệu của sinh viên. Báo cáo các file đã thay đổi, lệnh đã chạy, kết quả và phần còn thiếu.

## Prompt 5 — Kết nối AI an toàn
Dùng Skill `ai-learning-features`. Kiểm tra cấu trúc backend và SDK OpenAI hiện có. Xây dựng xử lý AI từ Laravel, giữ API key trong biến môi trường backend. Validate đầu ra, xử lý timeout/rate limit/lỗi nhà cung cấp và ghi rõ nội dung AI tạo. Không gọi OpenAI trực tiếp từ Vue bằng secret. Viết test cho đầu ra không hợp lệ nếu khả thi.

## Prompt 6 — Kiểm tra trước demo
Dùng Skills `testing-debugging` và `code-review`. Kiểm tra build frontend, route, form, responsive, console/network, API, quyền truy cập, upload, quiz, điểm, mục tiêu, lộ trình và chatbot. Không tuyên bố test pass nếu chưa chạy. Liệt kê lỗi theo mức độ ưu tiên và sửa lỗi có thể tái hiện mà không phá hỏng chức năng hiện có.
