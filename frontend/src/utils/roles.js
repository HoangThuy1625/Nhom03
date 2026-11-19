import { getSafeRedirect } from './redirect'

/**
 * Điều hướng theo vai trò. Chỉ phục vụ giao diện: quyền thật sự luôn do backend kiểm tra.
 *
 * Route khai báo meta.role = 'student' | 'admin' để chỉ vai trò đó được vào.
 */
export const ROLE_HOME_ROUTE = Object.freeze({
  student: 'dashboard',
  admin: 'admin-home',
})

export const ROLE_LABELS = Object.freeze({
  student: 'Sinh viên',
  admin: 'Quản trị viên',
})

/** Trang chính của vai trò; vai trò lạ → trang chủ công khai */
export function homeRouteFor(role) {
  return { name: ROLE_HOME_ROUTE[role] ?? 'landing' }
}

/** Route (đã resolve) có cho phép vai trò này không */
export function isRouteAllowedForRole(route, role) {
  const required = route?.meta?.role
  return !required || required === role
}

/**
 * Đích đến sau khi đăng nhập/đăng ký: dùng ?redirect nếu là đường dẫn nội bộ hợp lệ, tồn tại và
 * vai trò được phép vào; nếu không → trang chính của vai trò.
 */
export function resolvePostLoginTarget(router, redirectQuery, role) {
  const redirect = getSafeRedirect(redirectQuery)
  if (redirect) {
    const target = router.resolve(redirect)
    const isKnownRoute = target.matched.length > 0 && target.name !== 'not-found'
    if (isKnownRoute && !target.meta.guestOnly && isRouteAllowedForRole(target, role)) {
      return redirect
    }
  }
  return homeRouteFor(role)
}
