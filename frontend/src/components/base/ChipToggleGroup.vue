<script setup>
import { computed, useId } from 'vue'

import MaterialIcon from './MaterialIcon.vue'

/** Nhóm chip chọn nhiều (thiết kế Stitch: chip "Mục tiêu học tập trọng tâm" ở trang đăng ký) */
const model = defineModel({ type: Array, default: () => [] })

const props = defineProps({
  /** [{ value, label }] */
  options: { type: Array, required: true },
  label: { type: String, required: true },
  hint: { type: String, default: '' },
  error: { type: String, default: '' },
  required: { type: Boolean, default: false },
})

const labelId = useId()
const errorId = useId()
const hasError = computed(() => Boolean(props.error))

function isSelected(value) {
  return model.value.includes(value)
}

function toggle(value) {
  model.value = isSelected(value)
    ? model.value.filter((item) => item !== value)
    : [...model.value, value]
}
</script>

<template>
  <div class="flex flex-col gap-2">
    <div class="flex items-center justify-between gap-2">
      <span :id="labelId" class="font-label-md text-label-md font-semibold text-on-surface">
        {{ label }}<span v-if="required" class="text-error" aria-hidden="true"> *</span>
      </span>
      <span v-if="hint" class="text-[11px] leading-4 text-on-surface-variant">{{ hint }}</span>
    </div>
    <div
      class="flex flex-wrap gap-2"
      role="group"
      :data-invalid="hasError || undefined"
      :aria-labelledby="labelId"
      :aria-describedby="hasError ? errorId : undefined"
    >
      <button
        v-for="option in options"
        :key="option.value"
        type="button"
        :aria-pressed="isSelected(option.value)"
        class="flex items-center gap-1.5 rounded-full px-3 py-1.5 font-label-md text-label-md transition-colors"
        :class="
          isSelected(option.value)
            ? 'bg-secondary font-semibold text-on-secondary shadow-sm'
            : 'bg-surface-container-high text-on-surface hover:bg-secondary-fixed hover:text-on-secondary-fixed'
        "
        @click="toggle(option.value)"
      >
        <MaterialIcon :name="isSelected(option.value) ? 'check' : 'add'" :size="16" />
        <span>{{ option.label }}</span>
      </button>
    </div>
    <p v-if="hasError" :id="errorId" class="text-[12px] leading-4 text-error" role="alert">
      {{ error }}
    </p>
  </div>
</template>
