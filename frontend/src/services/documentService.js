import { InvalidResponseError } from './apiError'
import http, { ensureCsrfCookie, hasSessionCookie } from './http'

/**
 * Hợp đồng API tài liệu học tập (backend/routes/api.php, yêu cầu đăng nhập):
 *
 *   GET    /documents?q=&subject=&type=&page=&per_page=
 *          → 200 { data: Document[], meta: { current_page, last_page, per_page, total, subjects[] } }
 *   POST   /documents  multipart { file, title?, subject } → 201 { data: Document }
 *   GET    /documents/{id}  → 200 { data: Document } | 404
 *   DELETE /documents/{id}  → 200 { message } | 404
 *
 *   Document = { id, title, subject, original_name, mime_type, file_type, file_size,
 *                has_summary, created_at, updated_at }
 *   Backend không trả đường dẫn file nội bộ; chủ sở hữu luôn là sinh viên đang đăng nhập.
 */
export const DOCUMENT_ENDPOINT = '/documents'

/** Tên field API → tên field trong form tải lên */
export const DOCUMENT_FIELD_MAP = { file: 'file', title: 'title', subject: 'subject' }

/** Chuyển một tài liệu từ JSON của API sang dạng dùng trong frontend */
function toDocument(raw) {
  if (!raw || raw.id == null || typeof raw.title !== 'string') throw new InvalidResponseError()
  return {
    id: raw.id,
    title: raw.title,
    subject: raw.subject ?? '',
    originalName: raw.original_name ?? '',
    mimeType: raw.mime_type ?? '',
    fileType: raw.file_type ?? null,
    fileSize: Number(raw.file_size) || 0,
    hasSummary: raw.has_summary === true,
    createdAt: raw.created_at ?? null,
    updatedAt: raw.updated_at ?? null,
  }
}

/** Request thay đổi dữ liệu cần cookie XSRF-TOKEN; lấy lại nếu đã hết hạn */
async function ensureCsrf() {
  if (!hasSessionCookie()) await ensureCsrfCookie()
}

export async function listDocuments({
  q = '',
  subject = '',
  type = '',
  page = 1,
  perPage = 10,
} = {}) {
  const params = { page, per_page: perPage }
  if (q.trim()) params.q = q.trim()
  if (subject) params.subject = subject
  if (type) params.type = type

  const { data: body } = await http.get(DOCUMENT_ENDPOINT, { params })
  if (!Array.isArray(body?.data) || !body.meta) throw new InvalidResponseError()

  return {
    items: body.data.map(toDocument),
    meta: {
      currentPage: body.meta.current_page ?? 1,
      lastPage: body.meta.last_page ?? 1,
      perPage: body.meta.per_page ?? perPage,
      total: body.meta.total ?? body.data.length,
      subjects: Array.isArray(body.meta.subjects) ? body.meta.subjects : [],
    },
  }
}

export async function getDocument(id) {
  const { data: body } = await http.get(`${DOCUMENT_ENDPOINT}/${encodeURIComponent(id)}`)
  return toDocument(body?.data)
}

/**
 * @param {{ file: File, title?: string, subject: string }} payload
 * @param {(percent: number) => void} [onProgress]
 */
export async function uploadDocument({ file, title, subject }, onProgress) {
  await ensureCsrf()
  const formData = new FormData()
  formData.append('file', file)
  formData.append('subject', subject.trim())
  if (title?.trim()) formData.append('title', title.trim())

  const { data: body } = await http.post(DOCUMENT_ENDPOINT, formData, {
    // Upload tệp lớn có thể lâu hơn mức mặc định 30 giây
    timeout: 5 * 60 * 1000,
    onUploadProgress: (event) => {
      if (onProgress && event.total) onProgress(Math.round((event.loaded * 100) / event.total))
    },
  })
  return toDocument(body?.data)
}

export async function deleteDocument(id) {
  await ensureCsrf()
  await http.delete(`${DOCUMENT_ENDPOINT}/${encodeURIComponent(id)}`)
}
