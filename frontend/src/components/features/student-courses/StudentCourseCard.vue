<script setup>
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import MaterialIcon from '@/components/base/MaterialIcon.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import { enrollmentLabel } from '@/config/studentCourses'
import { formatDateTime } from '@/utils/format'

/**
 * Thẻ khóa học (Stitch "Danh mục khóa học": môn học • trình độ, tiêu đề, mô tả, nút hành động).
 * Chỉ hiển thị trường có trong StudentCourseResource – không có ảnh bìa, giảng viên, đánh giá, số bài/giờ, tiến độ.
 *
 * - Mặc định (danh mục /courses): ngày công bố + nhãn đăng ký.
 * - `showEnrollmentDetails` (Khóa học của tôi): ngày đăng ký, ngày hoàn thành (nếu có) và nhãn
 *   "Ngừng nhận đăng ký mới" khi khóa học đã gỡ công bố (sinh viên đã đăng ký vẫn vào được).
 * - `from`: nguồn điều hướng gửi kèm sang trang chi tiết để nút quay lại về đúng trang (chỉ nhận giá trị đã biết).
 */
const props = defineProps({
  course: { type: Object, required: true },
  showEnrollmentDetails: { type: Boolean, default: false },
  from: {
    type: String,
    default: null,
    validator: (value) => value === null || value === 'my-courses' || value === 'dashboard',
  },
})

const status = computed(() => enrollmentLabel(props.course.enrollment))
const actionLabel = computed(() => (props.course.enrollment ? 'Vào khóa học' : 'Xem và đăng ký'))
const detailRoute = computed(() => ({
  name: 'course-detail',
  params: { id: props.course.id },
  ...(props.from ? { query: { from: props.from } } : {}),
}))
const stoppedEnrolling = computed(() => props.showEnrollmentDetails && !props.course.isPublished)
</script>

<template>
  <RouterLink
    :to="detailRoute"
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
    <StatusChip v-if="stoppedEnrolling" tone="warning" icon="block" class="self-start">
      Ngừng nhận đăng ký mới
    </StatusChip>
    <p
      v-if="course.description"
      class="line-clamp-3 font-body-sm text-body-sm text-on-surface-variant"
    >
      {{ course.description }}
    </p>
    <div
      class="mt-auto flex flex-wrap items-center justify-between gap-space-sm pt-space-sm font-body-sm text-body-sm text-on-surface-variant"
    >
      <span v-if="showEnrollmentDetails && course.enrollment" class="flex flex-col gap-1">
        <span class="inline-flex items-center gap-1">
          <MaterialIcon name="how_to_reg" :size="16" />Đăng ký
          {{ formatDateTime(course.enrollment.enrolledAt) }}
        </span>
        <span v-if="course.enrollment.completedAt" class="inline-flex items-center gap-1">
          <MaterialIcon name="workspace_premium" :size="16" />Hoàn thành
          {{ formatDateTime(course.enrollment.completedAt) }}
        </span>
      </span>
      <span v-else-if="course.publishedAt" class="inline-flex items-center gap-1">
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
