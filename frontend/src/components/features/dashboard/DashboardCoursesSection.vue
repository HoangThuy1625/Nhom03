<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StudentCourseCard from '@/components/features/student-courses/StudentCourseCard.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { listMyCourses } from '@/services/studentCourseService'

/**
 * Tổng quan – "Khóa học đang học" (S4, Q1/Q3): GET /student/my-courses?page=1&per_page=50 (một lần, không tải thêm
 * trang), lọc enrollment `in_progress` ở frontend vì backend chưa có bộ lọc trạng thái, hiển thị tối đa 3.
 * Giới hạn đã ghi nhận: nếu sinh viên có hơn 50 lượt đăng ký và khóa đang học nằm ngoài trang đầu, khối này có thể
 * không hiển thị hết (đề xuất bộ lọc status ở backend – P0.3). Không hiển thị tiến độ (backend chưa có).
 */
const FETCH_PER_PAGE = 50
const MAX_ITEMS = 3

const courses = ref([])
const status = ref('loading') // loading | ready | error
const errorMessage = ref('')
let requestId = 0

async function load() {
  const current = ++requestId
  status.value = 'loading'
  try {
    const result = await listMyCourses({ page: 1, perPage: FETCH_PER_PAGE })
    if (current !== requestId) return
    courses.value = result.items
      .filter((course) => course.enrollment?.status === 'in_progress')
      .slice(0, MAX_ITEMS)
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    const apiError = normalizeCourseApiError(error)
    errorMessage.value =
      apiError.status >= 500 ? 'Máy chủ đang gặp sự cố. Vui lòng thử lại sau.' : apiError.message
    status.value = 'error'
  }
}

onMounted(load)
onBeforeUnmount(() => {
  requestId++ // request đang chạy không cập nhật khối sau khi rời trang
})
</script>

<template>
  <section class="flex flex-col gap-space-md" aria-labelledby="dashboard-courses-heading">
    <div class="flex flex-wrap items-center justify-between gap-space-sm">
      <h2 id="dashboard-courses-heading" class="font-headline-sm text-headline-sm text-on-surface">
        Khóa học đang học
      </h2>
      <RouterLink
        :to="{ name: 'my-courses' }"
        class="inline-flex items-center gap-1 font-label-md text-label-md text-secondary hover:underline"
      >
        Xem tất cả<MaterialIcon name="arrow_forward" :size="16" />
      </RouterLink>
    </div>

    <div
      v-if="status === 'loading'"
      class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3"
      aria-busy="true"
      aria-label="Đang tải khóa học đang học"
    >
      <SkeletonBlock v-for="index in MAX_ITEMS" :key="index" class="h-48 rounded-xl" />
    </div>
    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được khóa học đang học">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>
    <EmptyState
      v-else-if="courses.length === 0"
      icon="school"
      title="Bạn chưa có khóa học đang học"
      description="Đăng ký một khóa học để bắt đầu học."
    >
      <BaseButton variant="dark" icon-left="travel_explore" :to="{ name: 'courses' }">
        Khám phá khóa học
      </BaseButton>
    </EmptyState>
    <ul v-else class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3">
      <li v-for="course in courses" :key="course.enrollment.id">
        <StudentCourseCard :course="course" show-enrollment-details from="dashboard" />
      </li>
    </ul>
  </section>
</template>
