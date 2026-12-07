import { InvalidResponseError } from './apiError'
import http from './http'

/**
 * Thống kê tiến độ cá nhân (backend ANALYTICS-GOALS-A: auth:sanctum + role:student). Chỉ đọc; backend tính lại từ dữ
 * liệu thật của CHÍNH người gọi mỗi lần gọi. Không có dữ liệu giả, không lưu cache.
 *
 *   GET /student/analytics → 200 { data: Analytics }
 */
export const ANALYTICS_ENDPOINT = '/student/analytics'

const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value)
const isCount = (value) => Number.isInteger(value) && value >= 0
const isScore = (value) =>
  typeof value === 'number' && Number.isFinite(value) && value >= 0 && value <= 100
const isScoreOrNull = (value) => value === null || isScore(value)
const isPercentOrNull = (value) =>
  value === null || (Number.isInteger(value) && value >= 0 && value <= 100)
const isDateString = (value) => typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)

function requireCounts(source, keys) {
  if (!isObject(source) || !keys.every((key) => isCount(source[key])))
    throw new InvalidResponseError()
  return Object.fromEntries(keys.map((key) => [key, source[key]]))
}

function toNamedRef(raw) {
  if (!isObject(raw) || !Number.isInteger(raw.id)) return null
  return { id: raw.id, title: typeof raw.title === 'string' ? raw.title : '' }
}

function toHistoryItem(raw) {
  if (
    !isObject(raw) ||
    !Number.isInteger(raw.id) ||
    !isScore(raw.score) ||
    typeof raw.submitted_at !== 'string'
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    submittedAt: raw.submitted_at,
    score: raw.score,
    attemptType: raw.attempt_type === 'practice' ? 'practice' : 'official',
    quiz: toNamedRef(raw.quiz),
    course: toNamedRef(raw.course),
  }
}

function toActivityDay(raw) {
  if (!isObject(raw) || !isDateString(raw.date)) throw new InvalidResponseError()
  const counts = requireCounts(raw, ['quiz_attempts', 'materials_completed', 'study_seconds'])
  return {
    date: raw.date,
    quizAttempts: counts.quiz_attempts,
    materialsCompleted: counts.materials_completed,
    studySeconds: counts.study_seconds,
  }
}

function toCourseProgress(raw) {
  const course = toNamedRef(raw?.course)
  if (!course || !isPercentOrNull(raw.material_percent) || !isScoreOrNull(raw.best_score)) {
    throw new InvalidResponseError()
  }
  return {
    course,
    status: raw.status === 'completed' ? 'completed' : 'in_progress',
    materialPercent: raw.material_percent,
    materialsCompleted: isCount(raw.materials_completed) ? raw.materials_completed : 0,
    materialsTotal: isCount(raw.materials_total) ? raw.materials_total : 0,
    bestScore: raw.best_score,
    officialAttempts: isCount(raw.official_attempts) ? raw.official_attempts : 0,
  }
}

/**
 * @returns {Promise<object>} thống kê đã chuẩn hóa (camelCase); dữ liệu sai định dạng → InvalidResponseError
 */
export async function getMyAnalytics() {
  const { data: body } = await http.get(ANALYTICS_ENDPOINT)
  const data = body?.data
  if (!isObject(data) || !isObject(data.quizzes) || !isObject(data.study_time))
    throw new InvalidResponseError()
  if (
    !Array.isArray(data.score_history) ||
    !Array.isArray(data.activity) ||
    !Array.isArray(data.course_progress)
  ) {
    throw new InvalidResponseError()
  }
  const quizzes = requireCounts(data.quizzes, [
    'attempts',
    'official_attempts',
    'practice_attempts',
  ])
  if (!isScoreOrNull(data.quizzes.average_score) || !isScoreOrNull(data.quizzes.best_score)) {
    throw new InvalidResponseError()
  }
  const studyTime = requireCounts(data.study_time, [
    'quiz_seconds',
    'video_seconds',
    'total_seconds',
  ])

  return {
    courses: requireCounts(data.courses, ['enrolled', 'in_progress', 'completed']),
    materials: requireCounts(data.materials, ['completed', 'total']),
    quizzes: {
      attempts: quizzes.attempts,
      officialAttempts: quizzes.official_attempts,
      practiceAttempts: quizzes.practice_attempts,
      averageScore: data.quizzes.average_score,
      bestScore: data.quizzes.best_score,
    },
    certificates: requireCounts(data.certificates, ['issued']),
    studyTime: {
      quizSeconds: studyTime.quiz_seconds,
      videoSeconds: studyTime.video_seconds,
      totalSeconds: studyTime.total_seconds,
    },
    scoreHistory: data.score_history.map(toHistoryItem),
    activity: data.activity.map(toActivityDay),
    courseProgress: data.course_progress.map(toCourseProgress),
    goals: requireCounts(data.goals, ['in_progress', 'done', 'cancelled', 'overdue']),
  }
}
