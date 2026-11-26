import { InvalidResponseError } from './apiError'

/**
 * Chuẩn hóa DocumentContentResource (backend) – dùng chung cho nội dung tài liệu cá nhân (GET /documents/{id}/content)
 * và học liệu khóa học (GET /student/courses/{c}/materials/{d}/content). Đây là văn bản đã trích xuất, không phải
 * file gốc; giao diện luôn hiển thị dạng văn bản thuần (không v-html).
 */
export function toExtractedContent(raw) {
  if (!raw || typeof raw.text !== 'string') throw new InvalidResponseError()
  return {
    text: raw.text,
    storedChars: Number(raw.stored_chars) || 0,
    returnedChars: Number(raw.returned_chars) || 0,
    truncatedForDisplay: raw.truncated_for_display === true,
    truncatedAtStorage: raw.truncated_at_storage === true,
  }
}
