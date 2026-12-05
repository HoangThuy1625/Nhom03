<script setup>
import MaterialIcon from '@/components/base/MaterialIcon.vue'

/**
 * Danh sách cuộc trò chuyện của chính sinh viên (mới cập nhật trước). Mục đang mở dùng kiểu "đang chọn" của thanh
 * điều hướng Stitch (bg-primary-container).
 */
defineProps({
  /** [{ id, title, course: { id, title }, updatedAt, messagesCount }] */
  conversations: { type: Array, required: true },
  activeId: { type: Number, default: null },
})

const emit = defineEmits(['select'])

function formatUpdatedAt(value) {
  const date = value ? new Date(value) : null
  if (!date || Number.isNaN(date.getTime())) return ''
  return date.toLocaleString('vi-VN', {
    hour: '2-digit',
    minute: '2-digit',
    day: '2-digit',
    month: '2-digit',
  })
}
</script>

<template>
  <ul class="space-y-1" data-testid="chat-conversation-list">
    <li v-for="conversation in conversations" :key="conversation.id">
      <button
        type="button"
        class="flex w-full items-start gap-space-sm rounded-xl px-space-md py-space-sm text-left transition-all"
        :class="
          conversation.id === activeId
            ? 'bg-primary-container text-on-primary-container'
            : 'text-on-surface-variant hover:bg-surface-container hover:text-on-surface'
        "
        :aria-current="conversation.id === activeId ? 'true' : undefined"
        :data-conversation-id="conversation.id"
        @click="emit('select', conversation.id)"
      >
        <MaterialIcon name="forum" :size="20" class="mt-0.5 shrink-0" />
        <span class="min-w-0 flex-1">
          <span
            class="block truncate font-label-lg text-label-lg"
            :class="conversation.id === activeId ? 'font-bold text-white' : 'text-on-surface'"
          >
            {{ conversation.title }}
          </span>
          <span class="block truncate font-label-sm text-label-sm">
            {{ conversation.course.title || 'Khóa học' }}
          </span>
          <span class="block font-label-sm text-label-sm opacity-80">
            {{ formatUpdatedAt(conversation.updatedAt) }}
            <template v-if="conversation.messagesCount !== null">
              · {{ conversation.messagesCount }} tin nhắn
            </template>
          </span>
        </span>
      </button>
    </li>
  </ul>
</template>
