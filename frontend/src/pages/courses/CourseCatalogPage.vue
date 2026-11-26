<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BasePagination from '@/components/base/BasePagination.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StudentCourseCard from '@/components/features/student-courses/StudentCourseCard.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import {
  STUDENT_COURSE_SEARCH_MAX_LENGTH,
  listCatalogCourses,
} from '@/services/studentCourseService'

/**
 * Danh mục khóa học của sinh viên (GET /student/courses?q=&page=). Bố cục theo Stitch "Danh mục khóa học"
 * (Layout A): tiêu đề, ô tìm kiếm, lưới thẻ, phân trang. URL (?q=&page=) là nguồn sự thật của bộ lọc.
 * Theo quyết định S1: chỉ có tìm kiếm – không chip môn học, không lọc trình độ, không banner AI.
 */
const SEARCH_DEBOUNCE_MS = 350
const route = useRoute()
const router = useRouter()

function filtersFromQuery(query) {
  const page = Number.parseInt(query.page, 10)
  return {
    q: typeof query.q === 'string' ? query.q.slice(0, STUDENT_COURSE_SEARCH_MAX_LENGTH) : '',
    page: Number.isInteger(page) && page > 0 ? page : 1,
  }
}

function queryFromFilters(filters) {
  return Object.fromEntries(
    Object.entries({
      q: filters.q.trim(),
      page: filters.page > 1 ? String(filters.page) : '',
    }).filter(([, value]) => value),
  )
}

const filters = ref(filtersFromQuery(route.query))
const courses = ref([])
const meta = ref({ currentPage: 1, lastPage: 1, total: 0, perPage: 12 })
const status = ref('loading')
const errorMessage = ref('')
let requestId = 0
let searchTimer = null

async function load() {
  const current = ++requestId
  status.value = 'loading'
  const requested = filtersFromQuery(route.query)
  try {
    const result = await listCatalogCourses(requested)
    if (current !== requestId) return // bỏ kết quả của request cũ
    // ?page vượt quá trang cuối (link cũ, danh sách co lại) → chuyển về trang cuối, giữ q; giữ trạng thái
    // loading, watcher route.query sẽ tải trang hợp lệ. Trang đích luôn nhỏ hơn trang yêu cầu (lastPage ≥ 1)
    // nên không thể lặp vô hạn.
    if (requested.page > result.meta.lastPage) {
      if (route.name === 'courses') {
        router.replace({ query: queryFromFilters({ ...requested, page: result.meta.lastPage }) })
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
  (query) => {
    if (route.name !== 'courses') return
    filters.value = filtersFromQuery(query)
    load()
  },
  { immediate: true },
)

watch(filters, (next, previous) => {
  clearTimeout(searchTimer)
  const nextQuery = queryFromFilters(next)
  const apply = () => {
    if (
      JSON.stringify(nextQuery) !== JSON.stringify(queryFromFilters(filtersFromQuery(route.query)))
    ) {
      router.replace({ query: nextQuery })
    }
  }
  if (next.q !== previous.q) searchTimer = setTimeout(apply, SEARCH_DEBOUNCE_MS)
  else apply()
})

onBeforeUnmount(() => {
  clearTimeout(searchTimer)
  requestId++ // request đang chạy không được cập nhật trang hay điều hướng sau khi rời trang
})

function onSearch(event) {
  filters.value = { ...filters.value, q: event.target.value, page: 1 }
}

function goToPage(page) {
  filters.value = { ...filters.value, page }
}
</script>

<template>
  <div class="mx-auto flex w-full max-w-7xl flex-col gap-space-xl">
    <header class="flex flex-col gap-space-xs">
      <h1 class="font-headline-lg text-headline-lg text-on-surface">Danh mục khóa học</h1>
      <p class="max-w-2xl font-body-md text-body-md text-on-surface-variant">
        Các khóa học đang mở đăng ký. Chọn một khóa học để xem chi tiết và đăng ký học.
      </p>
    </header>

    <label class="relative flex items-center">
      <span class="sr-only">Tìm kiếm khóa học</span>
      <MaterialIcon
        name="search"
        :size="20"
        class="pointer-events-none absolute left-4 text-outline"
      />
      <input
        type="search"
        :value="filters.q"
        :maxlength="STUDENT_COURSE_SEARCH_MAX_LENGTH"
        placeholder="Tìm kiếm khóa học theo tên hoặc môn học..."
        class="h-12 w-full rounded-xl border border-outline-variant/30 bg-surface-container-lowest pr-4 pl-11 font-body-md text-body-md text-on-surface shadow-sm focus:ring-2 focus:ring-secondary/20 focus:outline-none"
        @input="onSearch"
      />
    </label>

    <div
      v-if="status === 'loading'"
      class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3"
      aria-busy="true"
      aria-label="Đang tải danh sách khóa học"
    >
      <SkeletonBlock v-for="index in 6" :key="index" class="h-52 rounded-xl" />
    </div>
    <BaseAlert
      v-else-if="status === 'error'"
      tone="error"
      title="Không tải được danh sách khóa học"
    >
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
      :title="filters.q.trim() ? 'Không có khóa học phù hợp' : 'Chưa có khóa học nào'"
      :description="
        filters.q.trim()
          ? 'Thử tìm với từ khóa khác.'
          : 'Hiện chưa có khóa học nào được mở đăng ký. Vui lòng quay lại sau.'
      "
    />
    <ul v-else class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3">
      <li v-for="course in courses" :key="course.id">
        <StudentCourseCard :course="course" />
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
