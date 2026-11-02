/**
 * Chỉ chấp nhận đường dẫn nội bộ cho tham số ?redirect=, tránh lỗ hổng open redirect
 * (vd: ?redirect=//evil.com hoặc ?redirect=https://evil.com).
 * @param {unknown} value
 * @returns {string|null}
 */
export function getSafeRedirect(value) {
  if (typeof value !== 'string') return null
  if (!value.startsWith('/') || value.startsWith('//') || value.startsWith('/\\')) return null
  return value
}
