<script setup>
import { computed } from 'vue'

const props = defineProps({
  /** Tên ligature của Material Symbols, vd: "grid_view" */
  name: { type: String, required: true },
  /** Kích thước px */
  size: { type: Number, default: 20 },
  filled: { type: Boolean, default: false },
})

const iconStyle = computed(() => ({
  fontSize: `${props.size}px`,
  fontVariationSettings: `'FILL' ${props.filled ? 1 : 0}, 'wght' 400, 'GRAD' 0, 'opsz' 24`,
}))
</script>

<template>
  <span class="material-symbols-outlined shrink-0" :style="iconStyle" aria-hidden="true">{{
    name
  }}</span>
</template>
