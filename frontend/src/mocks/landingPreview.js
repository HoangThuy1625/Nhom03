/**
 * DỮ LIỆU MẪU – chỉ dùng để minh họa khung "AI Co-Pilot" ở phần hero trang chủ.
 * Không phải kết quả AI thật; giao diện luôn hiển thị kèm MockDataBadge.
 */
export const landingPreview = {
  isMock: true,
  document: {
    fileName: 'Bai_giang_Co_so_du_lieu_Chuong_3.pdf',
    pageCount: 12,
    excerpt: 'Nội dung: chuẩn hóa dữ liệu, phụ thuộc hàm và các dạng chuẩn 1NF – 3NF...',
  },
  summaryPoints: [
    'Chuẩn hóa giúp loại bỏ dư thừa và bất thường khi cập nhật dữ liệu.',
    'Dạng chuẩn 3NF không cho phép phụ thuộc bắc cầu vào khóa chính.',
    'Khóa ngoại đảm bảo toàn vẹn tham chiếu giữa các bảng.',
  ],
  quiz: {
    question: 'Dạng chuẩn nào yêu cầu loại bỏ phụ thuộc bắc cầu vào khóa chính?',
    options: [
      { label: 'A. 3NF', isCorrect: true },
      { label: 'B. 1NF', isCorrect: false },
    ],
    explanation:
      'Giải thích: 3NF yêu cầu thuộc tính không khóa phụ thuộc trực tiếp vào khóa (trang 7).',
  },
}
