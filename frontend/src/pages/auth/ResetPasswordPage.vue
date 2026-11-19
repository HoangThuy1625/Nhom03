<script setup>
import { computed, reactive, ref } from 'vue'
import { onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import BasePasswordInput from '@/components/base/BasePasswordInput.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import AuthPageShell from '@/components/features/auth/AuthPageShell.vue'
import { focusFirstInvalidField, useFormValidation } from '@/composables/useFormValidation'
import { normalizeApiError } from '@/services/apiError'
import { AUTH_FIELD_MAP, resetPassword } from '@/services/authService'
import {
  validateEmail,
  validateNewPassword,
  validatePasswordConfirmation,
} from '@/utils/authValidation'

const route = useRoute()
const router = useRouter()

// Liên kết trong email có dạng /reset-password?email=...#token=...
// Token nằm trong fragment nên trình duyệt không gửi nó lên máy chủ phục vụ frontend. Trang chỉ giữ token
// trong bộ nhớ rồi xóa fragment (và email) khỏi thanh địa chỉ ngay; không lưu vào localStorage/sessionStorage,
// không ghi ra console. Liên kết kiểu cũ (?token=...) không còn được hỗ trợ: token đó bị bỏ qua và trang
// báo liên kết không hợp lệ.
const RESET_TOKEN_PATTERN = /^[A-Za-z0-9._~-]{1,255}$/

/** Lấy token từ fragment "#token=..."; trả về '' nếu thiếu, trùng lặp hoặc sai định dạng. */
function readTokenFromHash(hash) {
  if (typeof hash !== 'string' || hash.length < 2) return ''
  const values = new URLSearchParams(hash.slice(1)).getAll('token')
  return values.length === 1 && RESET_TOKEN_PATTERN.test(values[0]) ? values[0] : ''
}

const hasLinkData = (location) => Boolean(location.hash) || Object.keys(location.query).length > 0

/** Xóa đồng bộ fragment/query khỏi thanh địa chỉ. history.state của Vue Router cũng lưu đường dẫn
 *  đầy đủ trong "current", nên thay luôn. Trả về vị trí sạch để Vue Router cập nhật route hiện tại. */
function scrubAddressBar() {
  const cleanLocation = router.resolve({ name: 'reset-password' })
  window.history.replaceState(
    { ...window.history.state, current: cleanLocation.fullPath },
    '',
    cleanLocation.href,
  )
  return cleanLocation
}

const token = ref(readTokenFromHash(route.hash))
const form = reactive({
  email: typeof route.query.email === 'string' ? route.query.email : '',
  password: '',
  passwordConfirmation: '',
})
if (hasLinkData(route)) router.replace(scrubAddressBar())

// Trang đang mở mà người dùng mở liên kết khác chỉ khác fragment: trình duyệt không tải lại trang,
// component được dùng lại, nên phải đọc lại liên kết ở đây.
onBeforeRouteUpdate((to) => {
  if (!hasLinkData(to)) return true
  // Liên kết mới thay hoàn toàn liên kết cũ: không giữ lại email hay mật khẩu đã nhập trước đó
  token.value = readTokenFromHash(to.hash)
  Object.assign(form, {
    email: typeof to.query.email === 'string' ? to.query.email : '',
    password: '',
    passwordConfirmation: '',
  })
  isLinkInvalid.value = token.value === ''
  formError.value = ''
  return scrubAddressBar()
})

const { errors, touched, touch, validateAll, setFieldErrors } = useFormValidation(form, {
  email: validateEmail,
  password: validateNewPassword,
  passwordConfirmation: validatePasswordConfirmation,
})

const formRef = ref(null)
const isSubmitting = ref(false)
const formError = ref('')
/** Liên kết thiếu token, sai, đã dùng hoặc hết hạn */
const isLinkInvalid = ref(token.value === '')

const isConfirmationValid = computed(
  () =>
    touched.passwordConfirmation &&
    !errors.passwordConfirmation &&
    form.passwordConfirmation !== '',
)

async function handleSubmit() {
  formError.value = ''
  if (!validateAll()) {
    focusFirstInvalidField(formRef.value)
    return
  }

  isSubmitting.value = true
  try {
    await resetPassword({ token: token.value, ...form })
    await router.replace({ name: 'login', query: { reason: 'password_reset' } })
  } catch (error) {
    const apiError = normalizeApiError(error, AUTH_FIELD_MAP)
    if (apiError.code === 'reset_token_invalid' || apiError.fieldErrors.token) {
      isLinkInvalid.value = true
      return
    }
    const unmatchedMessages = setFieldErrors(apiError.fieldErrors)
    const hasMatchedFieldErrors =
      Object.keys(apiError.fieldErrors).length > unmatchedMessages.length
    formError.value = unmatchedMessages.length
      ? unmatchedMessages.join(' ')
      : hasMatchedFieldErrors
        ? ''
        : apiError.message
    focusFirstInvalidField(formRef.value)
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <AuthPageShell
    breadcrumb="Đặt lại mật khẩu"
    form-title="Đặt lại mật khẩu"
    :show-mode-tabs="false"
  >
    <div class="mb-space-lg flex flex-col gap-space-xs">
      <h2 class="font-headline-md text-headline-md text-on-surface">Đặt lại mật khẩu</h2>
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        Tạo mật khẩu mới cho tài khoản. Sau khi đổi, các phiên đăng nhập cũ sẽ bị đăng xuất.
      </p>
    </div>

    <!-- Liên kết không dùng được (thiếu token, sai, đã dùng hoặc quá 60 phút) -->
    <div v-if="isLinkInvalid" class="flex flex-col gap-space-md" aria-live="polite">
      <BaseAlert tone="warning" title="Liên kết không còn hiệu lực">
        Liên kết đặt lại mật khẩu không hợp lệ, đã được sử dụng hoặc đã hết hạn. Vui lòng yêu cầu
        liên kết mới.
      </BaseAlert>
      <div class="flex flex-wrap gap-space-sm">
        <BaseButton :to="{ name: 'forgot-password' }" icon-left="mail">
          Yêu cầu liên kết mới
        </BaseButton>
        <BaseButton :to="{ name: 'login' }" variant="secondary" icon-left="arrow_back">
          Quay lại đăng nhập
        </BaseButton>
      </div>
    </div>

    <form
      v-else
      ref="formRef"
      class="flex flex-col gap-space-md"
      novalidate
      @submit.prevent="handleSubmit"
    >
      <BaseAlert v-if="formError" tone="error" title="Chưa đặt lại được mật khẩu">
        {{ formError }}
      </BaseAlert>

      <fieldset class="contents" :disabled="isSubmitting">
        <legend class="sr-only">Mật khẩu mới</legend>
        <BaseInput
          v-model="form.email"
          label="Email tài khoản"
          type="email"
          icon-left="alternate_email"
          autocomplete="email"
          inputmode="email"
          required
          :error="errors.email"
          @blur="touch('email')"
        />
        <BasePasswordInput
          v-model="form.password"
          label="Mật khẩu mới"
          autocomplete="new-password"
          placeholder="Tối thiểu 8 ký tự"
          hint="Tối thiểu 8 ký tự, bao gồm chữ hoa và chữ số."
          required
          :error="errors.password"
          @blur="touch('password')"
        />
        <BasePasswordInput
          v-model="form.passwordConfirmation"
          label="Xác nhận mật khẩu mới"
          icon-left="lock_reset"
          autocomplete="new-password"
          placeholder="Nhập lại mật khẩu mới"
          required
          :hint="isConfirmationValid ? 'Mật khẩu xác nhận trùng khớp.' : ''"
          hint-tone="success"
          :error="errors.passwordConfirmation"
          @blur="touch('passwordConfirmation')"
        />
      </fieldset>

      <BaseButton
        type="submit"
        size="lg"
        block
        icon-right="check"
        :loading="isSubmitting"
        class="mt-space-xs"
      >
        {{ isSubmitting ? 'Đang đặt lại mật khẩu...' : 'Đặt lại mật khẩu' }}
      </BaseButton>

      <p class="pt-space-xs text-center font-body-sm text-body-sm text-on-surface-variant">
        <RouterLink
          :to="{ name: 'login' }"
          class="inline-flex items-center font-semibold text-secondary hover:underline"
        >
          <MaterialIcon name="chevron_left" :size="18" />
          Quay lại đăng nhập
        </RouterLink>
      </p>
    </form>
  </AuthPageShell>
</template>
