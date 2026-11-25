<script setup>
import { onMounted, ref, watch } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import { COURSE_STATUS_LABELS } from '@/config/courseAdmin'
import { listStatusHistories } from '@/services/adminCourseService'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { formatDateTime } from '@/utils/format'

/** Lịch sử trạng thái (GET /status-histories) – chỉ đọc, theo thứ tự thời gian. `version` đổi → tải lại. */
const props = defineProps({
  courseId: { type: [Number, String], required: true },
  version: { type: Number, default: 0 },
})

const histories = ref([])
const status = ref('loading')
const errorMessage = ref('')

function label(value) {
  return value ? (COURSE_STATUS_LABELS[value]?.label ?? value) : 'Tạo mới'
}

async function load() {
  status.value = 'loading'
  try {
    histories.value = await listStatusHistories(props.courseId)
    status.value = 'ready'
  } catch (error) {
    errorMessage.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy khóa học.',
    }).message
    status.value = 'error'
  }
}

onMounted(load)
watch(() => props.version, load)
</script>

<template>
  <BaseCard class="flex flex-col gap-space-md">
    <h2 class="font-headline-sm text-headline-sm text-on-surface">Lịch sử trạng thái</h2>
    <SkeletonBlock v-if="status === 'loading'" class="h-24 w-full rounded-xl" />
    <BaseAlert v-else-if="status === 'error'" tone="error">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>
    <EmptyState v-else-if="histories.length === 0" icon="history" title="Chưa có lịch sử" />
    <ol v-else class="flex flex-col gap-space-sm">
      <li
        v-for="history in histories"
        :key="history.id"
        class="rounded-xl border border-outline-variant/30 bg-surface-container-lowest p-space-md"
      >
        <p class="font-label-lg text-label-lg text-on-surface">
          {{ label(history.fromStatus) }} → {{ label(history.toStatus) }}
        </p>
        <p class="font-body-sm text-body-sm text-on-surface-variant">
          {{ formatDateTime(history.performedAt) }}
          <span v-if="history.performedBy"> · {{ history.performedBy.fullName }}</span>
        </p>
        <p v-if="history.reason" class="mt-1 font-body-sm text-body-sm text-on-surface">
          Lý do: {{ history.reason }}
        </p>
      </li>
    </ol>
  </BaseCard>
</template>
