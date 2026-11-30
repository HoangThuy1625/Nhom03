<script setup>
import { computed } from 'vue'

import MaterialIcon from '@/components/base/MaterialIcon.vue'

/**
 * Bảng trạng thái câu hỏi (lưới số câu theo Stitch "Luyện tập Quiz AI"): đã trả lời / chưa trả lời / câu đang xem.
 * Nhấn số câu → phát sự kiện `select` với chỉ số câu (0…n-1). Không có trạng thái "gắn cờ" (không thuộc phạm vi).
 */
const props = defineProps({
  /** [{ id, position }] */
  questions: { type: Array, required: true },
  /** { [questionId]: 'A'|'B'|'C'|'D'|null } */
  answers: { type: Object, required: true },
  currentIndex: { type: Number, required: true },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['select'])

const isAnswered = (question) => props.answers[question.id] != null
const answeredCount = computed(() => props.questions.filter(isAnswered).length)
const unansweredCount = computed(() => props.questions.length - answeredCount.value)

function tileClasses(question, index) {
  if (index === props.currentIndex) {
    return 'bg-primary text-on-primary font-bold shadow-md ring-2 ring-secondary ring-offset-2 ring-offset-surface-container-lowest'
  }
  return isAnswered(question)
    ? 'bg-secondary text-on-secondary font-bold hover:opacity-90'
    : 'bg-surface-container-highest text-on-surface-variant font-medium hover:bg-surface-container'
}

function tileLabel(question, index) {
  const state = isAnswered(question) ? 'đã trả lời' : 'chưa trả lời'
  return `Câu ${question.position}, ${state}${index === props.currentIndex ? ', đang xem' : ''}`
}
</script>

<template>
  <div class="flex flex-col gap-space-md">
    <div class="flex items-center justify-between gap-space-sm">
      <h2 class="flex items-center gap-2 font-headline-sm text-headline-sm font-bold text-primary">
        <MaterialIcon name="apps" :size="20" class="text-secondary" />
        Bảng trạng thái câu hỏi
      </h2>
      <span class="font-label-sm text-label-sm whitespace-nowrap text-outline">
        {{ questions.length }} câu hỏi
      </span>
    </div>

    <div
      class="flex flex-wrap items-center gap-x-space-md gap-y-1 rounded-lg bg-surface-container-low p-2 font-label-sm text-label-sm text-on-surface-variant"
    >
      <span class="flex items-center gap-1.5">
        <span class="h-3 w-3 rounded bg-secondary" aria-hidden="true"></span>
        Đã trả lời ({{ answeredCount }})
      </span>
      <span class="flex items-center gap-1.5">
        <span class="h-3 w-3 rounded bg-surface-container-highest" aria-hidden="true"></span>
        Chưa trả lời ({{ unansweredCount }})
      </span>
      <span class="flex items-center gap-1.5">
        <span class="h-3 w-3 rounded bg-primary" aria-hidden="true"></span>
        Đang xem
      </span>
    </div>

    <ol class="grid grid-cols-5 gap-2.5" aria-label="Danh sách câu hỏi">
      <li v-for="(question, index) in questions" :key="question.id">
        <button
          type="button"
          class="flex h-10 w-full items-center justify-center rounded-lg font-label-lg text-label-lg transition-all disabled:cursor-not-allowed disabled:opacity-60"
          :class="tileClasses(question, index)"
          :aria-label="tileLabel(question, index)"
          :aria-current="index === currentIndex ? 'step' : undefined"
          :disabled="disabled"
          @click="emit('select', index)"
        >
          {{ String(question.position).padStart(2, '0') }}
        </button>
      </li>
    </ol>
  </div>
</template>
