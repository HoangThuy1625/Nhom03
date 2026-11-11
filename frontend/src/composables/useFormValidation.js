import { nextTick, reactive, watch } from 'vue'

/** Đưa focus tới field lỗi đầu tiên trong form (hỗ trợ người dùng bàn phím/trình đọc màn hình) */
export async function focusFirstInvalidField(formElement) {
  await nextTick()
  formElement?.querySelector('[aria-invalid="true"], [data-invalid="true"] button')?.focus()
}

/**
 * Quản lý lỗi validation cho form.
 * Lỗi hiển thị sau khi field bị rời khỏi (blur) hoặc khi submit; sau đó tự cập nhật theo giá trị mới.
 *
 * @param {Record<string, unknown>} values  object reactive chứa giá trị form
 * @param {Record<string, (value: unknown, values: object) => string>} rules
 */
export function useFormValidation(values, rules) {
  const fields = Object.keys(rules)
  const errors = reactive(Object.fromEntries(fields.map((field) => [field, ''])))
  const touched = reactive(Object.fromEntries(fields.map((field) => [field, false])))

  function validateField(field) {
    errors[field] = rules[field](values[field], values)
    return !errors[field]
  }

  function touch(field) {
    touched[field] = true
    // Rời khỏi field mà chưa sửa gì thì giữ nguyên lỗi server (vd: "Email đã được sử dụng")
    if (!serverErrorFields.has(field)) validateField(field)
  }

  function validateAll() {
    serverErrorFields.clear()
    fields.forEach((field) => {
      touched[field] = true
      validateField(field)
    })
    return fields.every((field) => !errors[field])
  }

  // Field đang hiển thị lỗi từ server (vd: "Email đã được sử dụng"); giữ lỗi đến khi chính field đó đổi
  const serverErrorFields = new Set()

  /**
   * Gán lỗi trả về từ server (đã chuẩn hóa tên field).
   * @returns {string[]} các thông báo không gắn được vào field nào – cần hiển thị ở thông báo chung
   */
  function setFieldErrors(fieldErrors) {
    const unmatchedMessages = []
    for (const [field, message] of Object.entries(fieldErrors)) {
      if (field in errors) {
        errors[field] = message
        touched[field] = true
        serverErrorFields.add(field)
      } else {
        unmatchedMessages.push(message)
      }
    }
    return unmatchedMessages
  }

  const snapshot = () =>
    Object.fromEntries(fields.map((field) => [field, JSON.stringify(values[field])]))
  let previousValues = snapshot()

  // Field đã chạm thì kiểm tra lại mỗi khi form thay đổi (vd: xác nhận mật khẩu khi đổi mật khẩu),
  // trừ field đang giữ lỗi từ server mà giá trị của chính nó chưa đổi
  watch(
    values,
    () => {
      const currentValues = snapshot()
      fields.forEach((field) => {
        if (currentValues[field] !== previousValues[field]) serverErrorFields.delete(field)
      })
      previousValues = currentValues

      fields.forEach((field) => {
        if (touched[field] && !serverErrorFields.has(field)) validateField(field)
      })
    },
    { deep: true },
  )

  return { errors, touched, touch, validateAll, setFieldErrors }
}
