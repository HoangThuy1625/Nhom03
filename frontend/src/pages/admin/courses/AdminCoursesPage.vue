<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BasePagination from '@/components/base/BasePagination.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import CourseStatusChip from '@/components/features/admin-courses/CourseStatusChip.vue'
import { COURSE_STATUS_FILTERS } from '@/config/courseAdmin'
import { listCourses } from '@/services/adminCourseService'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { formatDateTime } from '@/utils/format'

/**
 * Danh sách khóa học (GET /admin/courses?status=&q=&page=). Bố cục theo Stitch "Danh mục khóa học & Quản trị học
 * phần": tiêu đề + nút tạo, ô tìm kiếm, chip lọc, lưới thẻ, phân trang. URL là nguồn sự thật của bộ lọc.
 * Không có ảnh bìa (F6) và không hiển thị dữ liệu cá nhân sinh viên – chỉ số lượt đăng ký (R5).
 */
const SEARCH_DEBOUNCE_MS = 350
const route = useRoute()
const router = useRouter()

function filtersFromQuery(query) {
  const page = Number.parseInt(query.page, 10)
  return {
    q: typeof query.q === 'string' ? query.q : '',
    status: ['draft', 'published'].includes(query.status) ? query.status : '',
    page: Number.isInteger(page) && page > 0 ? page : 1,
  }
}

function queryFromFilters(filters) {
  return Object.fromEntries(
    Object.entries({
      q: filters.q.trim(),
      status: filters.status,
      page: filters.page > 1 ? String(filters.page) : '',
    }).filter(([, value]) => value),
  )
}

const filters = ref(filtersFromQuery(route.query))
const courses = ref([])
const meta = ref({ currentPage: 1, lastPage: 1, total: 0, perPage: 10 })
const status = ref('loading')
const errorMessage = ref('')
let requestId = 0
let searchTimer = null

async function load() {
  const current = ++requestId
  status.value = 'loading'
  try {
    const result = await listCourses(filtersFromQuery(route.query))
    if (current !== requestId) return // bỏ kết quả của request cũ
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
    if (route.name !== 'admin-courses') return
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

onBeforeUnmount(() => clearTimeout(searchTimer))

function setStatus(value) {
  filters.value = { ...filters.value, status: value, page: 1 }
}

function goToPage(page) {
  filters.value = { ...filters.value, page }
}

function onSearch(event) {
  filters.value = { ...filters.value, q: event.target.value, page: 1 }
}
</script>

<template>
  <div class="mx-auto flex w-full max-w-7xl flex-col gap-space-xl">
    <header class="flex flex-col gap-space-md lg:flex-row lg:items-end lg:justify-between">
      <div class="flex flex-col gap-space-xs">
        <p class="font-label-md text-label-md text-secondary uppercase">Khu vực quản trị</p>
        <h1 class="font-headline-lg text-headline-lg text-on-surface">Quản lý khóa học</h1>
        <p class="max-w-2xl font-body-md text-body-md text-on-surface-variant">
          Tạo khóa học, quản lý học liệu, quiz, điều kiện hoàn thành và công bố khóa học cho sinh
          viên.
        </p>
      </div>
      <BaseButton variant="dark" icon-left="add_circle" :to="{ name: 'admin-course-create' }">
        Tạo khóa học
      </BaseButton>
    </header>

    <div class="flex flex-col gap-space-md">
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
          maxlength="100"
          placeholder="Tìm theo tiêu đề hoặc môn học..."
          class="h-12 w-full rounded-xl border border-outline-variant/30 bg-surface-container-lowest pr-4 pl-11 font-body-md text-body-md text-on-surface shadow-sm focus:ring-2 focus:ring-secondary/20 focus:outline-none"
          @input="onSearch"
        />
      </label>
      <div class="flex flex-wrap gap-space-xs" role="group" aria-label="Lọc theo trạng thái">
        <button
          v-for="option in COURSE_STATUS_FILTERS"
          :key="option.value"
          type="button"
          class="rounded-full px-space-md py-2 font-label-md text-label-md transition-colors"
          :class="
            filters.status === option.value
              ? 'bg-primary text-on-primary'
              : 'bg-surface-container-lowest text-on-surface shadow-sm hover:bg-surface-container-low'
          "
          :aria-pressed="filters.status === option.value"
          @click="setStatus(option.value)"
        >
          {{ option.label }}
        </button>
      </div>
    </div>

    <div v-if="status === 'loading'" class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3">
      <SkeletonBlock v-for="index in 6" :key="index" class="h-48 rounded-xl" />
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
      :title="filters.q || filters.status ? 'Không có khóa học phù hợp' : 'Chưa có khóa học nào'"
      :description="
        filters.q || filters.status
          ? 'Thử đổi từ khóa hoặc bộ lọc.'
          : 'Tạo khóa học đầu tiên để bắt đầu.'
      "
    >
      <BaseButton
        v-if="!filters.q && !filters.status"
        variant="dark"
        icon-left="add_circle"
        :to="{ name: 'admin-course-create' }"
      >
        Tạo khóa học
      </BaseButton>
    </EmptyState>
    <ul v-else class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3">
      <li v-for="course in courses" :key="course.id">
        <RouterLink
          :to="{ name: 'admin-course-detail', params: { id: course.id } }"
          class="flex h-full flex-col gap-space-sm rounded-xl bg-surface-container-lowest p-space-md shadow-sm transition-shadow hover:shadow-tier-2 focus:ring-2 focus:ring-secondary/30 focus:outline-none"
        >
          <div class="flex items-start justify-between gap-space-sm">
            <p class="font-label-sm text-label-sm text-outline">
              {{ course.subject }}<span v-if="course.level"> • {{ course.level }}</span>
            </p>
            <CourseStatusChip :status="course.status" />
          </div>
          <h2 class="line-clamp-2 font-headline-sm text-headline-sm text-on-surface">
            {{ course.title }}
          </h2>
          <p
            v-if="course.description"
            class="line-clamp-2 font-body-sm text-body-sm text-on-surface-variant"
          >
            {{ course.description }}
          </p>
          <div
            class="mt-auto flex flex-wrap items-center gap-x-space-md gap-y-1 pt-space-sm font-body-sm text-body-sm text-on-surface-variant"
          >
            <span class="inline-flex items-center gap-1">
              <MaterialIcon name="group" :size="16" />{{ course.enrollmentsCount ?? 0 }} lượt đăng
              ký
            </span>
            <span class="inline-flex items-center gap-1">
              <MaterialIcon name="schedule" :size="16" />{{ formatDateTime(course.updatedAt) }}
            </span>
          </div>
        </RouterLink>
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
