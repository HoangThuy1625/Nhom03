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
    validateField(field)
  }

  function validateAll() {
    fields.forEach((field) => {
      touched[field] = true
      validateField(field)
    })
    return fields.every((field) => !errors[field])
  }

  /** Gán lỗi trả về từ server (đã chuẩn hóa tên field) */
  function setFieldErrors(fieldErrors) {
    for (const [field, message] of Object.entries(fieldErrors)) {
      if (field in errors) {
        errors[field] = message
        touched[field] = true
      }
    }
  }

  // Field đã chạm thì kiểm tra lại mỗi khi giá trị thay đổi (vd: xác nhận mật khẩu khi đổi mật khẩu)
  watch(
    values,
    () => {
      fields.forEach((field) => {
        if (touched[field]) validateField(field)
      })
    },
    { deep: true },
  )

  return { errors, touched, touch, validateAll, setFieldErrors }
}
