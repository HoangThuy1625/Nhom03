<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import AnalyticsStatTiles from '@/components/features/analytics/AnalyticsStatTiles.vue'
import CourseProgressList from '@/components/features/analytics/CourseProgressList.vue'
import LearningGoalsPanel from '@/components/features/analytics/LearningGoalsPanel.vue'
import ScoreTrendChart from '@/components/features/analytics/ScoreTrendChart.vue'
import StudyActivityChart from '@/components/features/analytics/StudyActivityChart.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { getMyAnalytics } from '@/services/studentAnalyticsService'

/**
 * Thống kê & Mục tiêu (ANALYTICS-GOALS-A) – Layout A, chỉ dữ liệu thật của chính sinh viên (GET /student/analytics,
 * /student/learning-goals). Không có thiết kế Stitch riêng cho màn hình này: dùng component dùng chung của dự án.
 * Khối thống kê và khối mục tiêu tải độc lập; thay đổi mục tiêu → tải lại thống kê (số mục tiêu quá hạn).
 */
const analytics = ref(null)
const status = ref('loading') // loading | ready | error
const errorMessage = ref('')
let requestId = 0

async function load({ silent = false } = {}) {
  const current = ++requestId
  if (!silent) status.value = 'loading'
  try {
    const result = await getMyAnalytics()
    if (current !== requestId) return
    analytics.value = result
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    if (silent && analytics.value) return // giữ số liệu đang hiển thị khi làm mới nền thất bại
    const apiError = normalizeCourseApiError(error)
    errorMessage.value =
      apiError.status >= 500 ? 'Máy chủ đang gặp sự cố. Vui lòng thử lại sau.' : apiError.message
    status.value = 'error'
  }
}

onMounted(load)
onBeforeUnmount(() => {
  requestId++
})
</script>

<template>
  <div class="mx-auto flex w-full max-w-7xl flex-col gap-space-xl">
    <header class="flex flex-col gap-space-xs">
      <h1 class="font-headline-lg text-headline-lg text-on-surface">Thống kê &amp; Mục tiêu</h1>
      <p class="font-body-md text-body-md text-on-surface-variant">
        Tiến độ học tập của bạn được tính từ dữ liệu thật: khóa học đã đăng ký, học liệu đã hoàn
        thành, bài quiz đã nộp và thời gian xem video được hệ thống ghi nhận.
      </p>
    </header>

    <section
      class="flex flex-col gap-space-md"
      aria-labelledby="analytics-heading"
      data-testid="analytics"
    >
      <h2 id="analytics-heading" class="sr-only">Số liệu tổng quan</h2>

      <div
        v-if="status === 'loading'"
        class="flex flex-col gap-space-md"
        aria-busy="true"
        aria-label="Đang tải thống kê"
      >
        <div class="grid grid-cols-1 gap-space-md sm:grid-cols-2 xl:grid-cols-5">
          <SkeletonBlock v-for="index in 5" :key="index" class="h-32 rounded-xl" />
        </div>
        <div class="grid grid-cols-1 gap-space-md lg:grid-cols-2">
          <SkeletonBlock class="h-72 rounded-xl" />
          <SkeletonBlock class="h-72 rounded-xl" />
        </div>
      </div>

      <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được thống kê">
        {{ errorMessage }}
        <div class="mt-space-sm">
          <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load()"
            >Thử lại</BaseButton
          >
        </div>
      </BaseAlert>

      <template v-else-if="analytics">
        <AnalyticsStatTiles :analytics="analytics" />

        <div class="grid grid-cols-1 gap-space-md lg:grid-cols-2">
          <BaseCard>
            <div class="mb-space-md flex flex-wrap items-center justify-between gap-space-sm">
              <h3 class="font-headline-sm text-headline-sm text-on-surface">Điểm quiz gần đây</h3>
              <StatusChip v-if="analytics.scoreHistory.length" tone="neutral">
                {{ analytics.scoreHistory.length }} bài gần nhất
              </StatusChip>
            </div>
            <ScoreTrendChart v-if="analytics.scoreHistory.length" :items="analytics.scoreHistory" />
            <EmptyState
              v-else
              icon="quiz"
              title="Chưa có bài quiz nào"
              description="Làm quiz trong khóa học để theo dõi điểm theo thời gian."
            />
          </BaseCard>

          <BaseCard>
            <div class="mb-space-md flex flex-wrap items-center justify-between gap-space-sm">
              <h3 class="font-headline-sm text-headline-sm text-on-surface">
                Thời gian học 7 ngày qua
              </h3>
              <StatusChip tone="neutral" icon="info">Quiz + video</StatusChip>
            </div>
            <StudyActivityChart :days="analytics.activity" />
            <p class="mt-space-sm font-body-sm text-body-sm text-on-surface-variant">
              Hệ thống chỉ ghi nhận thời gian làm quiz và thời gian xem video; thời gian đọc tài
              liệu không đo được.
            </p>
          </BaseCard>
        </div>

        <BaseCard>
          <h3 class="mb-space-md font-headline-sm text-headline-sm text-on-surface">
            Tiến độ theo khóa học
          </h3>
          <CourseProgressList
            v-if="analytics.courseProgress.length"
            :items="analytics.courseProgress"
          />
          <EmptyState
            v-else
            icon="school"
            title="Bạn chưa đăng ký khóa học nào"
            description="Đăng ký khóa học để bắt đầu theo dõi tiến độ."
          >
          </EmptyState>
          <div v-if="!analytics.courseProgress.length" class="mt-space-sm flex justify-center">
            <BaseButton variant="secondary" size="sm" icon-left="explore" :to="{ name: 'courses' }">
              Khám phá khóa học
            </BaseButton>
          </div>
        </BaseCard>
      </template>
    </section>

    <BaseCard>
      <LearningGoalsPanel @changed="load({ silent: true })" />
    </BaseCard>
  </div>
</template>
