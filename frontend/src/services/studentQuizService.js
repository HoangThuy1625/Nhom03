import { InvalidResponseError } from './apiError'
import { ensureCsrf } from './csrf'
import http from './http'

/**
 * Làm quiz khóa học của sinh viên (backend P0.3-1: auth:sanctum + role:student; StudentQuizController +
 * QuizAttemptResolver, StudentQuizSubmissionController + QuizSubmissionService).
 *
 *   GET  /student/courses/{c}/quizzes/{q} → 200 { data: QuizAttempt } (StudentQuizAttemptResource)
 *        | 404 (khóa học không xem được / chưa đăng ký / quiz không liên kết, chưa duyệt, không đủ 5–20 câu hợp lệ)
 *   POST /student/courses/{c}/quizzes/{q}/submissions (throttle 30/phút)
 *        body { client_attempt_token: uuid, time_spent_seconds: 0–86400, answers: [{ question_id, selected_answer }] }
 *        → 201 bài mới | 200 replay (cùng token + cùng khóa học, quiz, thời gian, câu trả lời) { data: SubmissionResult }
 *        | 409 submission_token_conflict | 422 | 404 | 429 | 503 submission_busy (Retry-After: 2) | 401/419
 *
 * Replay so sánh cả time_spent_seconds → gửi lại PHẢI dùng đúng payload đã đóng băng ở lần bấm nộp đầu tiên.
 * Đề bài KHÔNG có đáp án đúng hay giải thích (backend không trả); mapper chỉ lấy các trường đã liệt kê, nên trường lạ
 * không thể lọt tới giao diện. Phản hồi sai cấu trúc → InvalidResponseError (không hiển thị đề thiếu/sai).
 */
const STUDENT_COURSES_ENDPOINT = '/student/courses'

/** Khớp QuizAttemptResolver::MIN_QUESTIONS / MAX_QUESTIONS */
export const QUIZ_MIN_QUESTIONS = 5
export const QUIZ_MAX_QUESTIONS = 20

/** Thứ tự lựa chọn bắt buộc của mỗi câu hỏi (khóa A–D theo đúng thứ tự) */
export const QUIZ_CHOICE_KEYS = Object.freeze(['A', 'B', 'C', 'D'])

function quizPath(courseId, quizId, suffix = '') {
  return `${STUDENT_COURSES_ENDPOINT}/${encodeURIComponent(courseId)}/quizzes/${encodeURIComponent(quizId)}${suffix}`
}

const isPositiveInteger = (value) => Number.isInteger(value) && value > 0
const isFilledString = (value) => typeof value === 'string' && value.trim() !== ''

function toChoice(raw, index) {
  if (!raw || raw.key !== QUIZ_CHOICE_KEYS[index] || !isFilledString(raw.text)) {
    throw new InvalidResponseError()
  }
  return { key: raw.key, text: raw.text }
}

function toQuestion(raw, index) {
  if (
    !raw ||
    !isPositiveInteger(raw.id) ||
    raw.position !== index + 1 ||
    !isFilledString(raw.content) ||
    !Array.isArray(raw.choices) ||
    raw.choices.length !== QUIZ_CHOICE_KEYS.length
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    position: raw.position,
    content: raw.content,
    choices: raw.choices.map(toChoice),
  }
}

/** StudentQuizAttemptResource – đề bài để làm (không đáp án, không giải thích) */
export function toQuizAttempt(raw) {
  if (
    !raw ||
    !isPositiveInteger(raw.id) ||
    !isFilledString(raw.title) ||
    !Number.isInteger(raw.question_count) ||
    raw.question_count < QUIZ_MIN_QUESTIONS ||
    raw.question_count > QUIZ_MAX_QUESTIONS ||
    !Array.isArray(raw.questions) ||
    raw.questions.length !== raw.question_count
  ) {
    throw new InvalidResponseError()
  }
  const questions = raw.questions.map(toQuestion)
  if (new Set(questions.map((question) => question.id)).size !== questions.length) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    title: raw.title,
    questionCount: raw.question_count,
    isRequired: raw.is_required === true,
    questions,
  }
}

export async function getQuizAttempt(courseId, quizId) {
  const { data: body } = await http.get(quizPath(courseId, quizId))
  const attempt = toQuizAttempt(body?.data)
  if (String(attempt.id) !== String(quizId)) throw new InvalidResponseError()
  return attempt
}

/** Khớp SubmitQuizRequest::MAX_TIME_SPENT_SECONDS */
export const QUIZ_MAX_TIME_SPENT_SECONDS = 86400

export const ATTEMPT_TYPES = Object.freeze(['official', 'practice'])

const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/

/** Số giây nguyên đã làm bài, kẹp trong 0–86400 (đồng hồ lệch/ngược → 0) */
export function elapsedSeconds(startedAtMs, nowMs) {
  const seconds = Math.floor((nowMs - startedAtMs) / 1000)
  if (!Number.isFinite(seconds) || seconds < 0) return 0
  return Math.min(QUIZ_MAX_TIME_SPENT_SECONDS, seconds)
}

/**
 * Payload nộp bài ĐÓNG BĂNG (Object.freeze sâu): đủ mọi câu theo thứ tự đề, câu chưa chọn gửi null; chỉ ba trường của
 * SubmitQuizRequest. Gửi lại sau lỗi dùng nguyên object này – không tạo token mới, không tính lại thời gian.
 *
 * @param {{ token: string, timeSpentSeconds: number, questions: Array<{ id: number }>,
 *   answers: Record<number, string|null> }} input
 */
