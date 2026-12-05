import { InvalidResponseError } from './apiError'
import http from './http'

/**
 * Cảnh báo học tập của sinh viên (backend LEARNING-ALERTS-2: auth:sanctum + role:student). Chỉ đọc; backend tính lại
 * theo dữ liệu hiện tại mỗi lần gọi, chỉ dữ liệu của CHÍNH người gọi, đã sắp xếp (mức độ → loại) và giới hạn 20 mục.
 *
 *   GET /student/learning-alerts → 200 { data: Alert[] }
 *
 * Alert: { type, severity: high|medium, course: { id, title }, message, data, action }
 *   action: { type: 'open_course', course_id } | { type: 'open_quiz', course_id, quiz_id } | null
 *
 * Giữ nguyên thứ tự backend. Không lưu cache/storage, không tạo dữ liệu giả.
 */
export const LEARNING_ALERTS_ENDPOINT = '/student/learning-alerts'

export const LEARNING_ALERT_TYPES = Object.freeze([
  'repeated_fail',
  'low_score',
  'required_quiz_missing',
  'materials_incomplete',
])
export const LEARNING_ALERT_SEVERITIES = Object.freeze(['high', 'medium'])

const isPositiveInteger = (value) => Number.isInteger(value) && value > 0
const isText = (value) => typeof value === 'string' && value.trim() !== ''

/**
 * Hành động hợp lệ chỉ khi khớp đúng khóa học của cảnh báo. Mọi trường hợp khác (loại lạ, thiếu/ sai id, khác khóa
 * học) → null: giao diện không hiển thị liên kết thay vì đoán đích đến.
 */
function toAction(raw, courseId) {
  if (!raw || typeof raw !== 'object' || raw.course_id !== courseId) return null
  if (raw.type === 'open_course') return { type: 'open_course', courseId }
  if (raw.type === 'open_quiz' && isPositiveInteger(raw.quiz_id)) {
    return { type: 'open_quiz', courseId, quizId: raw.quiz_id }
  }
  return null
}

function toAlert(raw) {
  if (
    !raw ||
    typeof raw !== 'object' ||
    !isText(raw.type) ||
    !isText(raw.message) ||
    !raw.course ||
    !isPositiveInteger(raw.course.id) ||
    typeof raw.course.title !== 'string'
  ) {
    throw new InvalidResponseError()
  }
  return {
    // Loại/mức độ lạ vẫn hiển thị (tiêu đề chung, mức "medium") – không bỏ sót cảnh báo backend gửi
    type: raw.type,
    severity: LEARNING_ALERT_SEVERITIES.includes(raw.severity) ? raw.severity : 'medium',
    course: { id: raw.course.id, title: raw.course.title },
    message: raw.message,
    action: toAction(raw.action, raw.course.id),
  }
}

/** @returns {Promise<Array<{ type: string, severity: 'high'|'medium', course: { id: number, title: string }, message: string, action: object|null }>>} */
export async function listMyLearningAlerts() {
  const { data: body } = await http.get(LEARNING_ALERTS_ENDPOINT)
  if (!Array.isArray(body?.data)) throw new InvalidResponseError()
  return body.data.map(toAlert)
}
