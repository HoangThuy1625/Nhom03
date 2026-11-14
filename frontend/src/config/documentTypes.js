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
