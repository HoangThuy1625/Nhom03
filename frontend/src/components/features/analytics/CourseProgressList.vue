<script setup>
import ProgressBar from '@/components/base/ProgressBar.vue'
import StatusChip from '@/components/base/StatusChip.vue'

import { formatScore } from './analyticsFormat'

/**
 * Tiến độ từng khóa học đã đăng ký: % học liệu (công thức C1 của backend), điểm quiz chính thức cao nhất, trạng thái.
 */
defineProps({
  items: { type: Array, required: true },
})
</script>

<template>
  <ul class="flex flex-col divide-y divide-outline-variant/30" data-testid="course-progress-list">
    <li
      v-for="item in items"
      :key="item.course.id"
      class="flex flex-col gap-space-sm py-space-md first:pt-0 last:pb-0"
      :data-course-id="item.course.id"
    >
      <div class="flex flex-wrap items-center justify-between gap-space-sm">
        <RouterLink
          :to="{ name: 'course-detail', params: { id: String(item.course.id) } }"
          class="min-w-0 font-label-lg text-label-lg break-words text-on-surface hover:text-secondary"
        >
          {{ item.course.title }}
        </RouterLink>
        <StatusChip
          :tone="item.status === 'completed' ? 'success' : 'info'"
          :icon="item.status === 'completed' ? 'task_alt' : 'play_circle'"
        >
          {{ item.status === 'completed' ? 'Đã hoàn thành' : 'Đang học' }}
        </StatusChip>
      </div>
      <ProgressBar
        :value="item.materialPercent ?? 0"
        :label="`Học liệu ${item.materialsCompleted}/${item.materialsTotal}`"
        show-value
        size="sm"
      />
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        Điểm quiz chính thức cao nhất:
        <span class="font-semibold text-on-surface">{{ formatScore(item.bestScore) }}</span>
        <template v-if="item.officialAttempts > 0">
          · {{ item.officialAttempts }} lượt làm</template
        >
      </p>
    </li>
  </ul>
</template>
