import { InvalidResponseError } from './apiError'
import http, { ensureCsrfCookie } from './http'

/**
 * Hợp đồng API xác thực với Laravel backend (backend/routes/api.php, tiền tố VITE_API_BASE_URL = .../api):
 *
 *   GET  /sanctum/csrf-cookie   → 204, đặt cookie XSRF-TOKEN (gốc backend, không có /api)
 *   POST /auth/register         { full_name, email, password, password_confirmation, terms_accepted }
 *                               → 201 { data: Student }  (đồng thời tạo phiên đăng nhập)
 *   POST /auth/login            { email, password, remember } → 200 { data: Student }
 *   POST /auth/logout           → 200 { message }
 *   GET  /auth/me               → 200 { data: Student } | 401 khi chưa đăng nhập
 *
 *   Student = { id, full_name, email }
 *   Lỗi validation: 422 { message, errors: { field: [message] } }
 *   Sai email/mật khẩu: 422 với errors.email. Đăng nhập sai quá nhiều lần: 429 với errors.email.
 *
 * Mật khẩu chỉ được gửi tới backend để xác thực/hash; frontend không lưu lại.
 */
export const AUTH_ENDPOINTS = {
  me: '/auth/me',
  login: '/auth/login',
  register: '/auth/register',
  logout: '/auth/logout',
}

/** Tên field API → tên field trong form giao diện */
export const AUTH_FIELD_MAP = {
  full_name: 'fullName',
  email: 'email',
  password: 'password',
  password_confirmation: 'passwordConfirmation',
  terms_accepted: 'termsAccepted',
  remember: 'remember',
}

const SESSION_CHECK_TIMEOUT = 10000

/**
 * Chuyển dữ liệu sinh viên từ JSON của API sang dạng dùng trong frontend.
 * `body` là JSON server trả về (response.data của Axios); thông tin sinh viên nằm trong body.data.
 */
function toStudent(body) {
  const student = body?.data
  if (!student || student.id == null || typeof student.email !== 'string') {
    throw new InvalidResponseError()
  }
  return {
    id: student.id,
    fullName: typeof student.full_name === 'string' ? student.full_name : '',
    email: student.email,
  }
}

export async function fetchCurrentUser() {
  const response = await http.get(AUTH_ENDPOINTS.me, {
    skipAuthRedirect: true,
    timeout: SESSION_CHECK_TIMEOUT,
  })
  return toStudent(response.data)
}

export async function login({ email, password, remember }) {
  await ensureCsrfCookie()
  const response = await http.post(
    AUTH_ENDPOINTS.login,
    { email: email.trim(), password, remember: Boolean(remember) },
    { skipAuthRedirect: true },
  )
  return toStudent(response.data)
}

export async function register({ fullName, email, password, passwordConfirmation, termsAccepted }) {
  await ensureCsrfCookie()
  const response = await http.post(
    AUTH_ENDPOINTS.register,
    {
      full_name: fullName.trim(),
      email: email.trim(),
      password,
      password_confirmation: passwordConfirmation,
      terms_accepted: termsAccepted === true,
    },
    { skipAuthRedirect: true },
  )
  return toStudent(response.data)
}

export async function logout() {
  await http.post(AUTH_ENDPOINTS.logout, null, { skipAuthRedirect: true })
}
