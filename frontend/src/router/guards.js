import { useAuthStore } from '@/stores/auth'
import { isRouteAllowedForRole, resolvePostLoginTarget } from '@/utils/roles'

/**
 * - requiresAuth: chỉ vào được khi server đã xác nhận phiên; nếu không → /login?redirect=...
 * - meta.role: sai vai trò → trang 403 (không lộ nội dung trang). Backend vẫn kiểm tra quyền ở mọi API.
 * - guestOnly: người đã đăng nhập được chuyển về trang redirect hợp lệ hoặc trang chính theo vai trò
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

    if (to.meta.requiresAuth && !isRouteAllowedForRole(to, authStore.role)) {
      return { name: 'forbidden', replace: true }
    }

    if (to.meta.guestOnly && authStore.isAuthenticated) {
      return resolvePostLoginTarget(router, to.query.redirect, authStore.role)
    }

    return true
  })
}
