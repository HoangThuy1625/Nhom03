<script setup>
import { computed } from 'vue'

const props = defineProps({
  /** 0 – 100 */
  value: { type: Number, required: true },
  label: { type: String, default: '' },
  showValue: { type: Boolean, default: false },
  tone: {
    type: String,
    default: 'secondary',
    validator: (value) => ['secondary', 'tertiary', 'error', 'cobalt'].includes(value),
  },
  size: {
    type: String,
    default: 'md',
    validator: (value) => ['sm', 'md'].includes(value),
  },
})

const clampedValue = computed(() => Math.min(100, Math.max(0, Math.round(props.value))))

const toneClasses = {
  secondary: 'bg-secondary',
  tertiary: 'bg-on-tertiary-container',
  error: 'bg-error',
  // Thanh tiến độ học liệu (DESIGN.md "Progress Footnote": Cobalt Blue #2563EB, cao 6px = size sm)
  cobalt: 'bg-[#2563EB]',
}
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <div
      v-if="label || showValue"
      class="flex items-center justify-between gap-2 font-label-md text-label-md"
    >
      <span class="text-on-surface-variant">{{ label }}</span>
      <span v-if="showValue" class="font-bold text-on-surface">{{ clampedValue }}%</span>
    </div>
    <div
      class="w-full overflow-hidden rounded-full bg-surface-container-high"
      :class="size === 'sm' ? 'h-1.5' : 'h-2'"
      role="progressbar"
      :aria-valuenow="clampedValue"
      aria-valuemin="0"
      aria-valuemax="100"
      :aria-label="label || undefined"
    >
      <div
        class="h-full rounded-full transition-[width] duration-500"
        :class="toneClasses[tone]"
        :style="{ width: `${clampedValue}%` }"
      />
    </div>
  </div>
</template>
