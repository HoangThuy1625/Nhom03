<script setup>
import { computed } from 'vue'

import MaterialIcon from '@/components/base/MaterialIcon.vue'
import { DOCUMENT_TYPES } from '@/config/documentTypes'

const props = defineProps({
  type: { type: String, default: null },
  size: { type: Number, default: 24 },
})

const config = computed(
  () => DOCUMENT_TYPES[props.type] ?? { icon: 'draft', iconClass: 'text-outline' },
)
</script>

<template>
  <MaterialIcon :name="config.icon" :size="size" :class="config.iconClass" />
</template>
