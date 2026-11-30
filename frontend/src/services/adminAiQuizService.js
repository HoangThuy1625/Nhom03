import { InvalidResponseError } from './apiError'
import { ADMIN_COURSES_ENDPOINT } from './adminCourseService'
import { ensureCsrf } from './csrf'
import http from './http'

/**
 * Quiz do AI tạo từ học liệu đã trích xuất (backend AI-MVP: auth:sanctum + role:admin). Lời gọi AI THẬT nằm ở backend
 * (OpenAI) – frontend không giữ API key, không gọi AI trực tiếp.
 *
 *   GET  /admin/courses/{c}/ai-quizzes                       → { data: AiQuiz[] } (không kèm câu hỏi)
 *   GET  /admin/courses/{c}/ai-quizzes/{q}                   → { data: AiQuiz + questions (đáp án, giải thích) }
 *   POST /admin/courses/{c}/ai-quizzes { document_id, question_count } → 201 { data: AiQuiz + questions }
 *        | 422 | 503 ai_not_configured | 504 ai_timeout | 502 ai_provider_error / ai_invalid_output | 429
 *   POST /admin/courses/{c}/ai-quizzes/{q}/approve           → { data: AiQuiz }
 *   POST /admin/courses/{c}/ai-quizzes/{q}/reject { review_note } → { data: AiQuiz } | 409 course_quiz_not_pending
 *
 * Gắn quiz đã duyệt vào khóa học: attachCourseQuiz (adminCourseQuizService) – API sẵn có.
 */
/** AI có thể mất vài chục giây (backend timeout mặc định 90 giây) – vượt timeout chung 30 giây của http.js */
export const AI_GENERATION_TIMEOUT_MS = 150000

export const AI_QUESTION_COUNT_MIN = 5
export const AI_QUESTION_COUNT_MAX = 20

function aiQuizzesPath(courseId, suffix = '') {
  return `${ADMIN_COURSES_ENDPOINT}/${encodeURIComponent(courseId)}/ai-quizzes${suffix}`
}

function toQuestion(raw) {
  if (!raw || raw.id == null || typeof raw.content !== 'string' || !Array.isArray(raw.choices)) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    position: Number(raw.position) || 0,
    content: raw.content,
    choices: raw.choices.map((choice) => ({
      key: String(choice?.key ?? ''),
      text: String(choice?.text ?? ''),
    })),
    correctAnswer: raw.correct_answer ?? null,
    explanation: raw.explanation ?? '',
  }
}

export function toAiQuiz(raw) {
  if (!raw || raw.id == null || typeof raw.title !== 'string') throw new InvalidResponseError()
  return {
    id: raw.id,
    title: raw.title,
    documentId: raw.document_id ?? null,
    sourceTitle: raw.source_title ?? null,
    questionCount: Number(raw.question_count) || 0,
    aiModel: raw.ai_model ?? null,
    generatedAt: raw.generated_at ?? null,
    reviewStatus: raw.review_status ?? null,
    reviewedAt: raw.reviewed_at ?? null,
    reviewNote: raw.review_note ?? null,
    linkedCourseId: raw.linked_course_id ?? null,
    isRequired: raw.is_required === true,
    questions: Array.isArray(raw.questions) ? raw.questions.map(toQuestion) : null,
  }
}

export async function listAiQuizzes(courseId) {
  const { data: body } = await http.get(aiQuizzesPath(courseId))
  if (!Array.isArray(body?.data)) throw new InvalidResponseError()
  return body.data.map(toAiQuiz)
}

export async function getAiQuiz(courseId, quizId) {
  const { data: body } = await http.get(aiQuizzesPath(courseId, `/${encodeURIComponent(quizId)}`))
  return toAiQuiz(body?.data)
}

export async function generateAiQuiz(courseId, { documentId, questionCount }) {
  await ensureCsrf()
  const { data: body } = await http.post(
    aiQuizzesPath(courseId),
    { document_id: documentId, question_count: questionCount },
    { timeout: AI_GENERATION_TIMEOUT_MS },
  )
  return toAiQuiz(body?.data)
}

export async function approveAiQuiz(courseId, quizId) {
  await ensureCsrf()
  const { data: body } = await http.post(
    aiQuizzesPath(courseId, `/${encodeURIComponent(quizId)}/approve`),
  )
  return toAiQuiz(body?.data)
}

export async function rejectAiQuiz(courseId, quizId, reviewNote) {
  await ensureCsrf()
  const { data: body } = await http.post(
    aiQuizzesPath(courseId, `/${encodeURIComponent(quizId)}/reject`),
    {
      review_note: reviewNote,
    },
  )
  return toAiQuiz(body?.data)
}
