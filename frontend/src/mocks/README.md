# Dữ liệu mẫu (mock)

Thư mục chứa dữ liệu minh họa khi Laravel API chưa sẵn sàng.

Quy tắc bắt buộc:

- Mỗi file mock export dữ liệu kèm cờ `isMock: true`.
- Mọi khu vực giao diện hiển thị dữ liệu mock phải có component `MockDataBadge` (nhãn "Dữ liệu mẫu").
- Không dùng tên người thật, chỉ số kỹ thuật hoặc kết quả AI giả như thể là thật.
- Khi API thật hoạt động, thay mock bằng service trong `src/services/` và xóa mock tương ứng.
