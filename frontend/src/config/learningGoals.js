/**
 * Lựa chọn "Mục tiêu học tập trọng tâm" khi đăng ký (thiết kế Stitch "Đăng ký tài khoản học viên").
 * Đây là danh mục cấu hình của form, không phải dữ liệu người dùng. Mỗi mục gắn với một chức năng
 * trong phạm vi đồ án; giá trị `value` được gửi lên backend trong `learning_goals`.
 */
export const LEARNING_GOAL_OPTIONS = [
  { value: 'exam_preparation', label: 'Ôn thi & luyện đề trắc nghiệm' },
  { value: 'document_summary', label: 'Tóm tắt giáo trình PDF / Slide' },
  { value: 'knowledge_gaps', label: 'Củng cố phần kiến thức còn yếu' },
  { value: 'study_plan', label: 'Lập kế hoạch học đều đặn' },
]
