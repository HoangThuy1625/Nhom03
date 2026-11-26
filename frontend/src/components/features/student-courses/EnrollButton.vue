<script setup>
import { ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseModal from '@/components/base/BaseModal.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { enrollInCourse } from '@/services/studentCourseService'

/**
 * Nút "Đăng ký khóa học" + hộp thoại xác nhận (POST /student/courses/{id}/enroll).
 * - Chỉ gọi API khi sinh viên bấm xác nhận; một request tại một thời điểm (khóa nút, bỏ qua lần bấm lặp).
 * - Không cập nhật lạc quan: chỉ phát `enrolled` sau khi server trả 201/200 hợp lệ.
 * - 404: khóa học không còn nhận đăng ký hoặc không tồn tại → phát `unavailable` (không suy đoán nguyên nhân).
 */
const props = defineProps({
  courseId: { type: [Number, String], required: true },
  courseTitle: { type: String, required: true },
})

const emit = defineEmits(['enrolled', 'unavailable'])

const isOpen = ref(false)
const submitting = ref(false)
const errorMessage = ref('')

function open() {
  errorMessage.value = ''
  isOpen.value = true
}

async function confirm() {
  if (submitting.value) return
  submitting.value = true
  errorMessage.value = ''
  try {
    const result = await enrollInCourse(props.courseId)
    isOpen.value = false
    emit('enrolled', result)
  } catch (error) {
    const apiError = normalizeCourseApiError(error, {
      notFoundMessage: 'Khóa học không còn nhận đăng ký hoặc không tồn tại.',
    })
    if (apiError.isNotFound) {
      isOpen.value = false
      emit('unavailable', apiError.message)
      return
    }
    errorMessage.value = apiError.message
  } finally {
    submitting.value = false
  }
}

/** Không cho đóng hộp thoại khi request đang chạy – kết quả luôn được hiển thị */
function onOpenChange(value) {
  if (!value && submitting.value) return
  isOpen.value = value
}
</script>

<template>
  <BaseButton variant="dark" icon-left="how_to_reg" :disabled="submitting" @click="open">
    Đăng ký khóa học
  </BaseButton>

  <BaseModal :open="isOpen" title="Đăng ký khóa học?" @update:open="onOpenChange">
    <div class="flex flex-col gap-space-md font-body-md text-body-md text-on-surface-variant">
      <p>
        Bạn sẽ đăng ký khóa học
        <strong class="break-words text-on-surface">“{{ courseTitle }}”</strong>. Sau khi đăng ký,
        khóa học xuất hiện trong danh sách khóa học của bạn.
      </p>
      <BaseAlert v-if="errorMessage" tone="error">{{ errorMessage }}</BaseAlert>
    </div>
    <template #footer>
      <BaseButton variant="secondary" :disabled="submitting" @click="onOpenChange(false)">
        Hủy
      </BaseButton>
      <BaseButton
        variant="dark"
        icon-left="how_to_reg"
        :loading="submitting"
        :disabled="submitting"
        @click="confirm"
      >
        {{ submitting ? 'Đang đăng ký...' : 'Xác nhận đăng ký' }}
      </BaseButton>
    </template>
  </BaseModal>
</template>
