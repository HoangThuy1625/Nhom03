<script setup>
import { computed } from 'vue'

import MaterialIcon from './MaterialIcon.vue'

const props = defineProps({
  tone: {
    type: String,
    default: 'info',
    validator: (value) => ['info', 'success', 'warning', 'error'].includes(value),
  },
  title: { type: String, default: '' },
})

const toneConfig = {
  info: { classes: 'bg-status-info-container text-status-info', icon: 'info' },
  success: { classes: 'bg-status-success-container text-status-success', icon: 'check_circle' },
  warning: { classes: 'bg-status-warning-container text-status-warning', icon: 'warning' },
  error: { classes: 'bg-error-container text-on-error-container', icon: 'error' },
}

const config = computed(() => toneConfig[props.tone])
</script>

<template>
  <div
    class="flex items-start gap-space-sm rounded-lg px-space-md py-space-sm"
    :class="config.classes"
    :role="tone === 'error' ? 'alert' : 'status'"
  >
    <MaterialIcon :name="config.icon" :size="20" class="mt-px" />
    <div class="flex flex-col gap-0.5 font-body-sm text-body-sm">
      <p v-if="title" class="font-semibold">{{ title }}</p>
      <div><slot /></div>
    </div>
  </div>
</template>
