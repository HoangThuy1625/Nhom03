/**
 * Chuẩn hóa lỗi từ Axios/Laravel thành dạng giao diện dùng được.
 * Không bao giờ hiển thị stack trace hay thông tin nội bộ từ server.
 *
 * @typedef {Object} ApiError
 * @property {'network'|'validation'|'unauthorized'|'forbidden'|'session_expired'|'rate_limited'|'server'|'invalid_response'|'unknown'} kind
 * @property {number} status
 * @property {string} message
 * @property {string|null} code  mã lỗi máy do backend trả (vd: 'mail_not_configured', 'reset_token_invalid')
 * @property {Record<string, string>} fieldErrors  key theo tên field phía giao diện
 */

const DEFAULT_MESSAGES = {
  network:
    'Không thể kết nối tới máy chủ. Hệ thống xác thực (Laravel API) chưa sẵn sàng hoặc kết nối mạng đang gián đoạn.',
  validation: 'Dữ liệu chưa hợp lệ. Vui lòng kiểm tra lại các trường được đánh dấu.',
  unauthorized: 'Bạn cần đăng nhập để tiếp tục.',
  forbidden: 'Bạn không có quyền thực hiện thao tác này.',
  session_expired: 'Phiên làm việc đã hết hạn. Vui lòng tải lại trang và thử lại.',
  rate_limited: 'Bạn thao tác quá nhiều lần. Vui lòng thử lại sau ít phút.',
  server: 'Máy chủ đang gặp sự cố. Vui lòng thử lại sau.',
  invalid_response: 'Máy chủ trả về dữ liệu không đúng định dạng.',
  unknown: 'Đã xảy ra lỗi không xác định. Vui lòng thử lại.',
}

export class InvalidResponseError extends Error {
  constructor() {
    super('invalid_response')
    this.name = 'InvalidResponseError'
  }
}

function kindFromStatus(status) {
  if (status === 401) return 'unauthorized'
  if (status === 403) return 'forbidden'
  if (status === 419) return 'session_expired'
  if (status === 422) return 'validation'
  if (status === 429) return 'rate_limited'
  if (status >= 500) return 'server'
  return 'unknown'
}

/**
 * @param {unknown} error
 * @param {Record<string, string>} [fieldMap]  tên field API → tên field giao diện
 * @returns {ApiError}
 */
export function normalizeApiError(error, fieldMap = {}) {
  if (error instanceof InvalidResponseError) {
    return {
      kind: 'invalid_response',
      status: 0,
      message: DEFAULT_MESSAGES.invalid_response,
      code: null,
      fieldErrors: {},
    }
  }

  const response = error?.response
  if (!response) {
    return {
      kind: 'network',
      status: 0,
      message: DEFAULT_MESSAGES.network,
      code: null,
      fieldErrors: {},
    }
  }

  const kind = kindFromStatus(response.status)
  const fieldErrors = {}

  // 422 (validation) và 429 (đăng nhập sai quá nhiều lần) đều có thể kèm lỗi theo từng field
  const hasFieldErrors = kind === 'validation' || kind === 'rate_limited'
  if (hasFieldErrors && response.data?.errors && typeof response.data.errors === 'object') {
    for (const [apiField, messages] of Object.entries(response.data.errors)) {
      const message = Array.isArray(messages) ? messages[0] : messages
      if (typeof message === 'string') fieldErrors[fieldMap[apiField] ?? apiField] = message
    }
  }

  // Chỉ dùng message của server cho lỗi validation (thông điệp nghiệp vụ, đã được backend kiểm soát)
  const serverMessage = kind === 'validation' ? response.data?.message : null

  // Chỉ nhận mã lỗi dạng định danh ngắn; giao diện tự chọn thông điệp tương ứng
  const code =
    typeof response.data?.code === 'string' && /^[a-z_]{1,64}$/.test(response.data.code)
      ? response.data.code
      : null

  return {
    kind,
    status: response.status,
    message:
      typeof serverMessage === 'string' && serverMessage ? serverMessage : DEFAULT_MESSAGES[kind],
    code,
    fieldErrors,
  }
}
