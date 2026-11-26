import { InvalidResponseError } from './apiError'
import http from './http'

/**
 * Khu vực học tập của sinh viên đã đăng ký (backend P0.2b-5: auth:sanctum + role:student; khóa học tìm qua
 * CoursePolicy, học liệu qua CourseDocumentPolicy). Mọi API chỉ ĐỌC – không có API ghi tiến độ ở P0.2.
 *
 *   GET /student/courses/{c}/materials           → { data: Material[] } (theo sort_order; chỉ học liệu được xem:
 *                                                   đang dùng, hoặc ngừng sử dụng SAU thời điểm đăng ký)
 *   GET /student/courses/{c}/materials/{d}       → { data: Material }
 *   GET /student/courses/{c}/materials/{d}/content → { data: Content } | 409 content_not_ready (throttle 60/phút)
 *   GET /student/courses/{c}/quizzes             → { data: Quiz[] } (chỉ quiz đã duyệt; không có câu hỏi/đáp án)
 *
 * Chưa đăng ký / không đủ quyền / sai khóa học → 404 (backend không tiết lộ nguyên nhân).
 * Không có API tải hay xem file gốc (P0.3) – resource không bao giờ có file_path; các hàm chuẩn hóa bên dưới cũng
 * chỉ lấy các trường đã liệt kê, nên trường lạ (kể cả file_path) không thể lọt tới giao diện.
 * Danh sách quiz đặt cùng service này vì thuộc khu vực học tập (cùng điều kiện đăng ký); S1/S2 không cần nó.
 */
const STUDENT_COURSES_ENDPOINT = '/student/courses'

function coursePath(courseId, suffix) {
  return `${STUDENT_COURSES_ENDPOINT}/${encodeURIComponent(courseId)}${suffix}`
}

function materialPath(courseId, documentId, suffix = '') {
  return coursePath(courseId, `/materials/${encodeURIComponent(documentId)}${suffix}`)
}

/** StudentCourseMaterialResource */
function toMaterial(raw) {
  if (!raw || raw.id == null || typeof raw.title !== 'string') throw new InvalidResponseError()
  return {
    id: raw.id,
    courseId: raw.course_id ?? null,
    title: raw.title,
    materialType: raw.material_type ?? 'document',
    originalName: raw.original_name ?? '',
    mimeType: raw.mime_type ?? '',
    fileType: raw.file_type ?? null,
    fileSize: Number(raw.file_size) || 0,
    sortOrder: Number(raw.sort_order) || 0,
    isRetired: raw.is_retired === true,
    hasContent: raw.has_content === true,
  }
}

/** DocumentContentResource – văn bản đã trích xuất (không phải file gốc) */
function toContent(raw) {
  if (!raw || typeof raw.text !== 'string') throw new InvalidResponseError()
  return {
    text: raw.text,
    storedChars: Number(raw.stored_chars) || 0,
    returnedChars: Number(raw.returned_chars) || 0,
    truncatedForDisplay: raw.truncated_for_display === true,
    truncatedAtStorage: raw.truncated_at_storage === true,
  }
}

/** StudentCourseQuizResource – chỉ thông tin tóm tắt */
function toQuiz(raw) {
  if (!raw || raw.id == null || typeof raw.title !== 'string') throw new InvalidResponseError()
  return {
    id: raw.id,
    title: raw.title,
    questionCount: Number.isInteger(raw.question_count) ? raw.question_count : null,
    isRequired: raw.is_required === true,
    sortOrder: Number(raw.sort_order) || 0,
  }
}

function listOf(body, mapper) {
  if (!Array.isArray(body?.data)) throw new InvalidResponseError()
  return body.data.map(mapper)
}

export async function listCourseMaterials(courseId) {
  const { data: body } = await http.get(coursePath(courseId, '/materials'))
  return listOf(body, toMaterial)
}

export async function getCourseMaterial(courseId, documentId) {
  const { data: body } = await http.get(materialPath(courseId, documentId))
  const material = toMaterial(body?.data)
  if (String(material.id) !== String(documentId)) throw new InvalidResponseError()
  return material
}

export async function getCourseMaterialContent(courseId, documentId) {
  const { data: body } = await http.get(materialPath(courseId, documentId, '/content'))
  return toContent(body?.data)
}

export async function listCourseQuizzes(courseId) {
  const { data: body } = await http.get(coursePath(courseId, '/quizzes'))
  return listOf(body, toQuiz)
}
