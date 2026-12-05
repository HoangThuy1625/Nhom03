<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { listMyLearningAlerts } from '@/services/learningAlertService'

/**
 * Tổng quan – "Cảnh báo học tập" (LEARNING-ALERTS-3): GET /student/learning-alerts (một lần khi mở trang, Thử lại khi
 * lỗi). Dữ liệu thật do backend tính theo điều kiện hoàn thành của các khóa đang học; giữ nguyên thứ tự backend.
 * Thông điệp hiển thị dạng văn bản thuần (không v-html). Liên kết chỉ tạo từ action hợp lệ (open_course / open_quiz
 * cùng khóa học của cảnh báo) bằng route có tên – action khác/không hợp lệ → không có liên kết.
 */
const TYPE_CONFIG = Object.freeze({
  repeated_fail: { title: 'Chưa đạt quiz bắt buộc nhiều lần', icon: 'replay' },
  low_score: { title: 'Điểm tổng kết chưa đạt yêu cầu', icon: 'trending_down' },
  required_quiz_missing: { title: 'Chưa làm quiz bắt buộc', icon: 'quiz' },
  materials_incomplete: { title: 'Học liệu chưa đạt yêu cầu', icon: 'menu_book' },
})
const FALLBACK_TYPE = Object.freeze({ title: 'Cảnh báo học tập', icon: 'notifications' })

// Mức độ dùng tông cảnh báo (cam) / trung tính – không dùng màu lỗi (đỏ) cho cảnh báo học tập
const SEVERITY_CONFIG = Object.freeze({
  high: {
    label: 'Cần ưu tiên',
    tone: 'warning',
    iconClasses: 'bg-status-warning-container text-status-warning',
  },
  medium: {
    label: 'Cần chú ý',
    tone: 'neutral',
    iconClasses: 'bg-surface-container-high text-on-surface-variant',
  },
})

// Tab của trang khóa học phù hợp với loại cảnh báo khi action là open_course (trang khóa học hỗ trợ ?tab=)
const COURSE_TAB_BY_TYPE = Object.freeze({
  low_score: 'quizzes',
  materials_incomplete: 'materials',
})

const alerts = ref([])
const status = ref('loading') // loading | ready | error
const errorMessage = ref('')
let requestId = 0

const typeConfig = (alert) => TYPE_CONFIG[alert.type] ?? FALLBACK_TYPE
const severityConfig = (alert) => SEVERITY_CONFIG[alert.severity] ?? SEVERITY_CONFIG.medium

/** Đích điều hướng + nhãn nút; null khi action không hợp lệ (không hiển thị nút) */
function actionLink(alert) {
  const action = alert.action
  if (!action) return null
  if (action.type === 'open_quiz') {
    return {
      to: {
        name: 'course-quiz',
        params: { id: String(action.courseId), quizId: String(action.quizId) },
        query: { from: 'dashboard' },
      },
      label: alert.type === 'repeated_fail' ? 'Làm lại quiz' : 'Làm quiz',
      icon: 'quiz',
    }
  }
  if (action.type === 'open_course') {
    const tab = COURSE_TAB_BY_TYPE[alert.type]
    return {
      to: {
        name: 'course-detail',
        params: { id: String(action.courseId) },
        query: { ...(tab ? { tab } : {}), from: 'dashboard' },
      },
      label: 'Mở khóa học',
      icon: 'arrow_forward',
    }
  }
  return null
}

async function load() {
  const current = ++requestId
  status.value = 'loading'
  try {
    const result = await listMyLearningAlerts()
    if (current !== requestId) return
    alerts.value = result.map((alert, index) => ({
      ...alert,
      key: `${index}-${alert.type}-${alert.course.id}`,
      link: actionLink(alert),
    }))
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
  <section
    class="flex flex-col gap-space-md"
    aria-labelledby="dashboard-alerts-heading"
    data-testid="learning-alerts"
  >
    <div class="flex flex-wrap items-center gap-space-sm">
      <h2 id="dashboard-alerts-heading" class="font-headline-sm text-headline-sm text-on-surface">
        Cảnh báo học tập
      </h2>
      <StatusChip v-if="status === 'ready' && alerts.length > 0" tone="warning" icon="warning">
        {{ alerts.length }} cảnh báo
      </StatusChip>
    </div>

    <div
      v-if="status === 'loading'"
      class="flex flex-col gap-space-sm"
      aria-busy="true"
      aria-label="Đang tải cảnh báo học tập"
    >
      <SkeletonBlock v-for="index in 2" :key="index" class="h-24 rounded-xl" />
    </div>
    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được cảnh báo học tập">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>
    <div
      v-else-if="alerts.length === 0"
      class="flex items-center gap-space-sm rounded-xl border border-outline-variant/40 bg-surface-container-lowest px-space-md py-space-md"
      role="status"
    >
      <div
        class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-status-success-container text-status-success"
      >
        <MaterialIcon name="task_alt" :size="22" />
      </div>
      <div class="flex min-w-0 flex-col">
        <p class="font-label-lg text-label-lg text-on-surface">Không có cảnh báo học tập</p>
        <p class="font-body-sm text-body-sm text-on-surface-variant">
          Các khóa học đang học của bạn hiện không có điều kiện hoàn thành nào cần chú ý.
        </p>
      </div>
    </div>
    <ul v-else class="flex flex-col gap-space-sm">
      <li
        v-for="alert in alerts"
        :key="alert.key"
        class="flex flex-col gap-space-sm rounded-xl border border-outline-variant/40 bg-surface-container-lowest p-space-md sm:flex-row sm:items-start"
        :data-alert-type="alert.type"
        :data-severity="alert.severity"
      >
        <div
          class="flex size-10 shrink-0 items-center justify-center rounded-xl"
          :class="severityConfig(alert).iconClasses"
        >
          <MaterialIcon :name="typeConfig(alert).icon" :size="22" />
        </div>
        <div class="flex min-w-0 flex-1 flex-col gap-space-xs">
          <div class="flex flex-wrap items-center gap-x-space-sm gap-y-1">
            <h3 class="font-label-lg text-label-lg break-words text-on-surface">
              {{ typeConfig(alert).title }}
            </h3>
            <StatusChip :tone="severityConfig(alert).tone">{{
              severityConfig(alert).label
            }}</StatusChip>
          </div>
          <p class="flex items-center gap-1 font-label-md text-label-md text-secondary">
            <MaterialIcon name="school" :size="16" class="shrink-0" />
            <span class="min-w-0 break-words">{{ alert.course.title }}</span>
          </p>
          <p
            class="font-body-sm text-body-sm break-words whitespace-pre-line text-on-surface-variant"
          >
            {{ alert.message }}
          </p>
        </div>
        <BaseButton
          v-if="alert.link"
          variant="secondary"
          size="sm"
          :icon-left="alert.link.icon"
          :to="alert.link.to"
          class="shrink-0 self-start"
        >
          {{ alert.link.label }}
        </BaseButton>
      </li>
    </ul>
  </section>
</template>
