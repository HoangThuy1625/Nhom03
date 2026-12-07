/** Điểm 0–100 theo định dạng vi-VN, tối đa 2 chữ số thập phân; null → "—" */
export function formatScore(score) {
  if (score === null || score === undefined) return '—'
  return Number(score).toLocaleString('vi-VN', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
  })
}

/** Số giây → "1 giờ 2 phút 3 giây" (bỏ phần bằng 0; luôn có ít nhất một phần) */
export function formatDuration(totalSeconds) {
  const hours = Math.floor(totalSeconds / 3600)
  const minutes = Math.floor((totalSeconds % 3600) / 60)
  const seconds = totalSeconds % 60
  const parts = []
  if (hours) parts.push(`${hours} giờ`)
  if (minutes) parts.push(`${minutes} phút`)
  if (seconds || parts.length === 0) parts.push(`${seconds} giây`)
  return parts.join(' ')
}

/** Đồng hồ đã làm: "mm:ss" (hoặc "h:mm:ss" khi quá 1 giờ) */
export function formatClock(totalSeconds) {
  const safe = Math.max(0, Math.floor(totalSeconds))
  const hours = Math.floor(safe / 3600)
  const minutes = String(Math.floor((safe % 3600) / 60)).padStart(2, '0')
  const seconds = String(safe % 60).padStart(2, '0')
  return hours ? `${hours}:${minutes}:${seconds}` : `${minutes}:${seconds}`
}
