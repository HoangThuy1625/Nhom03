<script setup>
import { ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import { formatVideoDuration } from '@/config/documentTypes'
import { addVideoMaterial, MATERIAL_SORT_ORDER_MAX } from '@/services/adminCourseMaterialService'
import { normalizeCourseApiError } from '@/services/courseApiError'

/**
 * Thêm học liệu video YouTube vào khóa học (POST /materials/videos: title, youtube_url, duration_seconds, sort_order?).
 * Backend kiểm tra lại liên kết (mã video 11 ký tự) và thời lượng; không gọi YouTube nên thời lượng do admin nhập –
 * tiến độ xem video của sinh viên tính theo con số này. Được phép cả sau khi đã có enrollment.
 */
const props = defineProps({
  courseId: { type: [Number, String], required: true },
})

const emit = defineEmits(['added'])

/** Giới hạn khớp backend (StoreCourseVideoRequest::MAX_DURATION_SECONDS) */
const MAX_DURATION_SECONDS = 14400

const title = ref('')
const youtubeUrl = ref('')
const duration = ref('')
const sortOrder = ref('')
const titleError = ref('')
const urlError = ref('')
const durationError = ref('')
const sortOrderError = ref('')
const saving = ref(false)
const errorMessage = ref('')
const successMessage = ref('')

/** "750" → 750; "12:30" → 750; "1:02:05" → 3725; không hợp lệ → null */
function parseDuration(text) {
  const value = String(text ?? '').trim()
  if (/^\d+$/.test(value)) return Number(value)
  // Có giờ: phút 0–59; không có giờ: phút tùy ý (vd "75:00")
  const withHours = value.match(/^(\d+):([0-5]?\d):([0-5]\d)$/)
  if (withHours)
    return Number(withHours[1]) * 3600 + Number(withHours[2]) * 60 + Number(withHours[3])
  const minutesOnly = value.match(/^(\d+):([0-5]\d)$/)
  if (minutesOnly) return Number(minutesOnly[1]) * 60 + Number(minutesOnly[2])
  return null
}

function validateDuration() {
  if (String(duration.value ?? '').trim() === '') return 'Vui lòng nhập thời lượng video.'
  const seconds = parseDuration(duration.value)
  if (seconds === null) return 'Nhập dạng phút:giây (12:30), giờ:phút:giây (1:02:05) hoặc số giây.'
  if (seconds < 1) return 'Thời lượng video phải từ 1 giây.'
  if (seconds > MAX_DURATION_SECONDS)
    return 'Thời lượng video không được vượt quá 4 giờ (14400 giây).'
  return ''
}

function validateSortOrder() {
  const text = String(sortOrder.value ?? '').trim()
  if (text === '') return ''
  if (!/^\d+$/.test(text)) return 'Thứ tự hiển thị phải là số nguyên không âm.'
  if (Number(text) > MATERIAL_SORT_ORDER_MAX)
    return `Thứ tự hiển thị không được vượt quá ${MATERIAL_SORT_ORDER_MAX}.`
  return ''
}

function reset() {
  title.value = ''
  youtubeUrl.value = ''
  duration.value = ''
  sortOrder.value = ''
}

async function submit() {
  if (saving.value) return
  errorMessage.value = ''
  successMessage.value = ''
  titleError.value = title.value.trim() === '' ? 'Vui lòng nhập tên video.' : ''
  if (title.value.trim().length > 255) titleError.value = 'Tên video không được vượt quá 255 ký tự.'
  urlError.value = youtubeUrl.value.trim() === '' ? 'Vui lòng nhập liên kết YouTube.' : ''
  durationError.value = validateDuration()
  sortOrderError.value = validateSortOrder()
  if (titleError.value || urlError.value || durationError.value || sortOrderError.value) return

  saving.value = true
  try {
    const text = String(sortOrder.value ?? '').trim()
    const material = await addVideoMaterial(props.courseId, {
      title: title.value,
      youtubeUrl: youtubeUrl.value,
      durationSeconds: parseDuration(duration.value),
      sortOrder: text === '' ? null : Number(text),
    })
    successMessage.value = `Đã thêm video “${material.title}” (${formatVideoDuration(material.video?.durationSeconds ?? Number.NaN)}).`
    reset()
    emit('added', material)
  } catch (error) {
    const apiError = normalizeCourseApiError(error, { notFoundMessage: 'Không tìm thấy khóa học.' })
    titleError.value = apiError.fieldErrors.title ?? ''
    urlError.value = apiError.fieldErrors.youtube_url ?? ''
    durationError.value = apiError.fieldErrors.duration_seconds ?? ''
    sortOrderError.value = apiError.fieldErrors.sort_order ?? ''
    errorMessage.value =
      titleError.value || urlError.value || durationError.value || sortOrderError.value
        ? ''
        : apiError.message
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <form
    class="flex flex-col gap-space-md rounded-xl border border-dashed border-outline-variant/60 p-space-md"
    novalidate
    data-testid="material-video-form"
    @submit.prevent="submit"
  >
    <div class="flex flex-col gap-1">
      <h3 class="font-headline-sm text-headline-sm text-on-surface">Thêm video YouTube</h3>
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        Dán liên kết dạng youtube.com/watch?v=…, youtu.be/…, /embed/… hoặc /shorts/…. Hệ thống không
        tự lấy thời lượng từ YouTube: hãy nhập đúng thời lượng vì tiến độ xem của sinh viên được
        tính theo con số này.
      </p>
    </div>
    <BaseInput
      v-model="youtubeUrl"
      label="Liên kết YouTube"
      placeholder="https://www.youtube.com/watch?v=..."
      icon-left="smart_display"
      required
      :error="urlError"
      :disabled="saving"
    />
    <div class="grid gap-space-md md:grid-cols-[1fr_160px_200px]">
      <BaseInput
        v-model="title"
        label="Tên video"
        required
        :error="titleError"
        :disabled="saving"
      />
      <BaseInput
        v-model="duration"
        label="Thời lượng"
        placeholder="12:30"
        hint="phút:giây hoặc giờ:phút:giây"
        required
        :error="durationError"
        :disabled="saving"
      />
      <BaseInput
        v-model="sortOrder"
        label="Thứ tự hiển thị"
        inputmode="numeric"
        hint="Để trống: xếp cuối danh sách."
        :error="sortOrderError"
        :disabled="saving"
      />
    </div>
    <BaseAlert v-if="errorMessage" tone="error">{{ errorMessage }}</BaseAlert>
    <BaseAlert v-if="successMessage" tone="success">{{ successMessage }}</BaseAlert>
    <div class="flex justify-end">
      <BaseButton type="submit" variant="dark" icon-left="video_call" :loading="saving">
        {{ saving ? 'Đang thêm...' : 'Thêm video' }}
      </BaseButton>
    </div>
  </form>
</template>
