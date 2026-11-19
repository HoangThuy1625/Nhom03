<script setup>
import { reactive, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import AuthPageShell from '@/components/features/auth/AuthPageShell.vue'
import { focusFirstInvalidField, useFormValidation } from '@/composables/useFormValidation'
import { normalizeApiError } from '@/services/apiError'
import { AUTH_FIELD_MAP, requestPasswordReset } from '@/services/authService'
import { validateEmail } from '@/utils/authValidation'

const form = reactive({ email: '' })
const { errors, touch, validateAll, setFieldErrors } = useFormValidation(form, {
  email: validateEmail,
})

const formRef = ref(null)
const isSubmitting = ref(false)
const formError = ref(null)
/** Thông báo chung của server sau khi gửi yêu cầu (không cho biết email có tồn tại hay không) */
const sentMessage = ref('')

const ERROR_TEXT = {
  mail_not_configured: {
    title: 'Chưa thể gửi email',
    text: 'Máy chủ chưa được cấu hình gửi email nên chưa gửi được liên kết đặt lại mật khẩu. Vui lòng liên hệ quản trị viên.',
  },
  rate_limited: {
    title: 'Bạn gửi yêu cầu quá nhiều lần',
    text: 'Vui lòng đợi ít phút rồi thử lại.',
  },
}

async function handleSubmit() {
  formError.value = null
  if (!validateAll()) {
    focusFirstInvalidField(formRef.value)
    return
  }

  isSubmitting.value = true
  try {
    sentMessage.value =
      (await requestPasswordReset(form.email)) ||
      'Nếu email đã được đăng ký, hướng dẫn đặt lại mật khẩu sẽ được gửi tới hộp thư của bạn.'
  } catch (error) {
    const apiError = normalizeApiError(error, AUTH_FIELD_MAP)
    const unmatchedMessages = setFieldErrors(apiError.fieldErrors)
    const known = ERROR_TEXT[apiError.code] ?? ERROR_TEXT[apiError.kind]
    if (known) {
      formError.value = known
    } else if (unmatchedMessages.length || !Object.keys(apiError.fieldErrors).length) {
      formError.value = {
        title: 'Không gửi được yêu cầu',
        text: unmatchedMessages.join(' ') || apiError.message,
      }
    }
    focusFirstInvalidField(formRef.value)
  } finally {
    isSubmitting.value = false
  }
}

function sendAgain() {
  sentMessage.value = ''
}
</script>

<template>
  <AuthPageShell breadcrumb="Quên mật khẩu" form-title="Quên mật khẩu" :show-mode-tabs="false">
    <div class="mb-space-lg flex flex-col gap-space-xs">
      <h2 class="font-headline-md text-headline-md text-on-surface">Quên mật khẩu</h2>
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        Nhập email đã dùng để đăng ký. Nếu tài khoản tồn tại, chúng tôi sẽ gửi liên kết đặt lại mật
        khẩu (hiệu lực 60 phút).
      </p>
    </div>

    <!-- Đã gửi yêu cầu: không xác nhận email có tồn tại hay không -->
    <div v-if="sentMessage" class="flex flex-col gap-space-md" aria-live="polite">
      <BaseAlert tone="success" title="Đã ghi nhận yêu cầu">{{ sentMessage }}</BaseAlert>
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        Không thấy email? Kiểm tra thư mục spam hoặc gửi lại sau ít phút.
      </p>
      <div class="flex flex-wrap gap-space-sm">
        <BaseButton :to="{ name: 'login' }" icon-left="arrow_back">Quay lại đăng nhập</BaseButton>
        <BaseButton variant="secondary" icon-left="refresh" @click="sendAgain">
          Gửi lại yêu cầu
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
      <BaseAlert v-if="formError" tone="error" :title="formError.title">
        {{ formError.text }}
      </BaseAlert>

      <fieldset class="contents" :disabled="isSubmitting">
        <legend class="sr-only">Email nhận liên kết đặt lại mật khẩu</legend>
        <BaseInput
          v-model="form.email"
          label="Email tài khoản"
          type="email"
          icon-left="alternate_email"
          placeholder="ten.sinhvien@example.com"
          autocomplete="email"
          inputmode="email"
          required
          :error="errors.email"
          @blur="touch('email')"
        />
      </fieldset>

      <BaseButton
        type="submit"
        size="lg"
        block
        icon-right="send"
        :loading="isSubmitting"
        class="mt-space-xs"
      >
        {{ isSubmitting ? 'Đang gửi yêu cầu...' : 'Gửi liên kết đặt lại mật khẩu' }}
      </BaseButton>

      <p class="pt-space-xs text-center font-body-sm text-body-sm text-on-surface-variant">
        Đã nhớ mật khẩu?
        <RouterLink
          :to="{ name: 'login' }"
          class="inline-flex items-center font-semibold text-secondary hover:underline"
        >
          Quay lại đăng nhập
          <MaterialIcon name="chevron_right" :size="18" />
        </RouterLink>
      </p>
    </form>
  </AuthPageShell>
</template>
