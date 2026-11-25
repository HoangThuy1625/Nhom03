<script setup>
import { computed, ref, watch } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseModal from '@/components/base/BaseModal.vue'
import BaseTextarea from '@/components/base/BaseTextarea.vue'
import { REASON_MAX_LENGTH } from '@/config/courseAdmin'

/**
 * Hộp xác nhận thao tác quản trị. Khi có `reasonLabel`, lý do là BẮT BUỘC (1–1000 ký tự, khớp backend);
 * lỗi validation `reason` từ server hiển thị dưới ô nhập. Không tự đóng: trang cha đóng sau khi API thành công.
 */
const isOpen = defineModel('open', { type: Boolean, default: false })

const props = defineProps({
  title: { type: String, required: true },
  confirmLabel: { type: String, required: true },
  busyLabel: { type: String, default: 'Đang xử lý...' },
  tone: {
    type: String,
    default: 'primary',
    validator: (value) => ['primary', 'danger'].includes(value),
  },
  confirmIcon: { type: String, default: null },
  busy: { type: Boolean, default: false },
  errorMessage: { type: String, default: '' },
  reasonLabel: { type: String, default: '' },
  reasonError: { type: String, default: '' },
})

const emit = defineEmits(['confirm'])

const reason = ref('')
const localReasonError = ref('')

watch(isOpen, (open) => {
  if (open) {
    reason.value = ''
    localReasonError.value = ''
  }
})

const shownReasonError = computed(() => localReasonError.value || props.reasonError)

function confirm() {
  if (props.busy) return
  if (props.reasonLabel) {
    const value = reason.value.trim()
    if (!value) {
      localReasonError.value = 'Vui lòng nhập lý do.'
      return
    }
    if (value.length > REASON_MAX_LENGTH) {
      localReasonError.value = `Lý do không được vượt quá ${REASON_MAX_LENGTH} ký tự.`
      return
    }
    localReasonError.value = ''
    emit('confirm', value)
    return
  }
  emit('confirm')
}
</script>

<template>
  <BaseModal v-model:open="isOpen" :title="title">
    <form class="flex flex-col gap-space-sm" @submit.prevent="confirm">
      <div class="flex flex-col gap-space-sm font-body-sm text-body-sm text-on-surface-variant">
        <slot />
      </div>
      <BaseTextarea
        v-if="reasonLabel"
        v-model="reason"
        :label="reasonLabel"
        :rows="3"
        :max-length="REASON_MAX_LENGTH"
        :error="shownReasonError"
        :disabled="busy"
        required
      />
      <BaseAlert v-if="errorMessage" tone="error">{{ errorMessage }}</BaseAlert>
    </form>
    <template #footer>
      <BaseButton variant="secondary" :disabled="busy" @click="isOpen = false">Hủy</BaseButton>
      <BaseButton
        :variant="tone === 'danger' ? 'danger' : 'dark'"
        :icon-left="confirmIcon"
        :loading="busy"
        @click="confirm"
      >
        {{ busy ? busyLabel : confirmLabel }}
      </BaseButton>
    </template>
  </BaseModal>
</template>
