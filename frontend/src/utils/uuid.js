/**
 * UUID v4 cho mã lượt nộp quiz (client_attempt_token) – chỉ dùng nguồn ngẫu nhiên an toàn của trình duyệt.
 *
 * - Ưu tiên crypto.randomUUID() (chỉ có trong secure context: https hoặc localhost).
 * - Không có → tự dựng UUID v4 từ crypto.getRandomValues() (có cả ngoài secure context).
 * - Không có cả hai → ném lỗi; KHÔNG BAO GIỜ dùng Math.random hay tạo token giả.
 */
export class SecureRandomUnavailableError extends Error {
  constructor() {
    super('Trình duyệt không hỗ trợ tạo mã ngẫu nhiên an toàn (Web Crypto).')
    this.name = 'SecureRandomUnavailableError'
  }
}

/**
 * @param {Crypto | undefined} [cryptoApi]  cho phép truyền vào để kiểm thử; mặc định globalThis.crypto
 * @returns {string} UUID v4 chữ thường
 */
export function createUuidV4(cryptoApi = globalThis.crypto) {
  if (typeof cryptoApi?.randomUUID === 'function') {
    return cryptoApi.randomUUID().toLowerCase()
  }
  if (typeof cryptoApi?.getRandomValues !== 'function') {
    throw new SecureRandomUnavailableError()
  }

  const bytes = cryptoApi.getRandomValues(new Uint8Array(16))
  bytes[6] = (bytes[6] & 0x0f) | 0x40 // phiên bản 4
  bytes[8] = (bytes[8] & 0x3f) | 0x80 // biến thể RFC 4122
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}
