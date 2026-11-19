import http from './http'

/**
 * API khu vực quản trị (backend: middleware auth:sanctum + role:admin).
 *
 *   GET /admin/access → 200 { data: { role: 'admin' } } | 401 | 403 { code: 'forbidden' }
 */
export const ADMIN_ENDPOINTS = {
  access: '/admin/access',
}

/** Xác nhận từ phía server rằng người dùng hiện tại được vào khu vực quản trị. */
export async function confirmAdminAccess() {
  const { data: body } = await http.get(ADMIN_ENDPOINTS.access)
  return body?.data?.role === 'admin'
}
