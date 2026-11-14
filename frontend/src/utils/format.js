/** Định dạng dung lượng tệp: 1536 → "1,5 KB" */
export function formatFileSize(bytes) {
  if (!Number.isFinite(bytes) || bytes < 0) return '—'
  if (bytes < 1024) return `${bytes} B`
  const units = ['KB', 'MB', 'GB']
  let value = bytes / 1024
  let unitIndex = 0
  while (value >= 1024 && unitIndex < units.length - 1) {
    value /= 1024
    unitIndex++
  }
  return `${value.toLocaleString('vi-VN', { maximumFractionDigits: 1 })} ${units[unitIndex]}`
}

// Định dạng ngày và giờ tách riêng: ICU của mỗi trình duyệt có thể đặt giờ trước ngày cho vi-VN
const dateFormatter = new Intl.DateTimeFormat('vi-VN', {
  day: '2-digit',
  month: '2-digit',
  year: 'numeric',
})
const timeFormatter = new Intl.DateTimeFormat('vi-VN', { hour: '2-digit', minute: '2-digit' })

/** Định dạng thời điểm ISO 8601 theo múi giờ của trình duyệt: "12/11/2026 10:15" */
export function formatDateTime(isoString) {
  if (!isoString) return '—'
  const date = new Date(isoString)
  if (Number.isNaN(date.getTime())) return '—'
  return `${dateFormatter.format(date)} ${timeFormatter.format(date)}`
}
