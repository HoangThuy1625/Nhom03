<script setup>
import BaseAlert from '@/components/base/BaseAlert.vue'

/**
 * Hiển thị văn bản đã trích xuất (dùng chung: tài liệu cá nhân /documents/:id và trình đọc học liệu S3).
 * - Văn bản thuần qua nội suy {{ }} (tự escape) – không bao giờ dùng v-html với nội dung tài liệu.
 * - Giữ xuống dòng/khoảng trắng bằng white-space: pre-wrap; tự ngắt dòng khi quá dài.
 * - Cảnh báo khi backend cho biết nội dung bị cắt khi hiển thị hoặc khi lưu; câu chữ có thể đổi theo ngữ cảnh.
 */
defineProps({
  /** { text, storedChars, returnedChars, truncatedForDisplay, truncatedAtStorage } (toExtractedContent) */
  content: { type: Object, required: true },
  label: { type: String, default: 'Nội dung văn bản' },
  storageNotice: {
    type: String,
    default:
      'Văn bản trích xuất đã bị giới hạn khi lưu nên có thể thiếu phần cuối của tài liệu gốc.',
  },
})
</script>

<template>
  <div class="flex flex-col gap-space-md">
    <BaseAlert v-if="content.truncatedForDisplay" tone="warning">
      Nội dung quá dài nên chỉ hiển thị {{ content.returnedChars.toLocaleString('vi-VN') }} /
      {{ content.storedChars.toLocaleString('vi-VN') }} ký tự đầu tiên.
    </BaseAlert>
    <BaseAlert v-if="content.truncatedAtStorage" tone="warning">{{ storageNotice }}</BaseAlert>
    <article
      class="rounded-xl bg-surface-container-lowest p-space-lg font-body-md text-body-md break-words whitespace-pre-wrap text-on-surface shadow-sm"
      :aria-label="label"
    >
      {{ content.text }}
    </article>
  </div>
</template>
