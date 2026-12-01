<script setup>
import ProgressBar from '@/components/base/ProgressBar.vue'

/**
 * Tiến độ học liệu của lượt đăng ký (P2-3). Chỉ hiển thị số backend trả về (EnrollmentProgressCalculator):
 *   - percent là số → thanh tiến độ cobalt 6px + "x/y học liệu";
 *   - percent null (không có học liệu tính tiến độ) → "Chưa có dữ liệu tiến độ" – không tự hiển thị 0% hay 100%;
 *   - progress null (phản hồi không kèm) → không hiển thị gì.
 */
defineProps({
  /** { completedCount, totalCount, percent } | null – từ toProgress() */
  progress: { type: Object, default: null },
  label: { type: String, default: 'Tiến độ học liệu' },
})
</script>

<template>
  <div v-if="progress" class="flex flex-col gap-1" data-testid="enrollment-progress">
    <template v-if="progress.percent !== null">
      <ProgressBar :value="progress.percent" :label="label" show-value size="sm" tone="cobalt" />
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        {{ progress.completedCount }}/{{ progress.totalCount }} học liệu đã hoàn thành
      </p>
    </template>
    <p v-else class="font-body-sm text-body-sm text-on-surface-variant">
      <span class="font-label-md text-label-md text-on-surface">{{ label }}:</span>
      Chưa có dữ liệu tiến độ
    </p>
  </div>
</template>
