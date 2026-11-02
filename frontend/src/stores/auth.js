import { computed, ref } from 'vue'
import { defineStore } from 'pinia'

import * as authService from '@/services/authService'
import { hasSessionCookie } from '@/services/http'

/**
 * Trạng thái phiên đăng nhập của sinh viên.
 *
 * status:
 *  - 'unknown'       chưa kiểm tra phiên với server
 *  - 'authenticated' server đã xác nhận phiên (GET /auth/me hoặc đăng nhập/đăng ký thành công)
 *  - 'guest'         chưa đăng nhập, phiên hết hạn hoặc không kiểm tra được với server
 *
 * Chỉ dữ liệu do server trả về mới chuyển trạng thái sang 'authenticated'. Store không lưu
 * mật khẩu, không lưu token và không ghi gì vào localStorage – tải lại trang sẽ hỏi lại server.
 */
export const useAuthStore = defineStore('auth', () => {
  const user = ref(null)
  const status = ref('unknown')
  /** Lý do lần kiểm tra phiên gần nhất thất bại vì lỗi kết nối (không phải vì chưa đăng nhập) */
  const sessionCheckFailed = ref(false)

  const isAuthenticated = computed(() => status.value === 'authenticated' && user.value !== null)

  let sessionCheck = null

  function setAuthenticatedUser(student) {
    user.value = student
    status.value = 'authenticated'
    sessionCheckFailed.value = false
  }

  function clearSession() {
    user.value = null
    status.value = 'guest'
  }

  /** Kiểm tra phiên với server đúng một lần cho mỗi lần tải ứng dụng. */
  async function ensureSession() {
    if (status.value !== 'unknown') return
    if (!hasSessionCookie()) {
      clearSession()
      return
    }

    sessionCheck ??= authService
      .fetchCurrentUser()
      .then(setAuthenticatedUser)
      .catch((error) => {
        sessionCheckFailed.value = !error?.response
        clearSession()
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
    ensureSession,
    login,
    register,
    logout,
    clearSession,
  }
})
