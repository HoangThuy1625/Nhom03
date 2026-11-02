/**
 * Quy tắc validation phía giao diện cho form đăng nhập/đăng ký.
 * Backend Laravel vẫn phải validate lại toàn bộ – đây chỉ là phản hồi sớm cho người dùng.
 * Mỗi hàm trả về thông báo lỗi, hoặc chuỗi rỗng khi hợp lệ.
 */

export const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
export const PASSWORD_MIN_LENGTH = 8
// bcrypt của Laravel chỉ dùng 72 byte đầu; giới hạn an toàn cho cả ký tự nhiều byte
export const PASSWORD_MAX_LENGTH = 64
export const NAME_MIN_LENGTH = 2
export const NAME_MAX_LENGTH = 100

export function validateEmail(value) {
  const email = (value ?? '').trim()
  if (!email) return 'Vui lòng nhập email.'
  if (email.length > 255) return 'Email không được vượt quá 255 ký tự.'
  if (!EMAIL_PATTERN.test(email)) return 'Email không đúng định dạng (vd: ten@example.com).'
  return ''
}

export function validateLoginPassword(value) {
  if (!value) return 'Vui lòng nhập mật khẩu.'
  return ''
}

export function validateFullName(value) {
  const name = (value ?? '').trim()
  if (!name) return 'Vui lòng nhập họ và tên.'
  if (name.length < NAME_MIN_LENGTH) return `Họ và tên phải có ít nhất ${NAME_MIN_LENGTH} ký tự.`
  if (name.length > NAME_MAX_LENGTH)
    return `Họ và tên không được vượt quá ${NAME_MAX_LENGTH} ký tự.`
  return ''
}

export function validateNewPassword(value) {
  const password = value ?? ''
  if (!password) return 'Vui lòng nhập mật khẩu.'
  if (password.length < PASSWORD_MIN_LENGTH)
    return `Mật khẩu phải có ít nhất ${PASSWORD_MIN_LENGTH} ký tự.`
  if (password.length > PASSWORD_MAX_LENGTH)
    return `Mật khẩu không được vượt quá ${PASSWORD_MAX_LENGTH} ký tự.`
  if (!/[A-Z]/.test(password)) return 'Mật khẩu cần có ít nhất một chữ hoa.'
  if (!/[0-9]/.test(password)) return 'Mật khẩu cần có ít nhất một chữ số.'
  return ''
}

export function validatePasswordConfirmation(value, values) {
  if (!value) return 'Vui lòng nhập lại mật khẩu.'
  if (value !== values.password) return 'Mật khẩu xác nhận không khớp.'
  return ''
}

export function validateLearningGoals(value) {
  if (!Array.isArray(value) || value.length === 0)
    return 'Vui lòng chọn ít nhất một mục tiêu học tập.'
  return ''
}

export function validateTermsAccepted(value) {
  if (value !== true) return 'Bạn cần đồng ý với điều khoản để tạo tài khoản.'
  return ''
}
