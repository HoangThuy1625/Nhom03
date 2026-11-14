<script setup>
import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseModal from '@/components/base/BaseModal.vue'

const isOpen = defineModel('open', { type: Boolean, default: false })

defineProps({
  document: { type: Object, default: null },
  deleting: { type: Boolean, default: false },
  errorMessage: { type: String, default: '' },
})

const emit = defineEmits(['confirm'])
</script>

<template>
  <BaseModal v-model:open="isOpen" title="Xóa tài liệu?">
    <div class="flex flex-col gap-space-sm font-body-sm text-body-sm text-on-surface-variant">
      <p>
        Tài liệu <strong class="text-on-surface">“{{ document?.title }}”</strong> và tệp
        <span class="break-all">{{ document?.originalName }}</span> sẽ bị xóa vĩnh viễn khỏi hệ
        thống.
      </p>
      <p>Các nội dung được tạo từ tài liệu này (tóm tắt, quiz) cũng sẽ bị xóa.</p>
      <BaseAlert v-if="errorMessage" tone="error">{{ errorMessage }}</BaseAlert>
    </div>
    <template #footer>
      <BaseButton variant="secondary" :disabled="deleting" @click="isOpen = false">Hủy</BaseButton>
      <BaseButton variant="danger" icon-left="delete" :loading="deleting" @click="emit('confirm')">
        {{ deleting ? 'Đang xóa...' : 'Xóa tài liệu' }}
      </BaseButton>
    </template>
  </BaseModal>
</template>
