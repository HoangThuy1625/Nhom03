<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BasePagination from '@/components/base/BasePagination.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StudentCourseCard from '@/components/features/student-courses/StudentCourseCard.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { listMyCourses } from '@/services/studentCourseService'

/**
 * Khóa học của tôi (GET /student/my-courses?page=). Bố cục lưới như trang danh mục S1 (Layout A).
 * Theo quyết định S2: không tìm kiếm, không lọc trạng thái (backend không hỗ trợ) – chỉ phân trang.
 * URL (?page=) là nguồn sự thật; page vượt trang cuối được chuyển về trang cuối; chỉ request mới nhất cập nhật trang.
 */
const route = useRoute()
const router = useRouter()

function pageFromQuery(query) {
  const page = Number.parseInt(query.page, 10)
  return Number.isInteger(page) && page > 0 ? page : 1
}

function queryForPage(page) {
  return page > 1 ? { page: String(page) } : {}
}

const courses = ref([])
const meta = ref({ currentPage: 1, lastPage: 1, total: 0, perPage: 12 })
const status = ref('loading')
const errorMessage = ref('')
let requestId = 0

async function load() {
  const current = ++requestId
  status.value = 'loading'
  const page = pageFromQuery(route.query)
  try {
    const result = await listMyCourses({ page })
    if (current !== requestId) return // bỏ kết quả của request cũ
    // ?page vượt trang cuối → chuyển về trang cuối (giữ loading, watcher sẽ tải trang hợp lệ).
    // Trang đích luôn nhỏ hơn trang yêu cầu (lastPage ≥ 1) nên không thể lặp vô hạn.
    if (page > result.meta.lastPage) {
      if (route.name === 'my-courses') {
        router.replace({ query: queryForPage(result.meta.lastPage) })
      }
      return
    }
    courses.value = result.items
    meta.value = result.meta
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    const apiError = normalizeCourseApiError(error)
    if (apiError.kind === 'forbidden') {
      router.replace({ name: 'forbidden' })
      return
    }
    errorMessage.value = apiError.message
    status.value = 'error'
  }
}

watch(
  () => route.query,
  () => {
    if (route.name !== 'my-courses') return
    load()
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  requestId++ // request đang chạy không được cập nhật trang hay điều hướng sau khi rời trang
})

function goToPage(page) {
  if (page === pageFromQuery(route.query)) return
  router.replace({ query: queryForPage(page) })
}
</script>

<template>
  <div class="mx-auto flex w-full max-w-7xl flex-col gap-space-xl">
    <header class="flex flex-col gap-space-xs">
      <h1 class="font-headline-lg text-headline-lg text-on-surface">Khóa học của tôi</h1>
      <p class="max-w-2xl font-body-md text-body-md text-on-surface-variant">
        Các khóa học bạn đã đăng ký, mới đăng ký gần nhất ở trên cùng.
      </p>
    </header>

    <div
      v-if="status === 'loading'"
      class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3"
      aria-busy="true"
      aria-label="Đang tải khóa học của bạn"
    >
      <SkeletonBlock v-for="index in 6" :key="index" class="h-52 rounded-xl" />
    </div>
    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được khóa học của bạn">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>
    <EmptyState
      v-else-if="courses.length === 0"
      icon="bookmark"
      title="Bạn chưa đăng ký khóa học nào"
      description="Khám phá danh mục và đăng ký khóa học đầu tiên để bắt đầu học."
    >
      <BaseButton variant="dark" icon-left="school" :to="{ name: 'courses' }">
        Xem danh mục khóa học
      </BaseButton>
    </EmptyState>
    <ul v-else class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3">
      <li v-for="course in courses" :key="course.enrollment.id">
        <StudentCourseCard :course="course" show-enrollment-details from="my-courses" />
      </li>
    </ul>

    <BasePagination
      v-if="status === 'ready' && meta.lastPage > 1"
      :current-page="meta.currentPage"
      :last-page="meta.lastPage"
      :total="meta.total"
      unit="khóa học"
      @change="goToPage"
    />
  </div>
</template>
