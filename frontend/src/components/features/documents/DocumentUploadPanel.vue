<script setup>
import { computed, reactive, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import ProgressBar from '@/components/base/ProgressBar.vue'
import { focusFirstInvalidField, useFormValidation } from '@/composables/useFormValidation'
import { DOCUMENT_ACCEPT, DOCUMENT_MAX_SIZE_MB } from '@/config/documentTypes'
import { normalizeApiError } from '@/services/apiError'
import { DOCUMENT_FIELD_MAP } from '@/services/documentService'
import { useDocumentsStore } from '@/stores/documents'
import {
  validateDocumentFile,
  validateDocumentSubject,
  validateDocumentTitle,
} from '@/utils/documentValidation'
import { formatFileSize } from '@/utils/format'

import DocumentFileIcon from './DocumentFileIcon.vue'

defineProps({
  /** Môn học đã có trong tài liệu của sinh viên – gợi ý khi nhập */
  subjects: { type: Array, default: () => [] },
})

const emit = defineEmits(['uploaded'])

const documentsStore = useDocumentsStore()

const form = reactive({ title: '', subject: '' })
const { errors, touch, validateAll, setFieldErrors } = useFormValidation(form, {
  title: validateDocumentTitle,
  subject: validateDocumentSubject,
})

const selectedFile = ref(null)
const fileError = ref('')
const isDragging = ref(false)
const isUploading = ref(false)
const progress = ref(0)
const formError = ref('')
const successMessage = ref('')
const formRef = ref(null)
const fileInputRef = ref(null)

const selectedFileType = computed(() =>
  selectedFile.value?.name.includes('.')
    ? selectedFile.value.name.split('.').pop().toLowerCase()
    : null,
)

function selectFile(file) {
  if (!file || isUploading.value) return
  selectedFile.value = file
  fileError.value = validateDocumentFile(file)
  successMessage.value = ''
  formError.value = ''
}

function onFileInputChange(event) {
  selectFile(event.target.files?.[0])
  // Cho phép chọn lại cùng một tệp sau khi đã bỏ chọn
  event.target.value = ''
}

function onDrop(event) {
  isDragging.value = false
  selectFile(event.dataTransfer?.files?.[0])
}

function openFilePicker() {
  if (!isUploading.value) fileInputRef.value?.click()
}

function clearFile() {
  selectedFile.value = null
  fileError.value = ''
}

async function handleSubmit() {
  formError.value = ''
  successMessage.value = ''
  fileError.value = validateDocumentFile(selectedFile.value)
  const isFormValid = validateAll()
  if (fileError.value || !isFormValid) {
    focusFirstInvalidField(formRef.value)
    return
  }

  isUploading.value = true
  progress.value = 0
  try {
    const document = await documentsStore.uploadDocument(
      { file: selectedFile.value, title: form.title, subject: form.subject },
      (percent) => (progress.value = percent),
    )
    successMessage.value = `Đã tải lên tài liệu “${document.title}”.`
    selectedFile.value = null
    form.title = ''
    emit('uploaded', document)
  } catch (error) {
    const apiError = normalizeApiError(error, DOCUMENT_FIELD_MAP)
    const { file: fileMessage, ...otherErrors } = apiError.fieldErrors
    if (fileMessage) fileError.value = fileMessage
    const unmatchedMessages = setFieldErrors(otherErrors)
    const hasFieldErrors =
      Boolean(fileMessage) || Object.keys(otherErrors).length > unmatchedMessages.length
    formError.value = unmatchedMessages.length
      ? unmatchedMessages.join(' ')
      : hasFieldErrors
        ? ''
        : apiError.message
  } finally {
    isUploading.value = false
  }
}
</script>

<template>
  <!-- Bố cục 8/4 theo Stitch "Upload tài liệu & tóm tắt AI": vùng tải lên + thông tin tài liệu -->
  <form
    ref="formRef"
    class="grid grid-cols-1 gap-space-lg lg:grid-cols-12"
    novalidate
    @submit.prevent="handleSubmit"
  >
    <section
      class="flex flex-col gap-space-md rounded-xl bg-surface-container-lowest p-space-lg shadow-sm lg:col-span-8"
      aria-labelledby="upload-heading"
    >
      <div class="flex flex-wrap items-center justify-between gap-space-xs">
        <div class="flex items-center gap-space-xs">
          <MaterialIcon name="upload_file" :size="22" class="text-secondary" />
          <h2 id="upload-heading" class="font-headline-sm text-headline-sm text-on-surface">
            Tải tài liệu lên
          </h2>
        </div>
        <span class="font-label-sm text-label-sm tracking-wider text-outline uppercase">
          Tối đa {{ DOCUMENT_MAX_SIZE_MB }} MB
        </span>
      </div>

      <div
        class="group relative flex cursor-pointer flex-col items-center justify-center rounded-xl p-space-xl text-center transition-all duration-300"
        :class="[
          isDragging
            ? 'bg-secondary-fixed/60 ring-2 ring-secondary'
            : 'bg-surface-container-low hover:bg-surface-container',
          fileError ? 'ring-2 ring-error/60' : '',
        ]"
        data-testid="drop-zone"
        @click="openFilePicker"
        @dragenter.prevent="isDragging = true"
        @dragover.prevent="isDragging = true"
        @dragleave.prevent="isDragging = false"
        @drop.prevent="onDrop"
      >
        <div
          class="mb-space-sm flex size-16 items-center justify-center rounded-2xl bg-secondary/10 text-secondary transition-transform group-hover:scale-110"
        >
          <MaterialIcon name="cloud_upload" :size="36" filled />
        </div>
        <p class="mb-1 font-headline-sm text-headline-sm text-on-surface">
          Kéo thả tệp tài liệu vào đây hoặc
        </p>
        <p class="mb-space-md max-w-md font-body-sm text-body-sm text-on-surface-variant">
          Hỗ trợ giáo trình PDF, Microsoft Word (.docx), PowerPoint (.pptx) và văn bản (.txt).
        </p>
        <BaseButton icon-left="folder_open" :disabled="isUploading" @click.stop="openFilePicker">
          Chọn tệp từ máy tính
        </BaseButton>
        <input
          id="document-file"
          ref="fileInputRef"
          type="file"
          class="sr-only"
          :accept="DOCUMENT_ACCEPT"
          :aria-invalid="fileError ? 'true' : undefined"
          :aria-describedby="fileError ? 'document-file-message' : undefined"
          tabindex="-1"
          @change="onFileInputChange"
        />
      </div>

      <div
        v-if="selectedFile"
        class="flex items-center gap-space-sm rounded-xl bg-surface-container-low p-space-sm"
        data-testid="selected-file"
      >
        <DocumentFileIcon :type="selectedFileType" :size="28" />
        <div class="min-w-0 flex-1">
          <p
            class="truncate font-label-lg text-label-lg text-on-surface"
            :title="selectedFile.name"
          >
            {{ selectedFile.name }}
          </p>
          <p class="font-label-sm text-label-sm text-on-surface-variant">
            {{ formatFileSize(selectedFile.size) }}
          </p>
        </div>
        <button
          v-if="!isUploading"
          type="button"
          class="rounded-lg p-1 text-outline transition-colors hover:bg-surface-container hover:text-on-surface"
          aria-label="Bỏ chọn tệp"
          @click="clearFile"
        >
          <MaterialIcon name="close" :size="20" />
        </button>
      </div>

      <p
        v-if="fileError"
        id="document-file-message"
        class="text-[12px] leading-4 text-error"
        role="alert"
      >
        {{ fileError }}
      </p>

      <ProgressBar
        v-if="isUploading"
        :value="progress"
        label="Đang tải lên..."
        show-value
        size="sm"
      />
    </section>

    <section
      class="flex flex-col gap-space-md rounded-xl bg-surface-container-lowest p-space-lg shadow-sm lg:col-span-4"
      aria-labelledby="document-info-heading"
    >
      <div>
        <div class="mb-space-xs flex items-center gap-space-xs">
          <MaterialIcon name="tune" :size="20" filled class="text-secondary" />
          <h2 id="document-info-heading" class="font-headline-sm text-headline-sm text-on-surface">
            Thông tin tài liệu
          </h2>
        </div>
        <p class="font-body-sm text-body-sm text-on-surface-variant">
          Sắp xếp tài liệu theo môn học để dễ tìm lại và ôn tập.
        </p>
      </div>

      <BaseAlert v-if="formError" tone="error" title="Tải lên không thành công">
        {{ formError }}
      </BaseAlert>
      <BaseAlert v-if="successMessage" tone="success">{{ successMessage }}</BaseAlert>

      <fieldset class="contents" :disabled="isUploading">
        <legend class="sr-only">Thông tin tài liệu</legend>
        <BaseInput
          v-model="form.subject"
          label="Môn học"
          icon-left="library_books"
          placeholder="Vd: Cơ sở dữ liệu"
          list="document-subject-options"
          autocomplete="off"
          required
          :error="errors.subject"
          @blur="touch('subject')"
        />
        <datalist id="document-subject-options">
          <option v-for="subject in subjects" :key="subject" :value="subject" />
        </datalist>
        <BaseInput
          v-model="form.title"
          label="Tên tài liệu"
          icon-left="title"
          placeholder="Để trống để dùng tên tệp"
          :error="errors.title"
          @blur="touch('title')"
        />
      </fieldset>

      <BaseButton
        type="submit"
        size="lg"
        block
        icon-left="upload"
        :loading="isUploading"
        class="mt-auto"
      >
        {{ isUploading ? `Đang tải lên ${progress}%` : 'Tải tài liệu lên' }}
      </BaseButton>
    </section>
  </form>
</template>
