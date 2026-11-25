<script setup>
import { computed, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import { publishCourse, unpublishCourse } from '@/services/adminCourseService'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { formatDateTime } from '@/utils/format'

import ConfirmActionDialog from './ConfirmActionDialog.vue'
import CourseStatusChip from './CourseStatusChip.vue'

/**
 * Công bố / gỡ công bố (POST /publish, /unpublish). Trạng thái chỉ đổi sau khi server xác nhận: component phát
 * `updated` với khóa học server trả về. Điều kiện chưa đạt lấy từ `publication.failed_conditions` (GET chi tiết)
 * hoặc từ lỗi 422 course_not_publishable.
 */
const props = defineProps({
  course: { type: Object, required: true },
})

const emit = defineEmits(['updated'])

const isPublished = computed(() => props.course.status === 'published')
/** Điều kiện chưa đạt mới nhất từ lỗi công bố; null → dùng dữ liệu kiểm tra của GET chi tiết */
const publishFailures = ref(null)
const failedConditions = computed(
  () => publishFailures.value ?? props.course.publication?.failedConditions ?? [],
)

const dialog = ref(null) // 'publish' | 'unpublish' | null
const busy = ref(false)
const dialogError = ref('')
const reasonError = ref('')
const successMessage = ref('')

const isDialogOpen = computed({
  get: () => dialog.value !== null,
  set: (open) => {
    if (!open && !busy.value) dialog.value = null
  },
})

function open(kind) {
  dialogError.value = ''
  reasonError.value = ''
  successMessage.value = ''
  dialog.value = kind
}

async function confirm(reason) {
  if (busy.value) return
  busy.value = true
  dialogError.value = ''
  reasonError.value = ''
  try {
    const updated =
      dialog.value === 'publish'
        ? await publishCourse(props.course.id)
        : await unpublishCourse(props.course.id, reason)
    publishFailures.value = null
    successMessage.value =
      dialog.value === 'publish' ? 'Đã công bố khóa học.' : 'Đã gỡ công bố khóa học.'
    dialog.value = null
    emit('updated', updated)
  } catch (error) {
    const apiError = normalizeCourseApiError(error, { notFoundMessage: 'Không tìm thấy khóa học.' })
    if (apiError.code === 'course_not_publishable') {
      publishFailures.value = apiError.failedConditions
      dialog.value = null
    }
    reasonError.value = apiError.fieldErrors.reason ?? ''
    dialogError.value = apiError.code === 'course_not_publishable' ? '' : apiError.message
    if (apiError.code === 'course_already_published' || apiError.code === 'course_not_published') {
      // Trạng thái trên server đã khác giao diện: tải lại chi tiết
      emit('updated', null)
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <BaseCard class="flex flex-col gap-space-md">
    <div class="flex flex-col gap-space-sm sm:flex-row sm:items-start sm:justify-between">
      <div class="flex flex-col gap-1">
        <h2 class="font-headline-sm text-headline-sm text-on-surface">Trạng thái công bố</h2>
        <div
          class="flex flex-wrap items-center gap-space-sm font-body-sm text-body-sm text-on-surface-variant"
        >
          <CourseStatusChip :status="course.status" />
          <span v-if="course.publishedAt"
            >Công bố gần nhất: {{ formatDateTime(course.publishedAt) }}</span
          >
        </div>
      </div>
      <div class="flex flex-wrap gap-space-sm">
        <BaseButton
          v-if="!isPublished"
          variant="dark"
          icon-left="publish"
          :disabled="busy"
          @click="open('publish')"
        >
          Công bố khóa học
        </BaseButton>
        <BaseButton
          v-else
          variant="secondary"
          icon-left="unpublished"
          :disabled="busy"
          @click="open('unpublish')"
        >
          Gỡ công bố
        </BaseButton>
      </div>
    </div>

    <BaseAlert v-if="successMessage" tone="success">{{ successMessage }}</BaseAlert>

    <div v-if="!isPublished">
      <BaseAlert v-if="failedConditions.length === 0" tone="success" title="Đủ điều kiện công bố">
        Khóa học đã đáp ứng các điều kiện kiểm tra hiện tại. Máy chủ sẽ kiểm tra lại khi công bố.
      </BaseAlert>
      <BaseAlert v-else tone="warning" title="Chưa đủ điều kiện công bố">
        <ul class="mt-space-xs flex flex-col gap-1">
          <li
            v-for="(condition, index) in failedConditions"
            :key="`${condition.code}-${index}`"
            class="flex gap-space-xs"
          >
            <MaterialIcon name="close" :size="16" class="mt-0.5 shrink-0" />
            <span>
              {{ condition.message }}
              <span v-if="condition.quizId" class="text-on-surface-variant"
                >(quiz #{{ condition.quizId }})</span
              >
            </span>
          </li>
        </ul>
        <p class="mt-space-xs">
          Quiz bắt buộc phải do AI tạo và được duyệt – chức năng tạo quiz AI thuộc giai đoạn P0.2c,
          hiện chưa khả dụng.
        </p>
      </BaseAlert>
    </div>
    <p v-else class="font-body-sm text-body-sm text-on-surface-variant">
      Gỡ công bố: khóa học không còn trong danh mục và không nhận đăng ký mới; sinh viên đã đăng ký
      vẫn tiếp tục học.
    </p>

    <ConfirmActionDialog
      v-model:open="isDialogOpen"
      :title="dialog === 'publish' ? 'Công bố khóa học?' : 'Gỡ công bố khóa học?'"
      :confirm-label="dialog === 'publish' ? 'Công bố' : 'Gỡ công bố'"
      :busy-label="dialog === 'publish' ? 'Đang công bố...' : 'Đang gỡ công bố...'"
      :confirm-icon="dialog === 'publish' ? 'publish' : 'unpublished'"
      :tone="dialog === 'publish' ? 'primary' : 'danger'"
      :busy="busy"
      :error-message="dialogError"
      :reason-label="dialog === 'unpublish' ? 'Lý do gỡ công bố' : ''"
      :reason-error="reasonError"
      @confirm="confirm"
    >
      <p v-if="dialog === 'publish'">
        Khóa học <strong class="text-on-surface">“{{ course.title }}”</strong> sẽ xuất hiện trong
        danh mục và sinh viên có thể đăng ký. Máy chủ kiểm tra lại toàn bộ điều kiện công bố.
      </p>
      <p v-else>
        Khóa học <strong class="text-on-surface">“{{ course.title }}”</strong> sẽ bị ẩn khỏi danh
        mục. Sinh viên đã đăng ký vẫn truy cập được. Lý do được lưu vào lịch sử trạng thái.
      </p>
    </ConfirmActionDialog>
  </BaseCard>
</template>
