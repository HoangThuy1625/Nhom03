import { InvalidResponseError } from './apiError'
import { toProgress } from './courseProgress'
import { toCertificateSummary } from './studentCertificateService'
import { ensureCsrf } from './csrf'
import http from './http'

/**
 * API khóa học dành cho sinh viên (backend P0.2b-5: auth:sanctum + role:student + CoursePolicy).
 *
 *   GET  /student/courses?q=&page=&per_page=  → 200 { data: Course[], links, meta }  (chỉ khóa học đã công bố;
 *        mỗi khóa học kèm `enrollment` của CHÍNH sinh viên đang đăng nhập hoặc null)
 *   GET  /student/courses/{id}                → 200 { data: Course } | 404 (không tồn tại / không được xem)
 *   POST /student/courses/{id}/enroll         → 201 (đăng ký mới) | 200 (đã đăng ký trước đó) { data: Enrollment }
 *                                               | 404 (khóa học không còn nhận đăng ký / không tồn tại)
 *   GET  /student/my-courses?page=&per_page=  → 200 { data: Enrollment[] (kèm course), links, meta }
 *
 * Trạng thái đăng ký chỉ lấy từ phản hồi của server – không tự đặt status/enrolled_at ở frontend.
 * P2-3: mỗi Enrollment kèm `progress` { completed_count, total_count, percent } do backend tính (courseProgress.js).
 * P0.3-3C: và `certificate` { id, status, issued_at, revoked_at } | null (studentCertificateService.js).
 * Backend có thêm tham số `subject` (lọc chính xác) nhưng S1 chỉ dùng tìm kiếm theo quyết định đã chốt.
 */
export const STUDENT_COURSES_ENDPOINT = '/student/courses'
export const MY_COURSES_ENDPOINT = '/student/my-courses'
export const STUDENT_COURSE_SEARCH_MAX_LENGTH = 100
export const STUDENT_COURSE_LIST_PER_PAGE = 12

function coursePath(id, suffix = '') {
  return `${STUDENT_COURSES_ENDPOINT}/${encodeURIComponent(id)}${suffix}`
}

function toRequirement(raw) {
  if (!raw || typeof raw !== 'object') return null
  return {
    minFinalScore: raw.min_final_score ?? null,
    requiredLearningMaterialPercent: raw.required_learning_material_percent ?? null,
    videoWatchThresholdPercent: raw.video_watch_threshold_percent ?? null,
  }
}

/** Lượt đăng ký của chính sinh viên (StudentEnrollmentResource) */
function toEnrollment(raw) {
  if (!raw || raw.id == null || typeof raw.status !== 'string') throw new InvalidResponseError()
  return {
    id: raw.id,
    courseId: raw.course_id ?? null,
    status: raw.status,
    enrolledAt: raw.enrolled_at ?? null,
    completedAt: raw.completed_at ?? null,
    /** P2-3 – tiến độ học liệu do backend tính; null khi phản hồi không kèm (vd. khóa học lồng trong phản hồi khác) */
    progress: toProgress(raw.progress),
    /**
     * P0.3-3C – chứng chỉ của lượt đăng ký: { id, status, issuedAt, revokedAt } | null (chưa cấp) | undefined (phản hồi
     * không kèm). Trạng thái hoàn thành chỉ theo `status` do backend đặt, không suy ra từ tiến độ 100%.
     */
    certificate: toCertificateSummary(raw.certificate),
  }
}

/**
 * Khóa học từ StudentCourseResource. `enrollment`: object | null (đã biết chưa đăng ký) | undefined (resource
 * không kèm thông tin đăng ký, vd. khóa học lồng trong phản hồi đăng ký).
 */
function toCourse(raw) {
  if (!raw || raw.id == null || typeof raw.title !== 'string') throw new InvalidResponseError()
  return {
    id: raw.id,
    title: raw.title,
    description: raw.description ?? '',
    subject: raw.subject ?? '',
    level: raw.level ?? '',
    isPublished: raw.is_published === true,
    publishedAt: raw.published_at ?? null,
    completionRequirement:
      raw.completion_requirement === undefined
        ? undefined
        : toRequirement(raw.completion_requirement),
    enrollment:
      raw.enrollment === undefined
        ? undefined
        : raw.enrollment
          ? toEnrollment(raw.enrollment)
          : null,
  }
}

export async function listCatalogCourses({
  q = '',
  page = 1,
  perPage = STUDENT_COURSE_LIST_PER_PAGE,
} = {}) {
  const params = { page, per_page: perPage }
  const keyword = q.trim().slice(0, STUDENT_COURSE_SEARCH_MAX_LENGTH)
  if (keyword) params.q = keyword

  const { data: body } = await http.get(STUDENT_COURSES_ENDPOINT, { params })
  assertPaginated(body)
  return { items: body.data.map(toCourse), meta: toPageMeta(body, perPage) }
}

/** Phản hồi phân trang của Laravel Resource Collection: { data: [], meta: {...} } */
function assertPaginated(body) {
  if (!Array.isArray(body?.data) || !body.meta || typeof body.meta !== 'object') {
    throw new InvalidResponseError()
  }
}

function toPageMeta(body, perPage) {
  return {
    currentPage: Number(body.meta.current_page) || 1,
    lastPage: Number(body.meta.last_page) || 1,
    perPage: Number(body.meta.per_page) || perPage,
    total: Number.isInteger(body.meta.total) ? body.meta.total : body.data.length,
  }
}

/**
 * Khóa học của tôi (GET /student/my-courses?page=&per_page=) – lượt đăng ký của CHÍNH sinh viên đang đăng nhập,
 * kể cả khóa học đã gỡ công bố; backend sắp xếp theo enrolled_at giảm dần rồi id. Backend không áp dụng q/subject
 * cho endpoint này nên không gửi. Mỗi mục được chuẩn hóa thành khóa học kèm `enrollment` (cùng dạng với danh mục).
 */
export async function listMyCourses({ page = 1, perPage = STUDENT_COURSE_LIST_PER_PAGE } = {}) {
  const { data: body } = await http.get(MY_COURSES_ENDPOINT, {
    params: { page, per_page: perPage },
  })
  assertPaginated(body)
  return {
    items: body.data.map((raw) => {
      const enrollment = toEnrollment(raw)
      const course = toCourse(raw.course)
      if (raw.course_id != null && raw.course_id !== course.id) throw new InvalidResponseError()
      return { ...course, enrollment }
    }),
    meta: toPageMeta(body, perPage),
  }
}

export async function getStudentCourse(id) {
  const { data: body } = await http.get(coursePath(id))
  const course = toCourse(body?.data)
  // API chi tiết luôn kèm thông tin đăng ký của người gọi (object hoặc null)
  if (course.enrollment === undefined) throw new InvalidResponseError()
  return course
}

/**
 * Đăng ký khóa học. Không gửi body. Chỉ chấp nhận 201 (mới) hoặc 200 (đã đăng ký trước đó).
 * @returns {Promise<{ enrollment: object, course: object|null, created: boolean }>}
 */
export async function enrollInCourse(id) {
  await ensureCsrf()
  const response = await http.post(coursePath(id, '/enroll'))
  if (response.status !== 201 && response.status !== 200) throw new InvalidResponseError()
  const raw = response.data?.data
  const enrollment = toEnrollment(raw)
  return {
    enrollment,
    course: raw.course ? toCourse(raw.course) : null,
    created: response.status === 201,
  }
}
