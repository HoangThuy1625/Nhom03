import axios from 'axios'

/**
 * HTTP client dùng chung, chỉ gọi tới Laravel REST API.
 * Frontend KHÔNG gọi OpenAI và KHÔNG chứa API key/secret – mọi xử lý AI nằm ở backend.
 *
 * Xác thực theo mô hình Laravel Sanctum SPA: phiên đăng nhập nằm trong cookie httpOnly do Laravel
 * cấp, trình duyệt tự gửi kèm (withCredentials). Frontend không lưu token hay mật khẩu.
 * Backend cần bật CORS `supports_credentials` và khai báo domain frontend trong SANCTUM_STATEFUL_DOMAINS.
 */
// Mặc định khớp .env.example; nếu thiếu, request sẽ rơi vào chính dev server Vite và trả về HTML
const DEFAULT_API_BASE_URL = 'http://localhost:8000/api'

const http = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || DEFAULT_API_BASE_URL,
  timeout: 30000,
  withCredentials: true,
  // Gửi header X-XSRF-TOKEN từ cookie XSRF-TOKEN kể cả khi API khác cổng với frontend
  withXSRFToken: true,
  headers: {
    Accept: 'application/json',
    // Để Laravel trả lỗi dạng JSON thay vì chuyển hướng HTML
    'X-Requested-With': 'XMLHttpRequest',
  },
})

/** Tên cookie CSRF mà Laravel đặt (không phải cookie phiên, có thể đọc từ JavaScript). */
const XSRF_COOKIE_NAME = 'XSRF-TOKEN'

/**
 * Lấy cookie CSRF trước các request thay đổi trạng thái phiên (đăng nhập, đăng ký).
 * Endpoint nằm ở gốc backend, không nằm dưới tiền tố /api.
 */
export function ensureCsrfCookie() {
  const backendOrigin = new URL(http.defaults.baseURL ?? '/', window.location.origin).origin
  return http.get('/sanctum/csrf-cookie', { baseURL: backendOrigin, skipAuthRedirect: true })
}

/**
 * Cookie CSRF chỉ tồn tại sau khi backend đã từng tạo phiên. Không có cookie này thì chắc chắn
 * chưa đăng nhập, nên có thể bỏ qua request kiểm tra phiên. Đây chỉ là tối ưu: khi có cookie,
 * server vẫn là bên duy nhất quyết định người dùng đã xác thực hay chưa.
 */
export function hasSessionCookie() {
  return document.cookie
    .split(';')
    .some((cookie) => cookie.trim().startsWith(`${XSRF_COOKIE_NAME}=`))
}

let unauthorizedHandler = null

/** Đăng ký hành động khi server báo phiên hết hạn (401/419) ở các request thông thường. */
export function onUnauthorized(handler) {
  unauthorizedHandler = handler
}

http.interceptors.response.use(
  (response) => response,
  (error) => {
    const status = error.response?.status
    if ((status === 401 || status === 419) && !error.config?.skipAuthRedirect) {
      unauthorizedHandler?.()
    }
    return Promise.reject(error)
  },
)

export default http
