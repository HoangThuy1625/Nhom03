<script setup>
import { computed } from 'vue'

import MaterialIcon from '@/components/base/MaterialIcon.vue'

import { formatDuration, formatScore } from './analyticsFormat'

/**
 * Hàng ô số liệu tổng quan (dữ liệu thật từ GET /student/analytics). Mỗi ô: nhãn, giá trị chính, dòng chú thích.
 */
const props = defineProps({
  analytics: { type: Object, required: true },
})

const tiles = computed(() => {
  const { courses, materials, quizzes, certificates, studyTime } = props.analytics
  return [
    {
      key: 'courses',
      icon: 'school',
      label: 'Khóa học',
      value: String(courses.enrolled),
      note: `${courses.completed} hoàn thành · ${courses.in_progress} đang học`,
    },
    {
      key: 'materials',
      icon: 'menu_book',
      label: 'Học liệu đã hoàn thành',
      value: `${materials.completed}/${materials.total}`,
      note: 'Trong các khóa học đã đăng ký',
    },
    {
      key: 'score',
      icon: 'grade',
      label: 'Điểm quiz trung bình',
      value: formatScore(quizzes.averageScore),
      note:
        quizzes.bestScore === null
          ? 'Chưa có bài quiz chính thức'
          : `Cao nhất ${formatScore(quizzes.bestScore)} · ${quizzes.attempts} lượt làm`,
    },
    {
      key: 'time',
      icon: 'schedule',
      label: 'Thời gian học ghi nhận',
      value: formatDuration(studyTime.totalSeconds),
      note: `Quiz ${formatDuration(studyTime.quizSeconds)} · Video ${formatDuration(studyTime.videoSeconds)}`,
    },
    {
      key: 'certificates',
      icon: 'workspace_premium',
      label: 'Chứng chỉ',
      value: String(certificates.issued),
      note: 'Đang có hiệu lực',
    },
  ]
})
</script>

<template>
  <ul
    class="grid grid-cols-1 gap-space-md sm:grid-cols-2 xl:grid-cols-5"
    data-testid="analytics-tiles"
  >
    <li
      v-for="tile in tiles"
      :key="tile.key"
      class="flex flex-col gap-space-xs rounded-xl border border-outline-variant/40 bg-surface-container-lowest p-space-md shadow-tier-1"
      :data-tile="tile.key"
    >
      <div class="flex items-center gap-space-sm text-on-surface-variant">
        <span
          class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-secondary-fixed text-secondary"
        >
          <MaterialIcon :name="tile.icon" :size="20" />
        </span>
        <span class="font-label-md text-label-md">{{ tile.label }}</span>
      </div>
      <p class="font-headline-md text-headline-md text-on-surface" data-tile-value>
        {{ tile.value }}
      </p>
      <p class="font-body-sm text-body-sm break-words text-on-surface-variant">{{ tile.note }}</p>
    </li>
  </ul>
</template>
