import { ensureCsrfCookie, hasSessionCookie } from './http'

/**
 * Request thay đổi dữ liệu cần cookie XSRF-TOKEN (Sanctum SPA); chỉ lấy lại khi cookie chưa có/đã hết hạn.
 * Dùng chung cho các service mới (không thay đổi cấu hình base URL, credentials, CSRF của http.js).
 */
export async function ensureCsrf() {
  if (!hasSessionCookie()) await ensureCsrfCookie()
}
