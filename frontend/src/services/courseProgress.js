/**
 * Tiến độ học liệu của một lượt đăng ký (backend P2-3: EnrollmentProgressCalculator – công thức C1, mốc
 * progress_scope_link_id). Frontend CHỈ hiển thị số backend trả về, không tự tính lại tỷ lệ.
 *
 *   { completed_count: int, total_count: int, percent: int 0–100 | null }   (percent null khi total_count = 0)
 *
 * @returns {{ completedCount: number, totalCount: number, percent: number|null } | null}
 *   null khi phản hồi không kèm khối progress hoặc dữ liệu không hợp lệ (giao diện ẩn thanh tiến độ, không đoán số).
 */
export function toProgress(raw) {
  if (!raw || typeof raw !== 'object') return null
  const completedCount = raw.completed_count
  const totalCount = raw.total_count
  const percent = raw.percent
  const isCount = (value) => Number.isInteger(value) && value >= 0
  if (!isCount(completedCount) || !isCount(totalCount) || completedCount > totalCount) return null
  if (percent !== null && !(Number.isInteger(percent) && percent >= 0 && percent <= 100))
    return null
  if ((totalCount === 0) !== (percent === null)) return null
  return { completedCount, totalCount, percent }
}
