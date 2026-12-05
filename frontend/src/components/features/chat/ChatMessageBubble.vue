<script setup>
import { computed } from 'vue'

import MaterialIcon from '@/components/base/MaterialIcon.vue'

/**
 * Một tin nhắn trong khung trợ lý AI (Stitch "Tổng quan trợ lý học tập AI" – bong bóng bot/người dùng).
 * Nội dung hiển thị dạng VĂN BẢN THUẦN (không v-html): câu trả lời AI có thể chứa ký tự đặc biệt/markdown thô.
 * Nguồn (assistant) do máy chủ xác định; mỗi nguồn liên kết tới trang đọc học liệu của khóa học.
 */
const props = defineProps({
  /** { id, role: 'user'|'assistant', content, sources: [{ documentId, title }], createdAt } */
  message: { type: Object, required: true },
  courseId: { type: Number, required: true },
  /** Tin nhắn người dùng đang chờ máy chủ xác nhận */
  pending: { type: Boolean, default: false },
})

const isAssistant = computed(() => props.message.role === 'assistant')

const timeLabel = computed(() => {
  if (props.pending) return 'Đang gửi…'
  const date = props.message.createdAt ? new Date(props.message.createdAt) : null
  const time =
    date && !Number.isNaN(date.getTime())
      ? date.toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' })
      : ''
  const who = isAssistant.value ? 'Trợ lý AI' : 'Bạn'
  return time ? `${time} · ${who}` : who
})
</script>

<template>
  <div
    v-if="isAssistant"
    class="flex items-start gap-space-sm"
    data-testid="chat-message"
    data-role="assistant"
  >
    <div
      class="mt-1 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-secondary text-on-secondary shadow-sm"
      aria-hidden="true"
    >
      <MaterialIcon name="smart_toy" :size="18" />
    </div>
    <div class="max-w-[88%] min-w-0 space-y-space-xs">
      <div
        class="space-y-2 rounded-2xl rounded-tl-sm bg-surface-container-lowest p-space-md font-body-sm text-body-sm text-on-surface shadow-sm"
      >
        <p class="break-words whitespace-pre-line" data-testid="chat-message-content">
          {{ message.content }}
        </p>
        <div
          v-if="message.sources.length"
          class="border-t border-outline-variant/30 pt-2"
          data-testid="chat-message-sources"
        >
          <p class="mb-1 flex items-center gap-1 font-label-sm text-label-sm text-outline">
            <MaterialIcon name="menu_book" :size="14" class="text-secondary" />
            Nguồn trong học liệu:
          </p>
          <ul class="flex flex-wrap gap-1.5">
            <li v-for="(source, index) in message.sources" :key="source.documentId">
              <RouterLink
                :to="{
                  name: 'course-material',
                  params: { id: courseId, documentId: source.documentId },
                }"
                class="inline-flex max-w-full items-center gap-1 rounded-full bg-surface-container-low px-space-sm py-1 font-label-sm text-label-sm text-on-surface transition-colors hover:bg-secondary hover:text-on-secondary"
                :title="source.title"
              >
                <span class="font-semibold">[{{ index + 1 }}]</span>
                <span class="truncate">{{ source.title }}</span>
              </RouterLink>
            </li>
          </ul>
        </div>
      </div>
      <span class="px-1 font-label-sm text-label-sm text-outline">{{ timeLabel }}</span>
    </div>
  </div>

  <div
    v-else
    class="flex items-start justify-end gap-space-sm"
    data-testid="chat-message"
    data-role="user"
    :data-pending="pending ? 'true' : undefined"
  >
    <div class="max-w-[85%] min-w-0 space-y-space-xs text-right">
      <div
        class="rounded-2xl rounded-tr-sm bg-secondary p-space-md text-left font-body-sm text-body-sm text-on-secondary shadow-sm"
        :class="pending ? 'opacity-70' : ''"
      >
        <p class="break-words whitespace-pre-line" data-testid="chat-message-content">
          {{ message.content }}
        </p>
      </div>
      <span class="px-1 font-label-sm text-label-sm text-outline">{{ timeLabel }}</span>
    </div>
  </div>
</template>
