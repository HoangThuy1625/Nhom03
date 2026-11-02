<script setup>
import { computed } from 'vue'

const props = defineProps({
  /** 0 – 100 */
  value: { type: Number, required: true },
  size: { type: Number, default: 72 },
  strokeWidth: { type: Number, default: 6 },
  label: { type: String, default: '' },
})

const clampedValue = computed(() => Math.min(100, Math.max(0, props.value)))
const radius = computed(() => (props.size - props.strokeWidth) / 2)
const circumference = computed(() => 2 * Math.PI * radius.value)
const dashOffset = computed(() => circumference.value * (1 - clampedValue.value / 100))
</script>

<template>
  <div
    class="relative inline-flex shrink-0 items-center justify-center"
    :style="{ width: `${size}px`, height: `${size}px` }"
    role="progressbar"
    :aria-valuenow="Math.round(clampedValue)"
    aria-valuemin="0"
    aria-valuemax="100"
    :aria-label="label || undefined"
  >
    <svg :width="size" :height="size" class="-rotate-90" aria-hidden="true">
      <circle
        :cx="size / 2"
        :cy="size / 2"
        :r="radius"
        fill="none"
        :stroke-width="strokeWidth"
        class="stroke-surface-container-high"
      />
      <circle
        :cx="size / 2"
        :cy="size / 2"
        :r="radius"
        fill="none"
        :stroke-width="strokeWidth"
        stroke-linecap="round"
        :stroke-dasharray="circumference"
        :stroke-dashoffset="dashOffset"
        class="stroke-secondary transition-[stroke-dashoffset] duration-500"
      />
    </svg>
    <div class="absolute inset-0 flex flex-col items-center justify-center text-center">
      <slot>
        <span class="font-headline-sm text-headline-sm text-on-surface">
          {{ Math.round(clampedValue) }}%
        </span>
      </slot>
    </div>
  </div>
</template>
