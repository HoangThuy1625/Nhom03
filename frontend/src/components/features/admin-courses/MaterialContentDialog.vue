<script setup>
import { ref, watch } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseModal from '@/components/base/BaseModal.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import { getMaterialContent } from '@/services/adminCourseMaterialService'
import { normalizeCourseApiError } from '@/services/courseApiError'

/**
 * Xem văn bản đã trích xuất của học liệu (GET /materials/{d}/content) – văn bản thuần, không phải tệp gốc.
 * Chưa trích xuất → 409 content_not_ready (hiển thị thông báo của backend).
 */
const isOpen = defineModel('open', { type: Boolean, default: false })

const props = defineProps({
  courseId: { type: [Number, String], required: true },
  material: { type: Object, default: null },
})

const status = ref('idle')
const content = ref(null)
const errorMessage = ref('')

async function load() {
  if (!props.material) return
  status.value = 'loading'
  errorMessage.value = ''
  try {
    content.value = await getMaterialContent(props.courseId, props.material.id)
    status.value = 'ready'
  } catch (error) {
    errorMessage.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy học liệu.',
    }).message
    status.value = 'error'
  }
}

watch(isOpen, (open) => {
  if (open) load()
  else content.value = null
})
</script>

<template>
  <BaseModal
    v-model:open="isOpen"
    :title="material ? `Nội dung: ${material.title}` : 'Nội dung học liệu'"
  >
    <SkeletonBlock v-if="status === 'loading'" class="h-64 w-full rounded-lg" />
    <BaseAlert v-else-if="status === 'error'" tone="error">{{ errorMessage }}</BaseAlert>
    <div v-else-if="status === 'ready' && content" class="flex flex-col gap-space-sm">
      <BaseAlert v-if="content.truncatedForDisplay" tone="info">
        Chỉ hiển thị {{ content.returnedChars.toLocaleString('vi-VN') }} /
        {{ content.storedChars.toLocaleString('vi-VN') }} ký tự đầu.
      </BaseAlert>
      <BaseAlert v-if="content.truncatedAtStorage" tone="warning">
        Nội dung đã bị cắt khi lưu do vượt giới hạn trích xuất.
      </BaseAlert>
      <pre
        class="max-h-[50vh] overflow-y-auto rounded-lg bg-surface-container-low p-space-md font-body-sm text-body-sm whitespace-pre-wrap text-on-surface"
        >{{ content.text }}</pre>
    </div>
    <template #footer>
      <BaseButton variant="secondary" @click="isOpen = false">Đóng</BaseButton>
    </template>
  </BaseModal>
</template>
