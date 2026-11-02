<script setup>
import MaterialIcon from './MaterialIcon.vue'

defineProps({
  tone: {
    type: String,
    default: 'neutral',
    validator: (value) => ['neutral', 'info', 'success', 'ai', 'warning', 'danger'].includes(value),
  },
  icon: { type: String, default: null },
})

const toneClasses = {
  neutral: 'bg-surface-container-high text-on-surface-variant',
  info: 'bg-status-info-container text-status-info',
  success: 'bg-status-success-container text-status-success',
  ai: 'bg-status-ai-container text-status-ai',
  warning: 'bg-status-warning-container text-status-warning',
  danger: 'bg-error-container text-on-error-container',
}
</script>

<template>
  <span
    class="inline-flex h-6 items-center gap-1 rounded-full px-2.5 font-label-sm text-label-sm font-semibold whitespace-nowrap uppercase"
    :class="toneClasses[tone]"
  >
    <MaterialIcon v-if="icon" :name="icon" :size="14" />
    <slot />
  </span>
</template>
