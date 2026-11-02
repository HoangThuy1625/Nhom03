import { InvalidResponseError } from './apiError'
import http, { ensureCsrfCookie } from './http'

/**
 * Hợp đồng API xác thực mà Laravel backend cần triển khai (tiền tố VITE_API_BASE_URL, vd: /api):
 *
 *   GET  /sanctum/csrf-cookie   → 204, đặt cookie XSRF-TOKEN
 *   POST /auth/register         { name, email, password, password_confirmation, learning_goals[], terms_accepted }
 *                               → 201 { data: Student }  (đồng thời tạo phiên đăng nhập)
 *   POST /auth/login            { email, password, remember } → 200 { data: Student }
 *   POST /auth/logout           → 204
 *   GET  /auth/me               → 200 { data: Student } | 401 khi chưa đăng nhập
 *
 *   Student = { id, name, email, learning_goals: string[] }
 *   Lỗi validation: 422 { message, errors: { field: [message] } }
 *   Sai email/mật khẩu: 422 với errors.email (theo chuẩn Laravel).
 *
 * Mật khẩu chỉ được gửi một lần qua HTTPS tới backend để hash; frontend không lưu lại.
 */
export const AUTH_ENDPOINTS = {
  me: '/auth/me',
  login: '/auth/login',
  register: '/auth/register',
  logout: '/auth/logout',
}

/** Tên field API → tên field trong form giao diện */
export const AUTH_FIELD_MAP = {
  password_confirmation: 'passwordConfirmation',
  learning_goals: 'learningGoals',
  terms_accepted: 'termsAccepted',
}

const SESSION_CHECK_TIMEOUT = 10000

/** Kiểm tra và chuyển dữ liệu sinh viên từ API sang dạng dùng trong frontend. */
function toStudent(payload) {
  const student = payload?.data
  if (!student || student.id == null || typeof student.email !== 'string') {
    throw new InvalidResponseError()
  }
  return {
    id: student.id,
    name: typeof student.name === 'string' ? student.name : '',
    email: student.email,
    learningGoals: Array.isArray(student.learning_goals) ? student.learning_goals : [],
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
    { email: email.trim(), password, remember },
    { skipAuthRedirect: true },
  )
  return toStudent(response.data)
}

export async function register({
  name,
  email,
  password,
  passwordConfirmation,
  learningGoals,
  termsAccepted,
}) {
  await ensureCsrfCookie()
  const response = await http.post(
    AUTH_ENDPOINTS.register,
    {
      name: name.trim(),
      email: email.trim(),
      password,
      password_confirmation: passwordConfirmation,
      learning_goals: learningGoals,
      terms_accepted: termsAccepted,
    },
    { skipAuthRedirect: true },
  )
  return toStudent(response.data)
}

export async function logout() {
  await http.post(AUTH_ENDPOINTS.logout, null, { skipAuthRedirect: true })
}