export function buildSubmissionPayload({ token, timeSpentSeconds, questions, answers }) {
  if (typeof token !== 'string' || !UUID_PATTERN.test(token)) {
    throw new Error('invalid_attempt_token')
  }
  if (
    !Number.isInteger(timeSpentSeconds) ||
    timeSpentSeconds < 0 ||
    timeSpentSeconds > QUIZ_MAX_TIME_SPENT_SECONDS
  ) {
    throw new Error('invalid_time_spent')
  }
  if (
    !Array.isArray(questions) ||
    questions.length < QUIZ_MIN_QUESTIONS ||
    questions.length > QUIZ_MAX_QUESTIONS
  ) {
    throw new Error('invalid_questions')
  }
  return Object.freeze({
    client_attempt_token: token,
    time_spent_seconds: timeSpentSeconds,
    answers: Object.freeze(
      questions.map((question) => {
        const selected = answers?.[question.id] ?? null
        return Object.freeze({
          question_id: question.id,
          selected_answer: QUIZ_CHOICE_KEYS.includes(selected) ? selected : null,
        })
      }),
    ),
  })
}

const isChoiceKey = (value) => QUIZ_CHOICE_KEYS.includes(value)

function toResultAnswer(raw, index) {
  if (
    !raw ||
    raw.position !== index + 1 ||
    !isPositiveInteger(raw.question_id) ||
    !isFilledString(raw.content) ||
    !Array.isArray(raw.choices) ||
    raw.choices.length !== QUIZ_CHOICE_KEYS.length ||
    !(raw.selected_answer === null || isChoiceKey(raw.selected_answer)) ||
    !isChoiceKey(raw.correct_answer) ||
    typeof raw.is_correct !== 'boolean' ||
    raw.is_correct !== (raw.selected_answer === raw.correct_answer) ||
    !isFilledString(raw.explanation)
  ) {
    throw new InvalidResponseError()
  }
  return {
    position: raw.position,
    questionId: raw.question_id,
    content: raw.content,
    choices: raw.choices.map(toChoice),
    selectedAnswer: raw.selected_answer,
    correctAnswer: raw.correct_answer,
    isCorrect: raw.is_correct,
    explanation: raw.explanation,
  }
}

/** Điểm: chuỗi decimal(5,2) của Laravel ("80.00") hoặc số; phải trong 0–100 */
function toScore(value) {
  const ok =
    (typeof value === 'string' && /^\d{1,3}(\.\d{1,2})?$/.test(value)) ||
    (typeof value === 'number' && Number.isFinite(value))
  const score = ok ? Number(value) : NaN
  if (!(score >= 0 && score <= 100)) throw new InvalidResponseError()
  return score
}

/**
 * StudentSubmissionResultResource – kết quả dựng từ snapshot đã lưu. Chỉ lấy các trường đã liệt kê (không token,
 * không user/enrollment). Kiểm tra nhất quán: số câu, vị trí 1…n, câu đúng = số is_correct, is_correct khớp lựa chọn.
 *
 * withCourse = false: bài làm quiz cá nhân (PersonalQuizSubmissionResource – không có course_id, luôn practice).
 */
export function toQuizSubmissionResult(raw, { withCourse = true } = {}) {
  if (
    !raw ||
    !isPositiveInteger(raw.id) ||
    (withCourse ? !isPositiveInteger(raw.course_id) : raw.attempt_type !== 'practice') ||
    !isPositiveInteger(raw.quiz_id) ||
    !ATTEMPT_TYPES.includes(raw.attempt_type) ||
    !Number.isInteger(raw.question_count) ||
    raw.question_count < QUIZ_MIN_QUESTIONS ||
    raw.question_count > QUIZ_MAX_QUESTIONS ||
    !Number.isInteger(raw.correct_count) ||
    raw.correct_count < 0 ||
    raw.correct_count > raw.question_count ||
    !Number.isInteger(raw.time_spent_seconds) ||
    raw.time_spent_seconds < 0 ||
    raw.time_spent_seconds > QUIZ_MAX_TIME_SPENT_SECONDS ||
    !isFilledString(raw.submitted_at) ||
    Number.isNaN(Date.parse(raw.submitted_at)) ||
    !Array.isArray(raw.answers) ||
    raw.answers.length !== raw.question_count
  ) {
    throw new InvalidResponseError()
  }
  const answers = raw.answers.map(toResultAnswer)
  if (
    new Set(answers.map((answer) => answer.questionId)).size !== answers.length ||
    answers.filter((answer) => answer.isCorrect).length !== raw.correct_count
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    courseId: withCourse ? raw.course_id : null,
    quizId: raw.quiz_id,
    attemptType: raw.attempt_type,
    score: toScore(raw.score),
    correctCount: raw.correct_count,
    questionCount: raw.question_count,
    timeSpentSeconds: raw.time_spent_seconds,
    submittedAt: raw.submitted_at,
    answers,
  }
}

/**
 * Nộp bài với payload ĐÃ ĐÓNG BĂNG (buildSubmissionPayload). Không tự thử lại. Chỉ nhận 201 (mới) hoặc 200 (replay);
 * kết quả phải đúng khóa học, quiz và số câu đã gửi.
 *
 * @returns {Promise<{ result: ReturnType<typeof toQuizSubmissionResult>, created: boolean }>}
 */
export async function submitQuizAttempt(courseId, quizId, payload) {
  await ensureCsrf()
  const response = await http.post(quizPath(courseId, quizId, '/submissions'), payload)
  if (response.status !== 201 && response.status !== 200) throw new InvalidResponseError()
  const result = toQuizSubmissionResult(response.data?.data)
  if (
    String(result.courseId) !== String(courseId) ||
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
