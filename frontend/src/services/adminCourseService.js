import { InvalidResponseError } from './apiError'
import { ensureCsrf } from './csrf'
import http from './http'

/**
 * API quản lý khóa học của quản trị viên (backend P0.2b: auth:sanctum + role:admin + CoursePolicy).
 *
 *   GET    /admin/courses?status=&q=&page=&per_page=   → 200 { data: Course[], meta }  (per_page 1–50)
 *   POST   /admin/courses  { title, subject, description?, level? }  → 201 { data: Course }
 *   GET    /admin/courses/{id}  → 200 { data: Course + publication }
 *   PATCH  /admin/courses/{id}  { title?, subject?, description?, level? } → 200 { data: Course }
 *   DELETE /admin/courses/{id}  → 200 { message } | 422 course_has_enrollments
 *   PUT    /admin/courses/{id}/completion-requirements
 *          { min_final_score, required_learning_material_percent, video_watch_threshold_percent }
 *          → 201 (tạo mới) | 200 (cập nhật) { data: Requirement } | 422 course_structure_locked
 *   POST   /admin/courses/{id}/publish → 200 { data: Course } | 409 course_already_published
 *          | 422 course_not_publishable { failed_conditions[] }
 *   POST   /admin/courses/{id}/unpublish { reason } → 200 { data: Course } | 409 course_not_published
 *   GET    /admin/courses/{id}/status-histories → 200 { data: History[] }
 *
 * Không gửi created_by, status, published_at: backend tự quản lý.
 */
export const ADMIN_COURSES_ENDPOINT = '/admin/courses'

export const COURSE_FIELD_LIMITS = Object.freeze({
  title: 255,
  subject: 255,
  description: 5000,
  level: 100,
})
export const COURSE_STATUS = Object.freeze({ draft: 'draft', published: 'published' })
export const COURSE_LIST_DEFAULT_PER_PAGE = 10

function coursePath(id, suffix = '') {
  return `${ADMIN_COURSES_ENDPOINT}/${encodeURIComponent(id)}${suffix}`
}

function toRequirement(raw) {
  if (!raw) return null
  return {
    minFinalScore: raw.min_final_score ?? null,
    requiredLearningMaterialPercent: raw.required_learning_material_percent ?? null,
    videoWatchThresholdPercent: raw.video_watch_threshold_percent ?? null,
    updatedAt: raw.updated_at ?? null,
  }
}

/** Khóa học từ AdminCourseResource (các trường không có trong resource không được suy đoán) */
function toCourse(raw) {
  if (!raw || raw.id == null || typeof raw.title !== 'string') throw new InvalidResponseError()
  return {
    id: raw.id,
    title: raw.title,
    description: raw.description ?? '',
    subject: raw.subject ?? '',
    level: raw.level ?? '',
    status: raw.status,
    publishedAt: raw.published_at ?? null,
    createdBy: raw.created_by
      ? { id: raw.created_by.id, fullName: raw.created_by.full_name }
      : null,
    enrollmentsCount: Number.isInteger(raw.enrollments_count) ? raw.enrollments_count : null,
    completionRequirement:
      raw.completion_requirement === undefined
        ? undefined
        : toRequirement(raw.completion_requirement),
    publication: raw.publication
      ? {
          publishable: raw.publication.publishable === true,
          failedConditions: Array.isArray(raw.publication.failed_conditions)
            ? raw.publication.failed_conditions.map((item) => ({
                code: item.code,
                message: item.message,
                quizId: Number.isInteger(item.quiz_id) ? item.quiz_id : null,
              }))
            : [],
        }
      : null,
    createdAt: raw.created_at ?? null,
    updatedAt: raw.updated_at ?? null,
  }
}

function toHistory(raw) {
  return {
    id: raw.id,
    fromStatus: raw.from_status ?? null,
    toStatus: raw.to_status,
    reason: raw.reason ?? null,
    performedBy: raw.performed_by
      ? { id: raw.performed_by.id, fullName: raw.performed_by.full_name }
      : null,
    performedAt: raw.performed_at ?? null,
  }
}

/** Chỉ gửi các trường nội dung; chuỗi rỗng của trường không bắt buộc → null */
function coursePayload({ title, subject, description, level }) {
  return {
    title: title.trim(),
    subject: subject.trim(),
    description: description?.trim() ? description.trim() : null,
    level: level?.trim() ? level.trim() : null,
  }
}

export async function listCourses({
  status = '',
  q = '',
  page = 1,
  perPage = COURSE_LIST_DEFAULT_PER_PAGE,
} = {}) {
  const params = { page, per_page: perPage }
  if (status) params.status = status
  if (q.trim()) params.q = q.trim()

  const { data: body } = await http.get(ADMIN_COURSES_ENDPOINT, { params })
  if (!Array.isArray(body?.data) || !body.meta) throw new InvalidResponseError()
  return {
    items: body.data.map(toCourse),
    meta: {
      currentPage: body.meta.current_page ?? 1,
      lastPage: body.meta.last_page ?? 1,
      perPage: body.meta.per_page ?? perPage,
      total: body.meta.total ?? body.data.length,
    },
  }
}

export async function getCourse(id) {
  const { data: body } = await http.get(coursePath(id))
  return toCourse(body?.data)
}

export async function createCourse(values) {
  await ensureCsrf()
  const { data: body } = await http.post(ADMIN_COURSES_ENDPOINT, coursePayload(values))
  return toCourse(body?.data)
}

export async function updateCourse(id, values) {
  await ensureCsrf()
  const { data: body } = await http.patch(coursePath(id), coursePayload(values))
  return toCourse(body?.data)
}

export async function deleteCourse(id) {
  await ensureCsrf()
  await http.delete(coursePath(id))
}

/** @returns {Promise<{ requirement: object, created: boolean }>} */
export async function saveCompletionRequirements(id, values) {
  await ensureCsrf()
  const response = await http.put(coursePath(id, '/completion-requirements'), {
    min_final_score: values.minFinalScore,
    required_learning_material_percent: values.requiredLearningMaterialPercent,
    video_watch_threshold_percent: values.videoWatchThresholdPercent,
  })
  const requirement = toRequirement(response.data?.data)
  if (!requirement) throw new InvalidResponseError()
  return { requirement, created: response.status === 201 }
}

export async function publishCourse(id) {
  await ensureCsrf()
  const { data: body } = await http.post(coursePath(id, '/publish'))
  return toCourse(body?.data)
}

export async function unpublishCourse(id, reason) {
  await ensureCsrf()
  const { data: body } = await http.post(coursePath(id, '/unpublish'), { reason: reason.trim() })
  return toCourse(body?.data)
}

export async function listStatusHistories(id) {
  const { data: body } = await http.get(coursePath(id, '/status-histories'))
  if (!Array.isArray(body?.data)) throw new InvalidResponseError()
  return body.data.map(toHistory)
}
