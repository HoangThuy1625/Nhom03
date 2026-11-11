import { useAuthStore } from '@/stores/auth'
import { getSafeRedirect } from '@/utils/redirect'

/**
 * - requiresAuth: chỉ vào được khi server đã xác nhận phiên; nếu không → /login?redirect=...
 * - guestOnly: sinh viên đã đăng nhập được chuyển về /dashboard (hoặc trang redirect hợp lệ)
 */
export function installAuthGuard(router) {
  router.beforeEach(async (to) => {
    if (!to.meta.requiresAuth && !to.meta.guestOnly) return true

    const authStore = useAuthStore()
    // Trang cần đăng nhập luôn được server xác nhận phiên (kể cả khi chỉ còn cookie "ghi nhớ đăng nhập")
    await authStore.ensureSession({ verifyWithServer: Boolean(to.meta.requiresAuth) })

    if (to.meta.requiresAuth && !authStore.isAuthenticated) {
      return { name: 'login', query: { redirect: to.fullPath } }
    }

    if (to.meta.guestOnly && authStore.isAuthenticated) {
      return getSafeRedirect(to.query.redirect) ?? { name: 'dashboard' }
    }

    return true
  })
}
