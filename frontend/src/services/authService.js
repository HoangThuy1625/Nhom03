import { InvalidResponseError } from './apiError'
import http, { ensureCsrfCookie } from './http'

/**
 * Hợp đồng API xác thực với Laravel backend (backend/routes/api.php, tiền tố VITE_API_BASE_URL = .../api):
 *
 *   GET  /sanctum/csrf-cookie   → 204, đặt cookie XSRF-TOKEN (gốc backend, không có /api)
 *   POST /auth/register         { full_name, email, password, password_confirmation, terms_accepted }
 *                               → 201 { data: User }  (đồng thời tạo phiên đăng nhập; luôn là sinh viên)
 *   POST /auth/login            { email, password, remember } → 200 { data: User }
 *   POST /auth/logout           → 200 { message }
 *   GET  /auth/me               → 200 { data: User } | 401 khi chưa đăng nhập
 *   POST /auth/forgot-password  { email } → 200 { message } (giống nhau dù email có tồn tại hay không)
 *                               | 503 { code: 'mail_not_configured' } khi máy chủ chưa cấu hình gửi email
 *   POST /auth/reset-password   { token, email, password, password_confirmation }
 *                               → 200 { message } | 422 { code: 'reset_token_invalid' } | 422 { errors }
 *
 *   User = { id, full_name, email, role: 'student' | 'admin' }
 *   Lỗi validation: 422 { message, errors: { field: [message] } }
 *   Sai email/mật khẩu: 422 với errors.email. Đăng nhập sai quá nhiều lần: 429 với errors.email.
 *
 * Mật khẩu chỉ được gửi tới backend để xác thực/hash; frontend không lưu lại.
 * role chỉ dùng để điều hướng giao diện – quyền thật sự luôn được backend kiểm tra.
 */
export const AUTH_ENDPOINTS = {
  me: '/auth/me',
  login: '/auth/login',
  register: '/auth/register',
  logout: '/auth/logout',
  forgotPassword: '/auth/forgot-password',
  resetPassword: '/auth/reset-password',
}

export const USER_ROLES = Object.freeze(['student', 'admin'])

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
 * Chuyển dữ liệu người dùng từ JSON của API sang dạng dùng trong frontend.
 * `body` là JSON server trả về (response.data của Axios); thông tin người dùng nằm trong body.data.
 * Vai trò lạ hoặc thiếu → coi là phản hồi không hợp lệ (không tự đoán quyền).
 */
function toUser(body) {
  const user = body?.data
  if (
    !user ||
    user.id == null ||
    typeof user.email !== 'string' ||
    !USER_ROLES.includes(user.role)
  ) {
    throw new InvalidResponseError()
  }
  return {
    id: user.id,
    fullName: typeof user.full_name === 'string' ? user.full_name : '',
    email: user.email,
    role: user.role,
  }
}

export async function fetchCurrentUser() {
  const response = await http.get(AUTH_ENDPOINTS.me, {
    skipAuthRedirect: true,
    timeout: SESSION_CHECK_TIMEOUT,
  })
  return toUser(response.data)
}

export async function login({ email, password, remember }) {
  await ensureCsrfCookie()
  const response = await http.post(
    AUTH_ENDPOINTS.login,
    { email: email.trim(), password, remember: Boolean(remember) },
    { skipAuthRedirect: true },
  )
  return toUser(response.data)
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
  return toUser(response.data)
}

export async function logout() {
  await http.post(AUTH_ENDPOINTS.logout, null, { skipAuthRedirect: true })
}

/**
 * Yêu cầu gửi email đặt lại mật khẩu. Trả về thông báo chung của server (không cho biết email có tồn tại).
 */
export async function requestPasswordReset(email) {
  await ensureCsrfCookie()
  const response = await http.post(
    AUTH_ENDPOINTS.forgotPassword,
    { email: email.trim() },
    { skipAuthRedirect: true },
  )
  return typeof response.data?.message === 'string' ? response.data.message : ''
}

/**
 * Đặt mật khẩu mới bằng token trong email. Token chỉ được gửi lên server, không lưu ở trình duyệt.
 */
export async function resetPassword({ token, email, password, passwordConfirmation }) {
  await ensureCsrfCookie()
  const response = await http.post(
    AUTH_ENDPOINTS.resetPassword,
    { token, email: email.trim(), password, password_confirmation: passwordConfirmation },
    { skipAuthRedirect: true },
  )
  return typeof response.data?.message === 'string' ? response.data.message : ''
}
