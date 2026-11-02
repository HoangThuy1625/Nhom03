<script setup>
import BaseCard from '@/components/base/BaseCard.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import StatusChip from '@/components/base/StatusChip.vue'

defineProps({
  title: { type: String, required: true },
  description: { type: String, default: '' },
  icon: { type: String, default: 'construction' },
  /** Sprint dự kiến triển khai màn hình này */
  sprint: { type: Number, required: true },
})
</script>

<template>
  <!-- Khung tạm cho màn hình chưa triển khai – nói rõ trạng thái, không hiển thị dữ liệu giả -->
  <div class="flex flex-col gap-space-lg">
    <header class="flex flex-wrap items-center gap-space-sm">
      <h1
        class="font-headline-xl-mobile text-headline-xl-mobile text-on-surface md:font-headline-lg md:text-headline-lg"
      >
        {{ title }}
      </h1>
      <StatusChip tone="info" icon="schedule">Sprint {{ sprint }}</StatusChip>
    </header>
    <BaseCard>
      <EmptyState
        :icon="icon"
        title="Màn hình đang được xây dựng"
        :description="description || `Nội dung màn hình này được triển khai ở Sprint ${sprint}.`"
      />
    </BaseCard>
  </div>
</template>
