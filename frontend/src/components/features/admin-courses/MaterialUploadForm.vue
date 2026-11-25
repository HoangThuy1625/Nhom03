<script setup>
import { computed, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import ProgressBar from '@/components/base/ProgressBar.vue'
import { DOCUMENT_ACCEPT, DOCUMENT_MAX_SIZE_MB } from '@/config/documentTypes'
import { MATERIAL_SORT_ORDER_MAX, uploadMaterial } from '@/services/adminCourseMaterialService'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { validateDocumentFile, validateDocumentTitle } from '@/utils/documentValidation'
import { formatFileSize } from '@/utils/format'

/**
 * Tải học liệu mới lên khóa học (POST /materials, multipart file, title?, sort_order?).
 * Quy tắc tệp dùng chung với tài liệu cá nhân (PDF/DOCX/PPTX/TXT ≤ 20 MB); backend kiểm tra lại nội dung tệp.
 * Môn học của học liệu do backend lấy theo khóa học. Được phép cả sau khi đã có enrollment.
 */
const props = defineProps({
  courseId: { type: [Number, String], required: true },
})

const emit = defineEmits(['uploaded'])

const fileInputRef = ref(null)
const file = ref(null)
const title = ref('')
const sortOrder = ref('')
const fileError = ref('')
const titleError = ref('')
const sortOrderError = ref('')
const uploading = ref(false)
const progress = ref(0)
const errorMessage = ref('')
const successMessage = ref('')

const fileLabel = computed(() =>
  file.value ? `${file.value.name} · ${formatFileSize(file.value.size)}` : '',
)

function onFileChange(event) {
  file.value = event.target.files?.[0] ?? null
  fileError.value = file.value ? validateDocumentFile(file.value) : ''
  successMessage.value = ''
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
  file.value = null
  title.value = ''
  sortOrder.value = ''
  progress.value = 0
  if (fileInputRef.value) fileInputRef.value.value = ''
}

async function submit() {
  if (uploading.value) return
  errorMessage.value = ''
  successMessage.value = ''
  fileError.value = validateDocumentFile(file.value)
  titleError.value = validateDocumentTitle(title.value)
  sortOrderError.value = validateSortOrder()
  if (fileError.value || titleError.value || sortOrderError.value) return

  uploading.value = true
  progress.value = 0
  try {
    const text = String(sortOrder.value ?? '').trim()
    const material = await uploadMaterial(
      props.courseId,
      { file: file.value, title: title.value, sortOrder: text === '' ? null : Number(text) },
      (percent) => (progress.value = percent),
    )
    successMessage.value = `Đã tải lên “${material.title}”.`
    reset()
    emit('uploaded', material)
  } catch (error) {
    const apiError = normalizeCourseApiError(error, { notFoundMessage: 'Không tìm thấy khóa học.' })
    fileError.value = apiError.fieldErrors.file ?? ''
    titleError.value = apiError.fieldErrors.title ?? ''
    sortOrderError.value = apiError.fieldErrors.sort_order ?? ''
    errorMessage.value =
      fileError.value || titleError.value || sortOrderError.value ? '' : apiError.message
  } finally {
    uploading.value = false
  }
}
</script>

<template>
  <form
    class="flex flex-col gap-space-md rounded-xl border border-dashed border-outline-variant/60 p-space-md"
    novalidate
    @submit.prevent="submit"
  >
    <div class="flex flex-col gap-1">
      <h3 class="font-headline-sm text-headline-sm text-on-surface">Tải học liệu mới</h3>
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        PDF, DOCX, PPTX hoặc TXT, tối đa {{ DOCUMENT_MAX_SIZE_MB }} MB. Tệp được lưu riêng tư trên
        máy chủ.
      </p>
    </div>
    <div class="flex flex-col gap-1.5">
      <label class="font-label-md text-label-md font-semibold text-on-surface" for="material-file">
        Tệp học liệu<span class="text-error" aria-hidden="true"> *</span>
      </label>
      <input
        id="material-file"
        ref="fileInputRef"
        type="file"
        :accept="DOCUMENT_ACCEPT"
        :disabled="uploading"
        :aria-invalid="fileError ? 'true' : undefined"
        class="block w-full rounded-lg border border-outline-variant/30 bg-surface-container-low font-body-sm text-body-sm text-on-surface file:mr-space-sm file:border-0 file:bg-surface-container-high file:px-space-sm file:py-2 file:font-label-md file:text-label-md"
        @change="onFileChange"
      />
      <p v-if="fileError" class="font-body-sm text-[12px] leading-4 text-error" role="alert">
        {{ fileError }}
      </p>
      <p v-else-if="fileLabel" class="font-body-sm text-[12px] leading-4 text-on-surface-variant">
        {{ fileLabel }}
      </p>
    </div>
    <div class="grid gap-space-md md:grid-cols-[1fr_200px]">
      <BaseInput
        v-model="title"
        label="Tên học liệu"
        hint="Để trống sẽ dùng tên tệp."
        :error="titleError"
        :disabled="uploading"
      />
      <BaseInput
        v-model="sortOrder"
        label="Thứ tự hiển thị"
        inputmode="numeric"
        hint="Để trống: xếp cuối danh sách."
        :error="sortOrderError"
        :disabled="uploading"
      />
    </div>
    <ProgressBar v-if="uploading" :value="progress" label="Tiến trình tải lên" show-value />
    <BaseAlert v-if="errorMessage" tone="error">{{ errorMessage }}</BaseAlert>
    <BaseAlert v-if="successMessage" tone="success">{{ successMessage }}</BaseAlert>
    <div class="flex justify-end">
      <BaseButton type="submit" variant="dark" icon-left="upload_file" :loading="uploading">
        {{ uploading ? 'Đang tải lên...' : 'Tải lên' }}
      </BaseButton>
    </div>
  </form>
</template>
