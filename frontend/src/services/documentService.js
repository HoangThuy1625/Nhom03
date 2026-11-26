import { InvalidResponseError } from './apiError'
import { toExtractedContent } from './extractedContent'
import http, { ensureCsrfCookie, hasSessionCookie } from './http'

/**
 * Hợp đồng API tài liệu học tập (backend/routes/api.php, yêu cầu đăng nhập):
 *
 *   GET    /documents?q=&subject=&type=&page=&per_page=
 *          → 200 { data: Document[], meta: { current_page, last_page, per_page, total, subjects[] } }
 *   POST   /documents  multipart { file, title?, subject } → 201 { data: Document }
 *   GET    /documents/{id}  → 200 { data: Document + extraction_status, extraction_error } | 404
 *   DELETE /documents/{id}  → 200 { message } | 404
 *   POST   /documents/{id}/extract (không body, throttle 10/phút, chạy đồng bộ)
 *          → 200 { data: { document, extraction: { status: completed|empty, stored_chars, truncated } } }
 *          | 409 already_extracted / extraction_in_progress | 422 file_corrupted, pdf_encrypted, archive_too_large,
 *            unsupported_type, pdf_too_complex, resource_limit | 500 file_missing, extraction_error | 429 | 404
 *   GET    /documents/{id}/content → 200 { data: Content } | 409 content_not_ready | 404
 *
 *   Document = { id, title, subject, original_name, mime_type, file_type, file_size,
 *                has_content, has_summary, created_at, updated_at }
 *   extraction_status: not_started | processing | completed | empty | failed (chỉ có ở API chi tiết/trích xuất)
 *   Backend không trả đường dẫn file nội bộ; chủ sở hữu luôn là sinh viên đang đăng nhập.
 */
export const DOCUMENT_ENDPOINT = '/documents'

/** Thời gian chờ tối đa cho yêu cầu trích xuất (đã duyệt S4: 120 giây); không tự gửi lại khi quá thời gian */
export const DOCUMENT_EXTRACT_TIMEOUT_MS = 120 * 1000

export const EXTRACTION_STATUSES = Object.freeze([
  'not_started',
  'processing',
  'completed',
  'empty',
  'failed',
])

function toExtractionError(raw) {
  if (!raw || typeof raw !== 'object') return null
  return {
    code: typeof raw.code === 'string' ? raw.code : '',
    message: typeof raw.message === 'string' ? raw.message : '',
  }
}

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
    hasContent: raw.has_content === true,
    hasSummary: raw.has_summary === true,
    // null khi resource không kèm trạng thái xử lý (vd: danh sách); chỉ nhận giá trị backend định nghĩa
    extractionStatus: EXTRACTION_STATUSES.includes(raw.extraction_status)
      ? raw.extraction_status
      : null,
    extractionError: toExtractionError(raw.extraction_error),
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

/**
 * Yêu cầu trích xuất nội dung văn bản (không gửi body). Chỉ trả kết quả khi server xác nhận 200;
 * mọi lỗi (kể cả quá 120 giây) được ném ra để giao diện hiển thị – không tự gửi lại.
 * @returns {Promise<{ document: object, extraction: { status: string, storedChars: number, truncated: boolean } }>}
 */
export async function extractDocument(id) {
  await ensureCsrf()
  const { data: body } = await http.post(
    `${DOCUMENT_ENDPOINT}/${encodeURIComponent(id)}/extract`,
    undefined,
    { timeout: DOCUMENT_EXTRACT_TIMEOUT_MS },
  )
  const raw = body?.data
  if (!raw?.extraction || typeof raw.extraction.status !== 'string') {
    throw new InvalidResponseError()
  }
  const document = toDocument(raw.document)
  if (String(document.id) !== String(id)) throw new InvalidResponseError()
  return {
    document,
    extraction: {
      status: raw.extraction.status,
      storedChars: Number(raw.extraction.stored_chars) || 0,
      truncated: raw.extraction.truncated === true,
    },
  }
}

/** Văn bản đã trích xuất của tài liệu cá nhân (409 content_not_ready khi chưa có) */
export async function getDocumentContent(id) {
  const { data: body } = await http.get(`${DOCUMENT_ENDPOINT}/${encodeURIComponent(id)}/content`)
  return toExtractedContent(body?.data)
}
