import { InvalidResponseError } from './apiError'
import { ensureCsrf } from './csrf'
import http from './http'
import {
  QUIZ_MAX_QUESTIONS,
  QUIZ_MAX_TIME_SPENT_SECONDS,
  QUIZ_MIN_QUESTIONS,
  toQuizAttempt,
  toQuizSubmissionResult,
} from './studentQuizService'

/**
 * Quiz cá nhân do AI tạo (backend QUIZ-CÁ-NHÂN C2: auth:sanctum + role:student; quiz của người khác → 404).
 *
 *   GET    /student/personal-quizzes                         → 200 { data: PersonalQuiz[], meta }
 *   GET    /student/personal-quizzes/sources                 → 200 { data: Source[] }
 *   POST   /student/personal-quizzes { document_id, course_id?, question_count } → 201 { data: PersonalQuiz }
 *   GET    /student/personal-quizzes/{id}                    → 200 { data: PersonalQuiz + questions } (không đáp án)
 *   DELETE /student/personal-quizzes/{id}                    → 204 (xóa mềm, giữ lịch sử)
 *   POST   /student/personal-quizzes/{id}/submissions        → 201 mới | 200 replay { data: SubmissionResult }
 *   GET    /student/personal-quizzes/{id}/submissions        → 200 { data: SubmissionSummary[] }
 *   GET    /student/personal-quizzes/{id}/submissions/{sid}  → 200 { data: SubmissionResult }
 *
 * Lỗi tạo: 422 (nguồn không hợp lệ / đủ số quiz), 409 (đang tạo), 429 (hết lượt hôm nay hoặc gửi quá nhanh),
 * 503 ai_not_configured / ai_provider_busy, 504 ai_timeout, 502 ai_provider_error / ai_invalid_output.
 * Bài làm luôn là lượt luyện tập (practice) – không ảnh hưởng tiến độ, điểm hay chứng chỉ khóa học.
 */
export const PERSONAL_QUIZZES_ENDPOINT = '/student/personal-quizzes'

/** AI có thể mất vài chục giây (backend timeout tối đa 90 giây) – vượt timeout chung 30 giây của http.js */
export const PERSONAL_QUIZ_GENERATION_TIMEOUT_MS = 120 * 1000

export const PERSONAL_QUIZ_LIMITS = Object.freeze({
  minQuestions: QUIZ_MIN_QUESTIONS,
  maxQuestions: QUIZ_MAX_QUESTIONS,
  defaultQuestions: 10,
})

/** Tên field API → field giao diện (dùng cho normalizeCourseApiError) */
export const PERSONAL_QUIZ_FIELD_MAP = Object.freeze({
  document_id: 'source',
  course_id: 'source',
  question_count: 'questionCount',
})

const isPositiveInt = (value) => Number.isInteger(value) && value > 0
const isNonNegativeInt = (value) => Number.isInteger(value) && value >= 0
const isFilledString = (value) => typeof value === 'string' && value.trim() !== ''
const isDateString = (value) => isFilledString(value) && !Number.isNaN(Date.parse(value))

function path(...parts) {
  return [PERSONAL_QUIZZES_ENDPOINT, ...parts.map((part) => encodeURIComponent(part))].join('/')
}

/** Điểm 0–100: số hoặc chuỗi decimal(5,2) của Laravel; null được phép khi allowNull */
function toScore(value, { allowNull = false } = {}) {
  if (value === null && allowNull) return null
  const ok =
    (typeof value === 'string' && /^\d{1,3}(\.\d{1,2})?$/.test(value)) ||
    (typeof value === 'number' && Number.isFinite(value))
  const score = ok ? Number(value) : NaN
  if (!(score >= 0 && score <= 100)) throw new InvalidResponseError()
  return score
}

function toStats(raw) {
  if (!raw || typeof raw !== 'object' || !isNonNegativeInt(raw.attempts)) {
    throw new InvalidResponseError()
  }
  return {
    attempts: raw.attempts,
    bestScore: toScore(raw.best_score, { allowNull: true }),
    lastScore: toScore(raw.last_score, { allowNull: true }),
    lastSubmittedAt: isDateString(raw.last_submitted_at) ? raw.last_submitted_at : null,
  }
}

/** PersonalQuizResource (không có questions) */
export function toPersonalQuiz(raw) {
  if (
    !raw ||
    !isPositiveInt(raw.id) ||
    !isFilledString(raw.title) ||
    !Number.isInteger(raw.question_count) ||
    raw.question_count < QUIZ_MIN_QUESTIONS ||
    raw.question_count > QUIZ_MAX_QUESTIONS ||
    !raw.source ||
    typeof raw.source !== 'object'
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    title: raw.title,
    questionCount: raw.question_count,
    source: {
      documentId: isPositiveInt(raw.source.document_id) ? raw.source.document_id : null,
      title: typeof raw.source.title === 'string' ? raw.source.title : '',
      available: raw.source.available === true,
    },
    aiModel: typeof raw.ai_model === 'string' ? raw.ai_model : null,
    createdAt: isDateString(raw.created_at) ? raw.created_at : null,
    stats: toStats(raw.stats),
  }
}

