<script setup>
import { reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCheckbox from '@/components/base/BaseCheckbox.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import BasePasswordInput from '@/components/base/BasePasswordInput.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import AuthPageShell from '@/components/features/auth/AuthPageShell.vue'
import AuthRouteNotice from '@/components/features/auth/AuthRouteNotice.vue'
import { focusFirstInvalidField, useFormValidation } from '@/composables/useFormValidation'
import { normalizeApiError } from '@/services/apiError'
import { AUTH_FIELD_MAP } from '@/services/authService'
import { useAuthStore } from '@/stores/auth'
import { validateEmail, validateLoginPassword } from '@/utils/authValidation'
import { resolvePostLoginTarget } from '@/utils/roles'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

const form = reactive({
  email: '',
  password: '',
  remember: false,
})

const { errors, touch, validateAll, setFieldErrors } = useFormValidation(form, {
  email: validateEmail,
  password: validateLoginPassword,
})

const formRef = ref(null)
const isSubmitting = ref(false)
const formError = ref('')

async function handleSubmit() {
  formError.value = ''
  if (!validateAll()) {
    focusFirstInvalidField(formRef.value)
    return
  }

  isSubmitting.value = true
  try {
    await authStore.login({ ...form })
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
  <AuthPageShell breadcrumb="Đăng nhập" form-title="Đăng nhập tài khoản sinh viên">
    <form
      ref="formRef"
      class="flex flex-col gap-space-md"
      novalidate
      @submit.prevent="handleSubmit"
    >
      <AuthRouteNotice />
      <BaseAlert v-if="formError" tone="error" title="Đăng nhập không thành công">
        {{ formError }}
      </BaseAlert>

      <fieldset class="contents" :disabled="isSubmitting">
        <legend class="sr-only">Thông tin đăng nhập</legend>
        <BaseInput
          v-model="form.email"
          label="Email sinh viên"
          type="email"
          icon-left="alternate_email"
          placeholder="ten.sinhvien@example.com"
          autocomplete="email"
          inputmode="email"
          required
          :error="errors.email"
          @blur="touch('email')"
        />
        <BasePasswordInput
          v-model="form.password"
          label="Mật khẩu"
          icon-left="key"
          placeholder="Nhập mật khẩu"
          required
          :error="errors.password"
          @blur="touch('password')"
        />
        <div class="flex flex-wrap items-center justify-between gap-space-sm pt-1">
          <BaseCheckbox v-model="form.remember" label="Ghi nhớ phiên đăng nhập" />
          <RouterLink
            :to="{ name: 'forgot-password' }"
            class="font-label-md text-label-md font-semibold text-secondary hover:underline"
          >
            Quên mật khẩu?
          </RouterLink>
        </div>
      </fieldset>

      <BaseButton
        type="submit"
        size="lg"
        block
        icon-right="arrow_forward"
        :loading="isSubmitting"
        class="mt-space-xs"
      >
        {{ isSubmitting ? 'Đang đăng nhập...' : 'Đăng nhập vào hệ thống' }}
      </BaseButton>

      <p class="pt-space-xs text-center font-body-sm text-body-sm text-on-surface-variant">
        Chưa có tài khoản sinh viên?
        <RouterLink
          :to="{
            name: 'register',
            query: route.query.redirect ? { redirect: route.query.redirect } : {},
          }"
          class="inline-flex items-center font-semibold text-secondary hover:underline"
        >
          Đăng ký ngay
          <MaterialIcon name="chevron_right" :size="18" />
        </RouterLink>
      </p>
    </form>
  </AuthPageShell>
</template>
