/**
 * Menu sidebar (Layout A) – dùng chung cho sidebar desktop và drawer mobile.
 * Thứ tự và icon theo thiết kế Stitch "Tổng quan trợ lý học tập AI"; bổ sung "Môn học của tôi"
 * và "Khóa học" (vị trí theo Stitch "Danh mục khóa học"), "Khóa học của tôi" (S2, icon bookmark), "Chứng chỉ của tôi"
 * (P0.3-3C).
 */
export const appNavItems = [
  { name: 'dashboard', label: 'Tổng quan', icon: 'grid_view' },
  { name: 'courses', label: 'Khóa học', icon: 'school' },
  { name: 'my-courses', label: 'Khóa học của tôi', icon: 'bookmark' },
  // P0.3-3C – chưa có Stitch; đặt ngay sau "Khóa học của tôi" (cùng nhóm học tập)
  { name: 'certificates', label: 'Chứng chỉ của tôi', icon: 'workspace_premium' },
  { name: 'subjects', label: 'Môn học của tôi', icon: 'library_books' },
  { name: 'documents', label: 'Tài liệu & Tóm tắt AI', icon: 'menu_book' },
  { name: 'quizzes', label: 'Luyện tập Quiz AI', icon: 'psychology_alt' },
  { name: 'roadmap', label: 'Lộ trình cá nhân hóa', icon: 'alt_route' },
  { name: 'analytics', label: 'Thống kê & Mục tiêu', icon: 'insights' },
]

/**
 * Menu khu vực quản trị viên (cùng Layout A). Học liệu, quiz, điều kiện hoàn thành nằm trong trang chi tiết khóa học;
 * chứng chỉ được bổ sung ở P0.3.
 */
export const adminNavItems = [
  { name: 'admin-home', label: 'Tổng quan quản trị', icon: 'admin_panel_settings' },
  { name: 'admin-courses', label: 'Quản lý khóa học', icon: 'school' },
]

/** Menu trang công khai (Layout B) – trỏ tới các section của trang chủ. */
export const publicNavItems = [
  { label: 'Tính năng AI', to: { name: 'landing', hash: '#tinh-nang' } },
  { label: 'Cách hoạt động', to: { name: 'landing', hash: '#quy-trinh' } },
  { label: 'Về đề tài', to: { name: 'landing', hash: '#ve-de-tai' } },
]