function toSource(raw) {
  if (
    !raw ||
    !isPositiveInt(raw.document_id) ||
    !['personal', 'course'].includes(raw.kind) ||
    typeof raw.title !== 'string'
  ) {
    throw new InvalidResponseError()
  }
  const course =
    raw.kind === 'course'
      ? isPositiveInt(raw.course?.id)
        ? { id: raw.course.id, title: typeof raw.course.title === 'string' ? raw.course.title : '' }
        : null
      : null
  if (raw.kind === 'course' && !course) throw new InvalidResponseError()
  return { documentId: raw.document_id, title: raw.title, kind: raw.kind, course }
}

function toHistoryItem(raw) {
  if (
    !raw ||
    !isPositiveInt(raw.id) ||
    !Number.isInteger(raw.question_count) ||
    !isNonNegativeInt(raw.correct_count) ||
    raw.correct_count > raw.question_count ||
    !isNonNegativeInt(raw.time_spent_seconds) ||
    raw.time_spent_seconds > QUIZ_MAX_TIME_SPENT_SECONDS ||
    !isDateString(raw.submitted_at)
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    score: toScore(raw.score),
    correctCount: raw.correct_count,
    questionCount: raw.question_count,
    timeSpentSeconds: raw.time_spent_seconds,
    submittedAt: raw.submitted_at,
  }
}

export async function listPersonalQuizzes() {
  const { data: body } = await http.get(PERSONAL_QUIZZES_ENDPOINT)
  if (!Array.isArray(body?.data) || !body.meta || typeof body.meta !== 'object') {
    throw new InvalidResponseError()
  }
  return {
    items: body.data.map(toPersonalQuiz),
    maxQuizzes: isPositiveInt(body.meta.max_quizzes) ? body.meta.max_quizzes : null,
    dailyLimit: isPositiveInt(body.meta.daily_limit) ? body.meta.daily_limit : null,
    remainingGenerations: isNonNegativeInt(body.meta.remaining_generations)
      ? body.meta.remaining_generations
      : null,
  }
}

export async function listPersonalQuizSources() {
  const { data: body } = await http.get(path('sources'))
  if (!Array.isArray(body?.data)) throw new InvalidResponseError()
  return body.data.map(toSource)
}

/**
 * @param {{ documentId: number, courseId: number|null, questionCount: number }} input
 */
export async function generatePersonalQuiz(input) {
  await ensureCsrf()
  const payload = { document_id: input.documentId, question_count: input.questionCount }
  if (input.courseId != null) payload.course_id = input.courseId
  const { data: body } = await http.post(PERSONAL_QUIZZES_ENDPOINT, payload, {
    timeout: PERSONAL_QUIZ_GENERATION_TIMEOUT_MS,
  })
  return toPersonalQuiz(body?.data)
}

/** Đề để làm bài (không có đáp án) kèm thông tin quiz cá nhân */
export async function getPersonalQuiz(id) {
  const { data: body } = await http.get(path(id))
  const quiz = toPersonalQuiz(body?.data)
  const attempt = toQuizAttempt(body?.data)
  if (String(quiz.id) !== String(id)) throw new InvalidResponseError()
  return { ...quiz, questions: attempt.questions }
}

export async function deletePersonalQuiz(id) {
  await ensureCsrf()
  await http.delete(path(id))
}

/**
 * Nộp bài với payload ĐÃ ĐÓNG BĂNG (buildSubmissionPayload của studentQuizService). Không tự thử lại.
 *
 * @returns {Promise<{ result: object, created: boolean }>}
 */
export async function submitPersonalQuiz(quizId, payload) {
  await ensureCsrf()
  const response = await http.post(path(quizId, 'submissions'), payload)
  if (response.status !== 201 && response.status !== 200) throw new InvalidResponseError()
  const result = toQuizSubmissionResult(response.data?.data, { withCourse: false })
  if (
    String(result.quizId) !== String(quizId) ||
    result.questionCount !== payload.answers.length ||
    !payload.answers.every((sent) =>
      result.answers.some((answer) => answer.questionId === sent.question_id),
    )
  ) {
    throw new InvalidResponseError()
  }
  return { result, created: response.status === 201 }
}

export async function listPersonalQuizSubmissions(quizId) {
  const { data: body } = await http.get(path(quizId, 'submissions'))
  if (!Array.isArray(body?.data)) throw new InvalidResponseError()
  return body.data.map(toHistoryItem)
}

export async function getPersonalQuizSubmission(quizId, submissionId) {
  const { data: body } = await http.get(path(quizId, 'submissions', submissionId))
  const result = toQuizSubmissionResult(body?.data, { withCourse: false })
  if (String(result.quizId) !== String(quizId) || String(result.id) !== String(submissionId)) {
    throw new InvalidResponseError()
  }
  return result
}
