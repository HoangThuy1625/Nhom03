<script setup>
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import MaterialIcon from '@/components/base/MaterialIcon.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import { enrollmentLabel } from '@/config/studentCourses'
import { formatDateTime } from '@/utils/format'

/**
 * Thẻ khóa học trong danh mục (Stitch "Danh mục khóa học": môn học • trình độ, tiêu đề, mô tả, nút hành động).
 * Chỉ hiển thị trường có trong StudentCourseResource – không có ảnh bìa, giảng viên, đánh giá, số bài/giờ, tiến độ.
 */
const props = defineProps({
  course: { type: Object, required: true },
})

const status = computed(() => enrollmentLabel(props.course.enrollment))
const actionLabel = computed(() => (props.course.enrollment ? 'Vào khóa học' : 'Xem và đăng ký'))
</script>

<template>
  <RouterLink
    :to="{ name: 'course-detail', params: { id: course.id } }"
    class="group flex h-full flex-col gap-space-sm rounded-xl bg-surface-container-lowest p-space-md shadow-sm transition-shadow hover:shadow-tier-2 focus:ring-2 focus:ring-secondary/30 focus:outline-none"
  >
    <div class="flex items-start justify-between gap-space-sm">
      <p class="min-w-0 font-label-sm text-label-sm break-words text-outline">
        {{ course.subject }}<span v-if="course.level"> • {{ course.level }}</span>
      </p>
      <StatusChip :tone="status.tone" :icon="status.icon" class="shrink-0">
        {{ status.label }}
      </StatusChip>
    </div>
    <h2 class="line-clamp-2 font-headline-sm text-headline-sm break-words text-on-surface">
      {{ course.title }}
    </h2>
    <p
      v-if="course.description"
      class="line-clamp-3 font-body-sm text-body-sm text-on-surface-variant"
    >
      {{ course.description }}
    </p>
    <div
      class="mt-auto flex flex-wrap items-center justify-between gap-space-sm pt-space-sm font-body-sm text-body-sm text-on-surface-variant"
    >
      <span v-if="course.publishedAt" class="inline-flex items-center gap-1">
        <MaterialIcon name="event_available" :size="16" />Công bố
        {{ formatDateTime(course.publishedAt) }}
      </span>
      <span
        class="ml-auto inline-flex items-center gap-1 font-label-md text-label-md text-secondary group-hover:underline"
      >
        {{ actionLabel }}<MaterialIcon name="arrow_forward" :size="16" />
      </span>
    </div>
  </RouterLink>
</template>
