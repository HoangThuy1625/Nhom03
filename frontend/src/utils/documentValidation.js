import {
  DOCUMENT_MAX_SIZE_BYTES,
  DOCUMENT_MAX_SIZE_MB,
  DOCUMENT_TYPES,
} from '@/config/documentTypes'

/**
 * Kiểm tra sớm phía giao diện; backend (StoreDocumentRequest) vẫn kiểm tra lại cả nội dung tệp.
 * Mỗi hàm trả về thông báo lỗi, hoặc chuỗi rỗng khi hợp lệ.
 */
export function validateDocumentFile(file) {
  if (!file) return 'Vui lòng chọn tệp tài liệu.'
  const extension = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : ''
  if (!(extension in DOCUMENT_TYPES)) return 'Chỉ chấp nhận tệp PDF, DOCX, PPTX hoặc TXT.'
  if (file.size === 0) return 'Tệp rỗng, vui lòng chọn tệp khác.'
  if (file.size > DOCUMENT_MAX_SIZE_BYTES)
    return `Tệp không được vượt quá ${DOCUMENT_MAX_SIZE_MB} MB.`
  if (file.name.length > 255) return 'Tên tệp không được vượt quá 255 ký tự.'
  return ''
}

export function validateDocumentSubject(value) {
  const subject = (value ?? '').trim()
  if (!subject) return 'Vui lòng nhập môn học.'
  if (subject.length > 100) return 'Tên môn học không được vượt quá 100 ký tự.'
  return ''
}

export function validateDocumentTitle(value) {
  if ((value ?? '').trim().length > 255) return 'Tên tài liệu không được vượt quá 255 ký tự.'
  return ''
}
