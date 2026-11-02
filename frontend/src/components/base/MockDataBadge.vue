<script setup>
import StatusChip from './StatusChip.vue'

defineProps({
  label: { type: String, default: 'Dữ liệu mẫu' },
})
</script>

<template>
  <!-- Bắt buộc gắn cạnh mọi khối hiển thị dữ liệu mock (xem src/mocks/README.md) -->
  <StatusChip tone="warning" icon="science" :title="`${label} – chưa kết nối dữ liệu thật`">
    {{ label }}
  </StatusChip>
</template>
