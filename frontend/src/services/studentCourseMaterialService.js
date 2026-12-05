import { InvalidResponseError } from './apiError'
import { toProgress } from './courseProgress'
import { ensureCsrf } from './csrf'
import { toExtractedContent } from './extractedContent'
import http from './http'
import { toVideo, toWatchNumbers } from './studentVideoWatchService'

/**
 * Khu vực học tập của sinh viên đã đăng ký (backend P0.2b-5: auth:sanctum + role:student; khóa học tìm qua
 * CoursePolicy, học liệu qua CourseDocumentPolicy).
 *
 *   GET /student/courses/{c}/materials           → { data: Material[] } (theo sort_order; chỉ học liệu được xem:
 *                                                   đang dùng, hoặc ngừng sử dụng SAU thời điểm đăng ký)
 *   GET /student/courses/{c}/materials/{d}       → { data: Material }
 *   GET /student/courses/{c}/materials/{d}/content → { data: Content } | 409 content_not_ready (throttle 60/phút)
 *   GET /student/courses/{c}/quizzes             → { data: Quiz[] } (chỉ quiz đã duyệt; không có câu hỏi/đáp án)
 *   POST /student/courses/{c}/materials/{d}/completion (P2-3, không body, throttle 30/phút)
 *        → 201 lần đầu | 200 đã hoàn thành từ trước (giữ completed_at)
 *          { data: { document_id, is_completed, completed_at, completion_method, counts_toward_progress }, progress }
 *        | 404 (không được xem) | 422 material_completion_not_supported (video) | 409 enrollment_completed
 *
 * Material kèm trạng thái hoàn thành của CHÍNH sinh viên (is_completed, completed_at, counts_toward_progress) – trạng
 * thái sau khi tải lại trang luôn lấy từ backend. Học liệu video có thêm `video` { video_id, duration_seconds } và
 * `video_progress` { watched_seconds, progress_percent, threshold_percent, resume_position_seconds } (P0.5c).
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
    // P2-3 – trạng thái của enrollment CHÍNH người gọi; thiếu trường → coi là chưa hoàn thành (không đoán)
    isCompleted: raw.is_completed === true,
    completedAt: raw.is_completed === true ? (raw.completed_at ?? null) : null,
    countsTowardProgress: raw.counts_toward_progress === true,
    // P0.5c V-4B – học liệu video: chỉ ID YouTube hợp lệ + thời lượng (không có URL); tiến độ xem của CHÍNH sinh viên
    // (video_progress – V-4B2). Tài liệu: cả hai là null.
    video: raw.material_type === 'video' ? toVideo(raw.video) : null,
    videoProgress: raw.material_type === 'video' ? toWatchNumbers(raw.video_progress) : null,
  }
}

/** Học liệu video hoàn thành theo thời gian xem (P0.3-4) – không có nút tự xác nhận */
export function canConfirmCompletion(material) {
  return Boolean(material) && material.materialType !== 'video'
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
  return toExtractedContent(body?.data)
}

/**
 * Xác nhận đã hoàn thành học liệu. Chỉ trả về khi server xác nhận (không cập nhật lạc quan).
 * @returns {Promise<{ completion: { documentId, isCompleted, completedAt, countsTowardProgress }, progress, created }>}
 */
export async function completeCourseMaterial(courseId, documentId) {
  await ensureCsrf()
  const response = await http.post(materialPath(courseId, documentId, '/completion'))
  if (response.status !== 201 && response.status !== 200) throw new InvalidResponseError()
  const raw = response.data?.data
  if (!raw || String(raw.document_id) !== String(documentId) || raw.is_completed !== true) {
    throw new InvalidResponseError()
  }
  const progress = toProgress(response.data?.progress)
  if (!progress) throw new InvalidResponseError()
  return {
    completion: {
      documentId: raw.document_id,
      isCompleted: true,
      completedAt: raw.completed_at ?? null,
      countsTowardProgress: raw.counts_toward_progress === true,
    },
    progress,
    created: response.status === 201,
  }
}

export async function listCourseQuizzes(courseId) {
  const { data: body } = await http.get(coursePath(courseId, '/quizzes'))
  return listOf(body, toQuiz)
}
