<script setup>
import { computed, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCheckbox from '@/components/base/BaseCheckbox.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import BasePasswordInput from '@/components/base/BasePasswordInput.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import AuthPageShell from '@/components/features/auth/AuthPageShell.vue'
import { focusFirstInvalidField, useFormValidation } from '@/composables/useFormValidation'
import { normalizeApiError } from '@/services/apiError'
import { AUTH_FIELD_MAP } from '@/services/authService'
import { useAuthStore } from '@/stores/auth'
import {
  validateEmail,
  validateFullName,
  validateNewPassword,
  validatePasswordConfirmation,
  validateTermsAccepted,
} from '@/utils/authValidation'
import { resolvePostLoginTarget } from '@/utils/roles'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

// Mục tiêu học tập không thu thập khi đăng ký; sinh viên tạo mục tiêu ở trang Mục tiêu (Sprint 6)
const form = reactive({
  fullName: '',
  email: '',
  password: '',
  passwordConfirmation: '',
  termsAccepted: false,
})

const { errors, touched, touch, validateAll, setFieldErrors } = useFormValidation(form, {
  fullName: validateFullName,
  email: validateEmail,
  password: validateNewPassword,
  passwordConfirmation: validatePasswordConfirmation,
  termsAccepted: validateTermsAccepted,
})

const formRef = ref(null)
const isSubmitting = ref(false)
const formError = ref('')

const isEmailValid = computed(() => touched.email && !errors.email && form.email.trim() !== '')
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
    await authStore.register({ ...form })
    // Chỉ quay lại trang redirect nếu vai trò được phép vào; nếu không → trang chính theo vai trò
    await router.replace(resolvePostLoginTarget(router, route.query.redirect, authStore.role))
  } catch (error) {
    const apiError = normalizeApiError(error, AUTH_FIELD_MAP)
    const unmatchedMessages = setFieldErrors(apiError.fieldErrors)
    const hasMatchedFieldErrors =
      Object.keys(apiError.fieldErrors).length > unmatchedMessages.length
    // Lỗi đã hiển thị dưới field thì không lặp lại; lỗi không thuộc field nào vẫn phải hiện ra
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
  <AuthPageShell breadcrumb="Đăng ký tài khoản sinh viên" form-title="Tạo tài khoản sinh viên">
    <form
      ref="formRef"
      class="flex flex-col gap-space-md"
      novalidate
      @submit.prevent="handleSubmit"
    >
      <BaseAlert v-if="formError" tone="error" title="Chưa tạo được tài khoản">
        {{ formError }}
      </BaseAlert>

      <fieldset class="contents" :disabled="isSubmitting">
        <legend class="sr-only">Thông tin tài khoản</legend>
        <BaseInput
          v-model="form.fullName"
          label="Họ và tên sinh viên"
          icon-left="person"
          placeholder="Nhập đầy đủ họ và tên"
          autocomplete="name"
          required
          :error="errors.fullName"
          @blur="touch('fullName')"
        />

        <BaseInput
          v-model="form.email"
          label="Email sinh viên"
          type="email"
          icon-left="mail"
          placeholder="ten.sinhvien@example.com"
          autocomplete="email"
          inputmode="email"
          required
          :error="errors.email"
          @blur="touch('email')"
        >
          <template v-if="isEmailValid" #trailing>
            <span
              class="flex items-center gap-1 rounded bg-status-success-container px-2 py-0.5 text-[11px] font-semibold text-status-success"
            >
              <MaterialIcon name="verified" :size="14" />
              Hợp lệ
            </span>
          </template>
        </BaseInput>

        <div class="grid grid-cols-1 gap-space-md sm:grid-cols-2">
          <BasePasswordInput
            v-model="form.password"
            label="Mật khẩu"
            autocomplete="new-password"
            placeholder="Tối thiểu 8 ký tự"
            hint="Tối thiểu 8 ký tự, bao gồm chữ hoa và chữ số."
            required
            :error="errors.password"
            @blur="touch('password')"
          />
          <BasePasswordInput
            v-model="form.passwordConfirmation"
            label="Xác nhận mật khẩu"
            icon-left="lock_reset"
            autocomplete="new-password"
            placeholder="Nhập lại mật khẩu"
            required
            :hint="isConfirmationValid ? 'Mật khẩu xác nhận trùng khớp.' : ''"
            hint-tone="success"
            :error="errors.passwordConfirmation"
            @blur="touch('passwordConfirmation')"
          />
        </div>

        <BaseCheckbox
          v-model="form.termsAccepted"
          :error="errors.termsAccepted"
          @change="touch('termsAccepted')"
        >
          Tôi đồng ý để EduAI LMS lưu trữ và xử lý tài liệu, kết quả học tập của tôi nhằm cá nhân
          hóa việc học, và hiểu rằng nội dung do AI tạo có thể chưa chính xác.
        </BaseCheckbox>
      </fieldset>

      <BaseButton
        type="submit"
        size="lg"
        block
        icon-right="arrow_forward"
        :loading="isSubmitting"
        class="mt-space-xs"
      >
        {{ isSubmitting ? 'Đang tạo tài khoản...' : 'Tạo tài khoản & bắt đầu học' }}
      </BaseButton>

      <p class="pt-space-xs text-center font-body-sm text-body-sm text-on-surface-variant">
        Đã có tài khoản sinh viên?
        <RouterLink
          :to="{
            name: 'login',
            query: route.query.redirect ? { redirect: route.query.redirect } : {},
          }"
          class="inline-flex items-center font-semibold text-secondary hover:underline"
        >
          Đăng nhập ngay
          <MaterialIcon name="chevron_right" :size="18" />
        </RouterLink>
      </p>
    </form>
  </AuthPageShell>
</template>
