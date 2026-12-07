import { localDateString } from '@/components/features/analytics/analyticsFormat'

/**
 * Tiện ích hiển thị cho trang Lộ trình cá nhân hóa (ROADMAP-B). Tuần của lộ trình tính từ ngày tạo theo giờ Việt Nam:
 * ngày tạo thuộc tuần 1, mỗi 7 ngày sau đó sang tuần kế tiếp.
 */
const TIME_ZONE = 'Asia/Ho_Chi_Minh'

export const LEVEL_OPTIONS = Object.freeze([
  { value: 'beginner', label: 'Mới bắt đầu' },
  { value: 'intermediate', label: 'Đã có kiến thức cơ bản' },
  { value: 'advanced', label: 'Muốn nâng cao' },
])

export const TASK_TYPE_CONFIG = Object.freeze({
  study: { label: 'Học bài', icon: 'menu_book' },
  practice: { label: 'Bài tập bổ sung', icon: 'edit_note' },
  review: { label: 'Ôn tập', icon: 'history_edu' },
  quiz: { label: 'Làm quiz', icon: 'quiz' },
  project: { label: 'Thực hành tổng hợp', icon: 'construction' },
})

export function levelLabel(value) {
  return LEVEL_OPTIONS.find((option) => option.value === value)?.label ?? value
}

/** ISO-8601 → 'YYYY-MM-DD' theo giờ Việt Nam */
export function vnDateOf(iso) {
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return null
  return new Intl.DateTimeFormat('en-CA', {
    timeZone: TIME_ZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(date)
}

function dayNumber(value) {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value ?? '')
  return match
    ? Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])) / 86_400_000
    : null
}

/** Tuần hiện tại của lộ trình (1 = tuần tạo lộ trình); null nếu không xác định */
export function currentPlanWeek(createdAt, today = localDateString()) {
  const start = dayNumber(vnDateOf(createdAt))
  const now = dayNumber(today)
  if (start === null || now === null) return null
  return Math.max(1, Math.floor((now - start) / 7) + 1)
}

/** 'done' | 'current' | 'upcoming' | 'past' (đã qua tuần nhưng còn nhiệm vụ) */
export function stageState(stage, week) {
  const total = stage.tasks.length
  const done = stage.tasks.filter((task) => task.done).length
  if (total > 0 && done === total) return 'done'
  if (week === null) return 'upcoming'
  if (week > stage.weekEnd) return 'past'
  if (week >= stage.weekStart) return 'current'
  return 'upcoming'
}

/** 90 → '1 giờ 30 phút'; 45 → '45 phút' */
export function formatMinutes(minutes) {
  const value = Math.max(0, Math.round(Number(minutes) || 0))
  const hours = Math.floor(value / 60)
  const rest = value % 60
  if (hours === 0) return `${rest} phút`
  return rest === 0 ? `${hours} giờ` : `${hours} giờ ${rest} phút`
}

export function weekRange(stage) {
  return stage.weekStart === stage.weekEnd
    ? `Tuần ${stage.weekStart}`
    : `Tuần ${stage.weekStart} – Tuần ${stage.weekEnd}`
}

/** Liên kết tới học liệu / quiz thật mà nhiệm vụ tham chiếu (route sinh viên sẵn có) */
export function taskRoute(ref) {
  if (!ref) return null
  if (ref.kind === 'material') {
    return { name: 'course-material', params: { id: ref.courseId, documentId: ref.id } }
  }
  return { name: 'course-quiz', params: { id: ref.courseId, quizId: ref.id } }
}
