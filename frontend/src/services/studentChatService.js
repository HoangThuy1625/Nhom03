import { InvalidResponseError, normalizeApiError } from './apiError'
import http from './http'

/**
 * API trợ lý AI hỏi đáp học liệu (backend CHATBOT-MVP: auth:sanctum + role:student). Frontend KHÔNG gọi AI trực tiếp,
 * không chứa API key; ngữ cảnh học liệu và nguồn trích dẫn do máy chủ chọn.
 *
 *   GET  /student/chat/conversations                       → 200 { data: Conversation[] } (của CHÍNH người gọi, mới
 *                                                            cập nhật trước, tối đa 50; không kèm messages)
 *   POST /student/chat/conversations { course_id, title? } → 201 { data: Conversation } | 403 chat_enrollment_required
 *                                                            | 404 (khóa học không tồn tại/không được xem) | 422
 *   GET  /student/chat/conversations/{id}                  → 200 { data: Conversation kèm messages } | 404 (không tồn
 *                                                            tại hoặc của người khác – như nhau)
 *   POST /student/chat/conversations/{id}/messages { content ≤ 2000 }
 *        → 201 { data: { user_message, assistant_message, context_found } } | 403 | 404 | 422 | 429
 *        | 502/503/504 với code ai_* (AI lỗi – máy chủ KHÔNG lưu tin nhắn nào)
 *
 * Conversation: { id, title, course: { id, title }, started_at, updated_at, messages_count?, messages? }
 * Message: { id, role: user|assistant, content, sources: [{ document_id, title }], created_at }
 */
export const STUDENT_CHAT_ENDPOINT = '/student/chat/conversations'
export const CHAT_QUESTION_MAX_LENGTH = 2000
export const CHAT_TITLE_MAX_LENGTH = 120

/** Máy chủ chờ AI tối đa 60 giây – client chờ lâu hơn một chút để nhận lỗi ai_timeout có kiểm soát */
export const CHAT_SEND_TIMEOUT_MS = 90000

const ROLES = Object.freeze(['user', 'assistant'])

const isPositiveInteger = (value) => Number.isInteger(value) && value > 0

function toSource(raw) {
  if (!raw || !isPositiveInteger(raw.document_id) || typeof raw.title !== 'string') return null
  return { documentId: raw.document_id, title: raw.title }
}

function toMessage(raw) {
  if (
    !raw ||
    !isPositiveInteger(raw.id) ||
    !ROLES.includes(raw.role) ||
    typeof raw.content !== 'string'
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    role: raw.role,
    content: raw.content,
    // Nguồn chỉ có ở câu trả lời; bỏ qua mục sai dạng thay vì hiển thị nguồn đoán
    sources:
      raw.role === 'assistant' && Array.isArray(raw.sources)
        ? raw.sources.map(toSource).filter(Boolean)
        : [],
    createdAt: raw.created_at ?? null,
  }
}

function toConversation(raw) {
  if (
    !raw ||
    !isPositiveInteger(raw.id) ||
    typeof raw.title !== 'string' ||
    !raw.course ||
    !isPositiveInteger(raw.course.id)
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: raw.id,
    title: raw.title,
    course: {
      id: raw.course.id,
      title: typeof raw.course.title === 'string' ? raw.course.title : '',
    },
    startedAt: raw.started_at ?? null,
    updatedAt: raw.updated_at ?? null,
    messagesCount: Number.isInteger(raw.messages_count) ? raw.messages_count : null,
    messages: Array.isArray(raw.messages) ? raw.messages.map(toMessage) : undefined,
  }
}

export async function listConversations() {
  const { data: body } = await http.get(STUDENT_CHAT_ENDPOINT)
  if (!Array.isArray(body?.data)) throw new InvalidResponseError()
  return body.data.map(toConversation)
}

export async function getConversation(id) {
  const { data: body } = await http.get(`${STUDENT_CHAT_ENDPOINT}/${encodeURIComponent(id)}`)
  const conversation = toConversation(body?.data)
  if (String(conversation.id) !== String(id) || !conversation.messages) {
    throw new InvalidResponseError()
  }
  return conversation
}

export async function createConversation({ courseId, title = '' }) {
  const payload = { course_id: courseId }
  const trimmed = title.trim().slice(0, CHAT_TITLE_MAX_LENGTH)
  if (trimmed) payload.title = trimmed
  const { data: body } = await http.post(STUDENT_CHAT_ENDPOINT, payload)
  return toConversation(body?.data)
}

/**
 * Gửi câu hỏi; chỉ trả về khi máy chủ đã lưu CẶP tin nhắn (câu hỏi + câu trả lời).
 * @returns {Promise<{ userMessage: object, assistantMessage: object, contextFound: boolean }>}
 */
export async function sendMessage(conversationId, content) {
  const { data: body } = await http.post(
    `${STUDENT_CHAT_ENDPOINT}/${encodeURIComponent(conversationId)}/messages`,
    { content },
    { timeout: CHAT_SEND_TIMEOUT_MS },
  )
  const data = body?.data
  const userMessage = toMessage(data?.user_message)
  const assistantMessage = toMessage(data?.assistant_message)
  if (userMessage.role !== 'user' || assistantMessage.role !== 'assistant') {
    throw new InvalidResponseError()
  }
  return { userMessage, assistantMessage, contextFound: data.context_found === true }
}

const CHAT_ERROR_MESSAGES = Object.freeze({
  ai_not_configured: 'Trợ lý AI chưa được cấu hình trên máy chủ. Vui lòng liên hệ quản trị viên.',
  ai_timeout: 'Trợ lý AI phản hồi quá lâu. Câu hỏi chưa được lưu, bạn hãy thử gửi lại.',
  ai_provider_busy: 'Trợ lý AI đang quá tải. Câu hỏi chưa được lưu, bạn hãy thử lại sau ít phút.',
  ai_provider_error:
    'Trợ lý AI tạm thời không trả lời được. Câu hỏi chưa được lưu, bạn hãy thử lại.',
  ai_invalid_output:
    'Trợ lý AI trả về câu trả lời không hợp lệ. Câu hỏi chưa được lưu, bạn hãy hỏi lại.',
  chat_enrollment_required: 'Bạn cần đăng ký khóa học này để hỏi trợ lý AI về học liệu của khóa.',
})

/**
 * Lỗi API → { kind, status, code, message, fieldErrors } với thông điệp tiếng Việt cho các mã lỗi của trợ lý AI.
 * Không bao giờ hiển thị nội dung lỗi thô của máy chủ/provider.
 */
export function normalizeChatApiError(error) {
  const apiError = normalizeApiError(error)
  if (apiError.code && CHAT_ERROR_MESSAGES[apiError.code]) {
    return { ...apiError, message: CHAT_ERROR_MESSAGES[apiError.code] }
  }
  if (apiError.kind === 'network' && error?.code === 'ECONNABORTED') {
    return {
      ...apiError,
      message:
        'Chưa nhận được phản hồi từ máy chủ. Vui lòng tải lại cuộc trò chuyện để kiểm tra câu trả lời trước khi gửi lại.',
    }
  }
  if (apiError.status === 404) {
    return { ...apiError, message: 'Không tìm thấy cuộc trò chuyện hoặc khóa học.' }
  }
  if (apiError.kind === 'rate_limited') {
    return { ...apiError, message: 'Bạn đang hỏi quá nhanh. Vui lòng chờ một phút rồi thử lại.' }
  }
  return apiError
}
