<script setup>
import { computed } from 'vue'

import StatusChip from '@/components/base/StatusChip.vue'
import { COURSE_STATUS_LABELS } from '@/config/courseAdmin'

const props = defineProps({
  status: { type: String, required: true },
})

const config = computed(
  () => COURSE_STATUS_LABELS[props.status] ?? { label: props.status, tone: 'neutral', icon: null },
)
</script>

<template>
  <StatusChip :tone="config.tone" :icon="config.icon">{{ config.label }}</StatusChip>
</template>
