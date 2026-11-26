/**
 * Nhãn hiển thị cho khu vực khóa học của sinh viên (giá trị khớp backend P0.2b-5, enum EnrollmentStatus).
 * `completed` chỉ được backend đặt từ P0.3; khi đó sinh viên vẫn vào học lại để ôn tập.
 */
export const ENROLLMENT_STATUS_LABELS = Object.freeze({
  in_progress: { label: 'Đã đăng ký', tone: 'success', icon: 'how_to_reg' },
  completed: { label: 'Đã hoàn thành', tone: 'info', icon: 'workspace_premium' },
})

export const NOT_ENROLLED_LABEL = Object.freeze({
  label: 'Chưa đăng ký',
  tone: 'neutral',
  icon: 'person_add',
})

/** Nhãn của một lượt đăng ký (null = chưa đăng ký); trạng thái lạ vẫn coi là đã đăng ký */
export function enrollmentLabel(enrollment) {
  if (!enrollment) return NOT_ENROLLED_LABEL
  return ENROLLMENT_STATUS_LABELS[enrollment.status] ?? ENROLLMENT_STATUS_LABELS.in_progress
}
