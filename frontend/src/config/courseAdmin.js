/**
 * Nhãn hiển thị cho khu vực quản trị khóa học (giá trị khớp backend P0.2b).
 */
export const COURSE_STATUS_LABELS = Object.freeze({
  draft: { label: 'Bản nháp', tone: 'neutral', icon: 'edit_note' },
  published: { label: 'Đã công bố', tone: 'success', icon: 'public' },
})

export const COURSE_STATUS_FILTERS = [
  { value: '', label: 'Tất cả' },
  { value: 'draft', label: 'Bản nháp' },
  { value: 'published', label: 'Đã công bố' },
]

export const QUIZ_REVIEW_LABELS = Object.freeze({
  pending: { label: 'Chờ duyệt', tone: 'warning' },
  approved: { label: 'Đã duyệt', tone: 'success' },
  rejected: { label: 'Bị từ chối', tone: 'danger' },
})

/** Trạng thái tài liệu nguồn của quiz (AdminCourseQuizResource.source.status) */
export const QUIZ_SOURCE_LABELS = Object.freeze({
  active: { label: 'Học liệu đang dùng', tone: 'success' },
  retired: { label: 'Học liệu đã ngừng sử dụng', tone: 'warning' },
  not_in_course: { label: 'Không thuộc khóa học', tone: 'danger' },
  unavailable: { label: 'Không khả dụng', tone: 'danger' },
})

export const EXTRACTION_STATUS_LABELS = Object.freeze({
  not_started: { label: 'Chưa trích xuất', tone: 'neutral' },
  processing: { label: 'Đang trích xuất', tone: 'info' },
  completed: { label: 'Đã trích xuất', tone: 'success' },
  empty: { label: 'Không có văn bản', tone: 'warning' },
  failed: { label: 'Trích xuất lỗi', tone: 'danger' },
})

/** Giới hạn lý do (gỡ công bố, ngừng sử dụng học liệu) – khớp backend max:1000 */
export const REASON_MAX_LENGTH = 1000
