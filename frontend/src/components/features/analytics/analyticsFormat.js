/**
 * Định dạng hiển thị dùng chung cho trang Thống kê & Mục tiêu. Ngày nhận dạng 'YYYY-MM-DD' (đã quy về giờ Việt Nam ở
 * backend) hoặc ISO-8601 (thời điểm UTC → hiển thị theo giờ Việt Nam).
 */
const TIME_ZONE = 'Asia/Ho_Chi_Minh'
const WEEKDAYS = ['CN', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7']

/** 0 → "0 phút"; 3900 → "1 giờ 5 phút" */
export function formatDuration(seconds) {
  const totalMinutes = Math.floor((Number(seconds) || 0) / 60)
  const hours = Math.floor(totalMinutes / 60)
  const minutes = totalMinutes % 60
  if (hours === 0) return `${minutes} phút`
  return minutes === 0 ? `${hours} giờ` : `${hours} giờ ${minutes} phút`
}

/** 'YYYY-MM-DD' → 'DD/MM/YYYY' */
export function formatDate(value) {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value ?? '')
  return match ? `${match[3]}/${match[2]}/${match[1]}` : ''
}

/** 'YYYY-MM-DD' → { weekday: 'T2', short: '01/12' } (ngày lịch, không phụ thuộc múi giờ máy) */
export function dayLabel(value) {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value ?? '')
  if (!match) return { weekday: '', short: '' }
  const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])))
  return { weekday: WEEKDAYS[date.getUTCDay()], short: `${match[3]}/${match[2]}` }
}

/** ISO-8601 → 'HH:mm DD/MM/YYYY' theo giờ Việt Nam */
export function formatDateTime(iso) {
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return ''
  return new Intl.DateTimeFormat('vi-VN', {
    timeZone: TIME_ZONE,
    hour: '2-digit',
    minute: '2-digit',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
  }).format(date)
}

/** 72.5 → '72,5'; 100 → '100' */
export function formatScore(score) {
  if (score === null || score === undefined) return '—'
  return new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 2 }).format(score)
}

/** Ngày hôm nay theo giờ Việt Nam, dạng 'YYYY-MM-DD' (offset ngày tùy chọn) */
export function localDateString(offsetDays = 0) {
  const now = new Date(Date.now() + offsetDays * 86_400_000)
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: TIME_ZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(now)
  return parts
}
