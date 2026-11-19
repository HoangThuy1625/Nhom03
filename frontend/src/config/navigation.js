/**
 * Menu sidebar (Layout A) – dùng chung cho sidebar desktop và drawer mobile.
 * Thứ tự và icon theo thiết kế Stitch "Tổng quan trợ lý học tập AI"; bổ sung "Môn học của tôi".
 */
export const appNavItems = [
  { name: 'dashboard', label: 'Tổng quan', icon: 'grid_view' },
  { name: 'subjects', label: 'Môn học của tôi', icon: 'library_books' },
  { name: 'documents', label: 'Tài liệu & Tóm tắt AI', icon: 'menu_book' },
  { name: 'quizzes', label: 'Luyện tập Quiz AI', icon: 'psychology_alt' },
  { name: 'roadmap', label: 'Lộ trình cá nhân hóa', icon: 'alt_route' },
  { name: 'analytics', label: 'Thống kê & Mục tiêu', icon: 'insights' },
]

/**
 * Menu khu vực quản trị viên (cùng Layout A). Các mục quản lý khóa học, học liệu, quiz và chứng chỉ
 * được bổ sung khi chức năng tương ứng được triển khai (P0.2 trở đi).
 */
export const adminNavItems = [
  { name: 'admin-home', label: 'Tổng quan quản trị', icon: 'admin_panel_settings' },
]

/** Menu trang công khai (Layout B) – trỏ tới các section của trang chủ. */
export const publicNavItems = [
  { label: 'Tính năng AI', to: { name: 'landing', hash: '#tinh-nang' } },
  { label: 'Cách hoạt động', to: { name: 'landing', hash: '#quy-trinh' } },
  { label: 'Về đề tài', to: { name: 'landing', hash: '#ve-de-tai' } },
]
