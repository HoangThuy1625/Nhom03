import { InvalidResponseError } from './apiError'
import { ADMIN_COURSES_ENDPOINT } from './adminCourseService'
import { ensureCsrf } from './csrf'
import http from './http'

/**
 * API học liệu của một khóa học (backend P0.2b-3: auth:sanctum + role:admin). {document} là ID tài liệu.
 *
 *   GET    /admin/courses/{c}/materials                       → { data: Material[] } (kể cả đã ngừng sử dụng)
 *   POST   /admin/courses/{c}/materials   multipart { file, title?, sort_order? } → 201 { data: Material }
 *   POST   /admin/courses/{c}/materials/videos  { title, youtube_url, duration_seconds, sort_order? } → 201 { data: Material }
 *          (video YouTube; thời lượng do admin nhập; được phép cả sau khi có enrollment)
 *   POST   /admin/courses/{c}/materials/attach  { document_id, sort_order? } → 201 { data: Material }
 *          (chỉ học liệu khóa học đã có; khóa học chưa có enrollment; 409 course_material_already_attached)
 *   GET    /admin/courses/{c}/materials/{d}                   → { data: Material + extraction_status/error }
 *   PATCH  /admin/courses/{c}/materials/{d}  { sort_order }   → { data: Material }
 *   POST   /admin/courses/{c}/materials/{d}/retire  { reason } → { data: Material } (một chiều)
 *   DELETE /admin/courses/{c}/materials/{d}                   → { message } (gỡ liên kết, KHÔNG xóa file)
 *   POST   /admin/courses/{c}/materials/{d}/extract           → { data: { material, extraction } }
 *   GET    /admin/courses/{c}/materials/{d}/content           → { data: Content } | 409 content_not_ready
 *
 * Resource không bao giờ có file_path, user_id; không có API tải file gốc.
 */
export const MATERIAL_SORT_ORDER_MAX = 100000

function materialsPath(courseId, suffix = '') {
  return `${ADMIN_COURSES_ENDPOINT}/${encodeURIComponent(courseId)}/materials${suffix}`
}

function documentPath(courseId, documentId, suffix = '') {
  return materialsPath(courseId, `/${encodeURIComponent(documentId)}${suffix}`)
}

function toMaterial(raw) {
  if (!raw || raw.id == null || typeof raw.title !== 'string') throw new InvalidResponseError()
  return {
    id: raw.id,
    courseId: raw.course_id,
    title: raw.title,
    subject: raw.subject ?? '',
    materialType: raw.material_type ?? 'document',
    originalName: raw.original_name ?? '',
    mimeType: raw.mime_type ?? '',
    fileType: raw.file_type ?? null,
    fileSize: Number(raw.file_size) || 0,
    sortOrder: Number(raw.sort_order) || 0,
    isRetired: raw.status === 'retired',
    retiredAt: raw.retired_at ?? null,
    retiredBy: raw.retired_by
      ? { id: raw.retired_by.id, fullName: raw.retired_by.full_name }
      : null,
    retiredReason: raw.retired_reason ?? null,
    hasContent: raw.has_content === true,
    video: raw.video
      ? {
          videoId: raw.video.video_id ?? '',
          videoUrl: raw.video.video_url ?? '',
          durationSeconds: Number(raw.video.duration_seconds) || 0,
        }
      : null,
    extractionStatus: raw.extraction_status ?? null,
    extractionError: raw.extraction_error ?? null,
    attachedAt: raw.attached_at ?? null,
    updatedAt: raw.updated_at ?? null,
  }
}

export async function listMaterials(courseId) {
  const { data: body } = await http.get(materialsPath(courseId))
  if (!Array.isArray(body?.data)) throw new InvalidResponseError()
  return body.data.map(toMaterial)
}

export async function getMaterial(courseId, documentId) {
  const { data: body } = await http.get(documentPath(courseId, documentId))
  return toMaterial(body?.data)
}

/**
 * @param {{ file: File, title?: string, sortOrder?: number|null }} payload
 * @param {(percent: number) => void} [onProgress]
 */
export async function uploadMaterial(courseId, { file, title, sortOrder }, onProgress) {
  await ensureCsrf()
  const formData = new FormData()
  formData.append('file', file)
  if (title?.trim()) formData.append('title', title.trim())
  if (Number.isInteger(sortOrder)) formData.append('sort_order', String(sortOrder))

  const { data: body } = await http.post(materialsPath(courseId), formData, {
    // Tệp lớn (tối đa 20 MB) có thể lâu hơn mức mặc định 30 giây – giống upload tài liệu cá nhân
    timeout: 5 * 60 * 1000,
    onUploadProgress: (event) => {
      if (onProgress && event.total) onProgress(Math.round((event.loaded * 100) / event.total))
    },
  })
  return toMaterial(body?.data)
}

/**
 * @param {{ title: string, youtubeUrl: string, durationSeconds: number, sortOrder?: number|null }} payload
 */
export async function addVideoMaterial(
  courseId,
  { title, youtubeUrl, durationSeconds, sortOrder },
) {
  await ensureCsrf()
  const payload = {
    title: title.trim(),
    youtube_url: youtubeUrl.trim(),
    duration_seconds: durationSeconds,
  }
  if (Number.isInteger(sortOrder)) payload.sort_order = sortOrder
  const { data: body } = await http.post(materialsPath(courseId, '/videos'), payload)
  return toMaterial(body?.data)
}

export async function attachMaterial(courseId, { documentId, sortOrder }) {
  await ensureCsrf()
  const payload = { document_id: documentId }
  if (Number.isInteger(sortOrder)) payload.sort_order = sortOrder
  const { data: body } = await http.post(materialsPath(courseId, '/attach'), payload)
  return toMaterial(body?.data)
}

export async function updateMaterialSortOrder(courseId, documentId, sortOrder) {
  await ensureCsrf()
  const { data: body } = await http.patch(documentPath(courseId, documentId), {
    sort_order: sortOrder,
  })
  return toMaterial(body?.data)
}

export async function retireMaterial(courseId, documentId, reason) {
  await ensureCsrf()
  const { data: body } = await http.post(documentPath(courseId, documentId, '/retire'), {
    reason: reason.trim(),
  })
  return toMaterial(body?.data)
}

export async function detachMaterial(courseId, documentId) {
  await ensureCsrf()
  await http.delete(documentPath(courseId, documentId))
}

export async function extractMaterial(courseId, documentId) {
  await ensureCsrf()
  // Trích xuất PDF lớn có thể lâu; giới hạn thời gian thật do backend đặt
  const { data: body } = await http.post(documentPath(courseId, documentId, '/extract'), null, {
    timeout: 2 * 60 * 1000,
  })
  if (!body?.data?.material || !body.data.extraction) throw new InvalidResponseError()
  return {
    material: toMaterial(body.data.material),
    extraction: {
      status: body.data.extraction.status,
      storedChars: Number(body.data.extraction.stored_chars) || 0,
      truncated: body.data.extraction.truncated === true,
    },
  }
}

export async function getMaterialContent(courseId, documentId) {
  const { data: body } = await http.get(documentPath(courseId, documentId, '/content'))
  const raw = body?.data
  if (!raw || typeof raw.text !== 'string') throw new InvalidResponseError()
  return {
    text: raw.text,
    storedChars: raw.stored_chars ?? 0,
    returnedChars: raw.returned_chars ?? 0,
    truncatedForDisplay: raw.truncated_for_display === true,
    truncatedAtStorage: raw.truncated_at_storage === true,
  }
}
