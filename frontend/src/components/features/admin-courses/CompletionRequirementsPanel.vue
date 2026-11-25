<script setup>
import { reactive, ref, watch } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import { useFormValidation } from '@/composables/useFormValidation'
import { saveCompletionRequirements } from '@/services/adminCourseService'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { formatDateTime } from '@/utils/format'

/**
 * Điều kiện hoàn thành (PUT /completion-requirements) – đúng 3 trường của UpdateCompletionRequirementsRequest:
 *   min_final_score 0–100 (tối đa 2 chữ số thập phân), required_learning_material_percent 0–100 (số nguyên),
 *   video_watch_threshold_percent 1–100 (số nguyên).
 * Từ enrollment đầu tiên, backend trả 422 course_structure_locked – hiển thị đúng thông báo, không báo thành công.
 */
const props = defineProps({
  courseId: { type: [Number, String], required: true },
  requirement: { type: Object, default: null },
  enrollmentsCount: { type: Number, default: null },
})

const emit = defineEmits(['saved'])

const values = reactive({
  minFinalScore: '',
  requiredLearningMaterialPercent: '',
  videoWatchThresholdPercent: '',
})

/** updatedAt của bản ghi đã điền vào form – bỏ qua lần tải lại trong nền có cùng dữ liệu */
let appliedUpdatedAt
function fillFrom(requirement) {
  appliedUpdatedAt = requirement?.updatedAt ?? null
  values.minFinalScore = requirement?.minFinalScore ?? ''
  values.requiredLearningMaterialPercent = requirement?.requiredLearningMaterialPercent ?? ''
  values.videoWatchThresholdPercent = requirement?.videoWatchThresholdPercent ?? ''
}

// Chỉ nạp lại khi dữ liệu trên server thực sự đổi: trang cha tải lại khóa học trong nền sau mỗi thao tác,
// không được ghi đè giá trị người dùng đang nhập
watch(
  () => props.requirement?.updatedAt ?? null,
  (updatedAt) => {
    if (updatedAt !== appliedUpdatedAt) fillFrom(props.requirement)
  },
  { immediate: true },
)

function numberRule({ min, max, integer, label }) {
  return (value) => {
    const text = String(value ?? '').trim()
    if (text === '') return `Vui lòng nhập ${label}.`
    if (!/^-?\d+(\.\d+)?$/.test(text))
      return `${label[0].toUpperCase()}${label.slice(1)} phải là số.`
    if (integer && !/^-?\d+$/.test(text))
      return `${label[0].toUpperCase()}${label.slice(1)} phải là số nguyên.`
    if (!integer && /\.\d{3,}$/.test(text)) return 'Điểm tối thiểu có tối đa 2 chữ số thập phân.'
    const number = Number(text)
    if (number < min || number > max)
      return `${label[0].toUpperCase()}${label.slice(1)} phải từ ${min} đến ${max}.`
    return ''
  }
}

const { errors, touch, validateAll, setFieldErrors } = useFormValidation(values, {
  minFinalScore: numberRule({ min: 0, max: 100, integer: false, label: 'điểm tối thiểu' }),
  requiredLearningMaterialPercent: numberRule({
    min: 0,
    max: 100,
    integer: true,
    label: 'tỷ lệ học liệu',
  }),
  videoWatchThresholdPercent: numberRule({
    min: 1,
    max: 100,
    integer: true,
    label: 'ngưỡng xem video',
  }),
})

const FIELD_MAP = {
  min_final_score: 'minFinalScore',
  required_learning_material_percent: 'requiredLearningMaterialPercent',
  video_watch_threshold_percent: 'videoWatchThresholdPercent',
}

const saving = ref(false)
const errorMessage = ref('')
const successMessage = ref('')

