import { computed, ref } from 'vue'
import { defineStore } from 'pinia'

import * as authService from '@/services/authService'
import { hasSessionCookie } from '@/services/http'
import { homeRouteFor } from '@/utils/roles'

/**
 * Trạng thái phiên đăng nhập (sinh viên hoặc quản trị viên).
 *
 * status:
 *  - 'unknown'       chưa kiểm tra phiên với server
 *  - 'authenticated' server đã xác nhận phiên (GET /auth/me hoặc đăng nhập/đăng ký thành công)
 *  - 'guest'         chưa đăng nhập, phiên hết hạn hoặc không kiểm tra được với server
 *
 * user = { id, fullName, email, role } – chỉ lấy từ phản hồi của server. role ('student' | 'admin') chỉ dùng
 * để điều hướng giao diện; mọi API vẫn được backend kiểm tra quyền.
 * Chỉ dữ liệu do server trả về mới chuyển trạng thái sang 'authenticated'. Store không lưu
 * mật khẩu, không lưu token và không ghi gì vào localStorage – tải lại trang sẽ hỏi lại server.
 */
export const useAuthStore = defineStore('auth', () => {
  const user = ref(null)
  const status = ref('unknown')
  /** Lần kiểm tra phiên gần nhất thất bại vì lỗi kết nối (không phải vì chưa đăng nhập) */
  const sessionCheckFailed = ref(false)

  const isAuthenticated = computed(() => status.value === 'authenticated' && user.value !== null)
  const role = computed(() => (isAuthenticated.value ? user.value.role : null))
  const isAdmin = computed(() => role.value === 'admin')
  const isStudent = computed(() => role.value === 'student')
  /** Trang chính sau đăng nhập theo vai trò */
  const homeRoute = computed(() => homeRouteFor(role.value))

  let sessionCheck = null
  /** 'guest' đã được server xác nhận (401 hoặc vừa đăng xuất), không chỉ suy ra từ việc thiếu cookie */
  let guestConfirmedByServer = false

  function setAuthenticatedUser(authenticatedUser) {
    user.value = authenticatedUser
    status.value = 'authenticated'
    sessionCheckFailed.value = false
  }

  /** @param {boolean} confirmedByServer server đã xác nhận không còn phiên đăng nhập */
  function clearSession(confirmedByServer = true) {
    user.value = null
    status.value = 'guest'
    guestConfirmedByServer = confirmedByServer
  }

  /**
   * Khôi phục phiên đăng nhập khi tải lại trang.
   *
   * Không có cookie XSRF-TOKEN thì gần như chắc chắn chưa đăng nhập, nên trang công khai bỏ qua request.
   * Trang cần đăng nhập (verifyWithServer) luôn hỏi GET /auth/me một lần: cookie "Ghi nhớ đăng nhập"
   * của Laravel sống lâu hơn cookie XSRF-TOKEN, nên thiếu XSRF-TOKEN chưa chắc đã hết phiên.
   */
  async function ensureSession({ verifyWithServer = false } = {}) {
    if (status.value === 'authenticated') return
    if (status.value === 'guest' && (guestConfirmedByServer || !verifyWithServer)) return

    if (!verifyWithServer && !hasSessionCookie()) {
      clearSession(false)
      return
    }

    sessionCheck ??= authService
      .fetchCurrentUser()
      .then(setAuthenticatedUser)
      .catch((error) => {
        const serverResponded = Boolean(error?.response)
        sessionCheckFailed.value = !serverResponded
        clearSession(serverResponded)
      })
      .finally(() => {
        sessionCheck = null
      })

    await sessionCheck
  }

  async function login(credentials) {
    setAuthenticatedUser(await authService.login(credentials))
  }

  async function register(payload) {
    setAuthenticatedUser(await authService.register(payload))
  }

  async function logout() {
    try {
      await authService.logout()
    } catch {
      // Dù server không phản hồi, phía trình duyệt vẫn kết thúc phiên
    } finally {
      clearSession()
    }
  }

  return {
    user,
    status,
    sessionCheckFailed,
    isAuthenticated,
    role,
    isAdmin,
    isStudent,
    homeRoute,
    ensureSession,
    login,
    register,
    logout,
    clearSession,
  }
})
