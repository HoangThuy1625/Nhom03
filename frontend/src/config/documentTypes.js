/**
 * Loại tài liệu được phép tải lên – khớp backend (App\Models\Document::ALLOWED_TYPES, tối đa 20 MB).
 * Icon và màu theo bảng "Tài liệu gần đây" trong thiết kế Stitch.
 */
export const DOCUMENT_TYPES = {
  pdf: { label: 'PDF', icon: 'picture_as_pdf', iconClass: 'text-error' },
  docx: { label: 'DOCX', icon: 'description', iconClass: 'text-secondary' },
  pptx: { label: 'PPTX', icon: 'slideshow', iconClass: 'text-on-tertiary-container' },
  txt: { label: 'TXT', icon: 'article', iconClass: 'text-on-surface-variant' },
}

export const DOCUMENT_ACCEPT = Object.keys(DOCUMENT_TYPES)
  .map((type) => `.${type}`)
  .join(',')

export const DOCUMENT_MAX_SIZE_MB = 20
export const DOCUMENT_MAX_SIZE_BYTES = DOCUMENT_MAX_SIZE_MB * 1024 * 1024

export const DOCUMENT_TYPE_OPTIONS = [
  { value: '', label: 'Tất cả loại tệp' },
  ...Object.entries(DOCUMENT_TYPES).map(([value, type]) => ({ value, label: type.label })),
]

/**
 * Học liệu video YouTube (P0.5) – KHÔNG nằm trong DOCUMENT_TYPES (không phải loại tệp tải lên, không ảnh hưởng bộ lọc
 * hay danh sách định dạng được phép). Icon play theo thẻ video của thiết kế Stitch (không gian học tập).
 */
export const VIDEO_MATERIAL = { label: 'Video', icon: 'play_circle', iconClass: 'text-secondary' }

/** Thời lượng video: 75 → "1:15", 3725 → "1:02:05"; giá trị không hợp lệ → "—" */
export function formatVideoDuration(seconds) {
  if (!Number.isFinite(seconds) || seconds < 0) return '—'
  const total = Math.floor(seconds)
  const hours = Math.floor(total / 3600)
  const minutes = Math.floor((total % 3600) / 60)
  const secs = String(total % 60).padStart(2, '0')
  return hours > 0 ? `${hours}:${String(minutes).padStart(2, '0')}:${secs}` : `${minutes}:${secs}`
}
