<script setup>
import { computed } from 'vue'

import BaseButton from '@/components/base/BaseButton.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'

/**
 * Một câu hỏi trắc nghiệm A–D (bố cục thẻ câu hỏi và ô lựa chọn theo Stitch "Luyện tập Quiz AI").
 * v-model = khóa đã chọn ('A'–'D') hoặc null (chưa trả lời / đã bỏ chọn). Không có đáp án đúng hay giải thích –
 * đề bài từ API không chứa hai trường này.
 */
const props = defineProps({
  /** { id, position, content, choices: [{ key, text }] } */
  question: { type: Object, required: true },
  total: { type: Number, required: true },
  modelValue: { type: String, default: null },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue'])

const groupName = computed(() => `quiz-question-${props.question.id}`)
const headingId = computed(() => `${groupName.value}-heading`)
const positionLabel = computed(() => String(props.question.position).padStart(2, '0'))

function select(key) {
  if (!props.disabled) emit('update:modelValue', key)
}

function clear() {
  if (!props.disabled) emit('update:modelValue', null)
}
</script>

<template>
  <div class="flex flex-col gap-space-md">
    <div class="flex flex-wrap items-center justify-between gap-space-sm">
      <div class="flex items-center gap-space-sm">
        <span
          class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-secondary font-headline-sm text-headline-sm font-bold text-on-secondary"
          aria-hidden="true"
        >
          {{ positionLabel }}
        </span>
        <span class="font-label-md text-label-md text-on-surface-variant">
          Câu {{ question.position }} / {{ total }}
        </span>
      </div>
      <BaseButton
        v-if="modelValue !== null"
        variant="ghost"
        size="sm"
        icon-left="backspace"
        :disabled="disabled"
        @click="clear"
      >
        Bỏ chọn
      </BaseButton>
    </div>

    <h2
      :id="headingId"
      class="font-headline-sm text-headline-sm leading-relaxed font-semibold break-words whitespace-pre-line text-on-surface"
    >
      {{ question.content }}
    </h2>

    <fieldset class="flex flex-col gap-space-sm" :aria-labelledby="headingId">
      <legend class="sr-only">Lựa chọn câu trả lời cho câu {{ question.position }}</legend>
      <label
        v-for="choice in question.choices"
        :key="choice.key"
        class="group relative flex cursor-pointer items-start gap-space-md rounded-xl bg-surface-container-low p-space-md transition-all hover:bg-surface-container has-[:checked]:bg-secondary-fixed/50 has-[:checked]:shadow-sm has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-secondary"
        :class="{ 'cursor-not-allowed opacity-60': disabled }"
      >
        <input
          class="peer sr-only"
          type="radio"
          :name="groupName"
          :value="choice.key"
          :checked="modelValue === choice.key"
          :disabled="disabled"
          @change="select(choice.key)"
        />
        <span
          class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-surface-container-lowest font-label-lg text-label-lg font-bold text-on-surface-variant shadow-sm transition-all peer-checked:bg-secondary peer-checked:text-on-secondary"
          aria-hidden="true"
        >
          {{ choice.key }}
        </span>
        <span
          class="min-w-0 flex-1 font-body-md text-body-md font-semibold break-words whitespace-pre-line text-on-surface transition-colors group-hover:text-secondary"
        >
          {{ choice.text }}
        </span>
        <MaterialIcon
          name="check_circle"
          :size="20"
          class="self-center text-secondary opacity-0 transition-opacity peer-checked:opacity-100"
        />
      </label>
    </fieldset>
  </div>
</template>