async function save() {
  if (saving.value) return
  successMessage.value = ''
  errorMessage.value = ''
  if (!validateAll()) return
  saving.value = true
  try {
    const { requirement, created } = await saveCompletionRequirements(props.courseId, {
      minFinalScore: Number(String(values.minFinalScore).trim()),
      requiredLearningMaterialPercent: Number(
        String(values.requiredLearningMaterialPercent).trim(),
      ),
      videoWatchThresholdPercent: Number(String(values.videoWatchThresholdPercent).trim()),
    })
    successMessage.value = created
      ? 'Đã tạo điều kiện hoàn thành.'
      : 'Đã cập nhật điều kiện hoàn thành.'
    // Hiển thị giá trị server đã lưu (vd: "65.50") ngay; lần tải lại khóa học sau đó có cùng updatedAt sẽ được bỏ qua
    fillFrom(requirement)
    emit('saved', requirement)
  } catch (error) {
    const apiError = normalizeCourseApiError(error, {
      fieldMap: FIELD_MAP,
      notFoundMessage: 'Không tìm thấy khóa học.',
    })
    const unmatched = setFieldErrors(apiError.fieldErrors)
    errorMessage.value =
      Object.keys(apiError.fieldErrors).length > 0 && unmatched.length === 0 ? '' : apiError.message
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <BaseCard class="flex flex-col gap-space-md">
    <div class="flex flex-col gap-1">
      <h2 class="font-headline-sm text-headline-sm text-on-surface">Điều kiện hoàn thành</h2>
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        Điều kiện để sinh viên hoàn thành khóa học và nhận chứng chỉ. Bị khóa từ khi khóa học có
        sinh viên đăng ký đầu tiên.
      </p>
      <p v-if="requirement?.updatedAt" class="font-label-sm text-label-sm text-outline">
        Cập nhật lần cuối: {{ formatDateTime(requirement.updatedAt) }}
      </p>
    </div>

    <BaseAlert v-if="enrollmentsCount > 0" tone="info">
      Khóa học đã có {{ enrollmentsCount }} lượt đăng ký – máy chủ sẽ từ chối mọi thay đổi điều kiện
      hoàn thành.
    </BaseAlert>
    <BaseAlert v-if="!requirement" tone="warning">
      Khóa học chưa có điều kiện hoàn thành (bắt buộc trước khi công bố).
    </BaseAlert>

    <form class="flex flex-col gap-space-md" novalidate @submit.prevent="save">
      <div class="grid gap-space-md md:grid-cols-3">
        <BaseInput
          v-model="values.minFinalScore"
          label="Điểm tối thiểu (0–100)"
          inputmode="decimal"
          hint="Tối đa 2 chữ số thập phân."
          :error="errors.minFinalScore"
          :disabled="saving"
          required
          @blur="touch('minFinalScore')"
        />
        <BaseInput
          v-model="values.requiredLearningMaterialPercent"
          label="Tỷ lệ học liệu phải hoàn thành (%)"
          inputmode="numeric"
          hint="Số nguyên 0–100."
          :error="errors.requiredLearningMaterialPercent"
          :disabled="saving"
          required
          @blur="touch('requiredLearningMaterialPercent')"
        />
        <BaseInput
          v-model="values.videoWatchThresholdPercent"
          label="Ngưỡng xem video (%)"
          inputmode="numeric"
          hint="Số nguyên 1–100."
          :error="errors.videoWatchThresholdPercent"
          :disabled="saving"
          required
          @blur="touch('videoWatchThresholdPercent')"
        />
      </div>
      <BaseAlert v-if="errorMessage" tone="error">{{ errorMessage }}</BaseAlert>
      <BaseAlert v-if="successMessage" tone="success">{{ successMessage }}</BaseAlert>
      <div class="flex justify-end">
        <BaseButton type="submit" variant="dark" icon-left="save" :loading="saving">
          {{ saving ? 'Đang lưu...' : 'Lưu điều kiện' }}
        </BaseButton>
      </div>
    </form>
  </BaseCard>
</template>
