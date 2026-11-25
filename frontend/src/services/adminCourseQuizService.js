import { InvalidResponseError } from './apiError'
import { ADMIN_COURSES_ENDPOINT } from './adminCourseService'
import { ensureCsrf } from './csrf'
import http from './http'

/**
 * API quiz của một khóa học (backend P0.2b-4: auth:sanctum + role:admin). {quiz} là ID quiz.
 * Chỉ quản lý LIÊN KẾT quiz ↔ khóa học; quiz do AI tạo ở P0.2c – không có API tạo quiz/soạn câu hỏi.
 *
 *   GET    /admin/courses/{c}/quizzes                         → { data: CourseQuiz[] }
 *   POST   /admin/courses/{c}/quizzes  { quiz_id, is_required?, sort_order? } → 201 { data: CourseQuiz }
 *   PATCH  /admin/courses/{c}/quizzes/{q}  { is_required?, sort_order? } → { data: CourseQuiz }
 *          (422 course_quiz_not_eligible_required kèm failed_conditions; course_structure_locked sau enrollment)
 *   DELETE /admin/courses/{c}/quizzes/{q}                     → { message } (chỉ gỡ liên kết)
 *
 * Resource không có câu hỏi, đáp án, giải thích.
 */
function quizzesPath(courseId, suffix = '') {
  return `${ADMIN_COURSES_ENDPOINT}/${encodeURIComponent(courseId)}/quizzes${suffix}`
}

function toCourseQuiz(raw) {
  if (!raw || raw.id == null || typeof raw.title !== 'string') throw new InvalidResponseError()
  return {
    id: raw.id,
    courseId: raw.course_id,
    title: raw.title,
    questionCount: raw.question_count ?? null,
    actualQuestionCount: raw.actual_question_count ?? null,
    generatedByAi: raw.generated_by_ai === true,
    aiModel: raw.ai_model ?? null,
    generatedAt: raw.generated_at ?? null,
    reviewStatus: raw.review_status ?? null,
    reviewedAt: raw.reviewed_at ?? null,
    isDeleted: raw.is_deleted === true,
    isRequired: raw.is_required === true,
    sortOrder: Number(raw.sort_order) || 0,
    source: raw.source
      ? {
          documentId: raw.source.document_id ?? null,
          title: raw.source.title ?? null,
          status: raw.source.status,
        }
      : null,
    attachedAt: raw.attached_at ?? null,
  }
}

export async function listCourseQuizzes(courseId) {
  const { data: body } = await http.get(quizzesPath(courseId))
  if (!Array.isArray(body?.data)) throw new InvalidResponseError()
  return body.data.map(toCourseQuiz)
}

export async function attachCourseQuiz(courseId, { quizId, isRequired = false, sortOrder = null }) {
  await ensureCsrf()
  const payload = { quiz_id: quizId, is_required: isRequired }
  if (Number.isInteger(sortOrder)) payload.sort_order = sortOrder
  const { data: body } = await http.post(quizzesPath(courseId), payload)
  return toCourseQuiz(body?.data)
}

/** @param {{ isRequired?: boolean, sortOrder?: number }} changes – chỉ gửi trường thay đổi */
export async function updateCourseQuiz(courseId, quizId, changes) {
  await ensureCsrf()
  const payload = {}
  if (typeof changes.isRequired === 'boolean') payload.is_required = changes.isRequired
  if (Number.isInteger(changes.sortOrder)) payload.sort_order = changes.sortOrder
  const { data: body } = await http.patch(
    quizzesPath(courseId, `/${encodeURIComponent(quizId)}`),
    payload,
  )
  return toCourseQuiz(body?.data)
}

export async function detachCourseQuiz(courseId, quizId) {
  await ensureCsrf()
  await http.delete(quizzesPath(courseId, `/${encodeURIComponent(quizId)}`))
}
