import { normalizeApiError } from './apiError'

/**
 * Chuẩn hóa lỗi của các API khóa học / học liệu / quiz (khu vực quản trị) – mở rộng normalizeApiError, không đổi nó.
 *
 * - Lỗi nghiệp vụ có mã (vd: course_structure_locked, course_not_publishable, course_material_last_active,
 *   course_quiz_already_linked, content_not_ready) mang `message` tiếng Việt do backend kiểm soát → hiển thị nguyên văn,
 *   kể cả khi là 409/404/500 (normalizeApiError chỉ dùng message server cho 422).
 * - 404 không có mã → thông báo do nơi gọi cung cấp (không hiển thị message mặc định của framework).
 * - Quá thời gian chờ → thông báo riêng.
 * - Giữ `failedConditions` (failed_conditions) để hiển thị từng điều kiện chưa đạt.
 *
 * @param {unknown} error
 * @param {{ fieldMap?: Record<string, string>, notFoundMessage?: string }} [options]
 * @returns {import('./apiError').ApiError & {
 *   failedConditions: Array<{ code: string, message: string, quizId: number|null }>,
 *   isNotFound: boolean, isTimeout: boolean }}
 */
export function normalizeCourseApiError(error, { fieldMap = {}, notFoundMessage = '' } = {}) {
  const base = normalizeApiError(error, fieldMap)
  const data = error?.response?.data
  let message = base.message

  const isTimeout = !error?.response && error?.code === 'ECONNABORTED'
  if (isTimeout) {
    message = 'Máy chủ phản hồi quá lâu. Vui lòng kiểm tra lại dữ liệu rồi thử lại.'
  } else if (base.code && typeof data?.message === 'string' && data.message) {
    message = data.message
  } else if (base.status === 404) {
    message = notFoundMessage || 'Không tìm thấy dữ liệu yêu cầu. Dữ liệu có thể đã bị xóa.'
  } else if (base.status === 409) {
    message = 'Dữ liệu đã thay đổi. Vui lòng tải lại trang và thử lại.'
  }

  const failedConditions = Array.isArray(data?.failed_conditions)
    ? data.failed_conditions
        .filter((item) => item && typeof item.code === 'string')
        .map((item) => ({
          code: item.code,
          message: typeof item.message === 'string' ? item.message : item.code,
          quizId: Number.isInteger(item.quiz_id) ? item.quiz_id : null,
        }))
    : []

  return { ...base, message, failedConditions, isNotFound: base.status === 404, isTimeout }
}
