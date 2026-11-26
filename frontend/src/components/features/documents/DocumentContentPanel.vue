<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import ExtractedTextView from '@/components/features/documents/ExtractedTextView.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { extractDocument, getDocumentContent } from '@/services/documentService'

/**
 * Trích xuất và xem nội dung văn bản của tài liệu cá nhân (S4) – hiển thị ngay trong /documents/:id.
 *
 * - Trạng thái lấy từ backend (extraction_status/extraction_error của GET /documents/{id}); không tự suy đoán.
 * - Trích xuất: chỉ khi chưa trích xuất hoặc lần trước thất bại; một request tại một thời điểm; timeout 120 giây
 *   (service); không tự gửi lại. Sau mọi kết quả, trang cha đọc lại trạng thái từ server (`refresh`) hoặc nhận
 *   tài liệu mới từ phản hồi (`updated`) – không cập nhật lạc quan.
 * - Thông báo: lỗi nghiệp vụ dùng message backend (đã viết cho sinh viên); lỗi 5xx/không rõ dùng câu chung.
 */
const props = defineProps({
  document: { type: Object, required: true },
})

const emit = defineEmits(['updated', 'refresh'])

const GENERIC_SERVER_MESSAGE = 'Máy chủ đang gặp sự cố. Vui lòng thử lại sau.'
const TIMEOUT_MESSAGE =
  'Yêu cầu trích xuất mất quá nhiều thời gian. Hệ thống có thể vẫn đang xử lý – trạng thái đã được tải lại, vui lòng kiểm tra trước khi thử lại.'
/** Mã lỗi lưu trong trạng thái "failed" tương ứng lỗi máy chủ (HTTP 500) → không hiển thị chi tiết */
const SERVER_ERROR_CODES = ['file_missing', 'extraction_error']

const STATUS_LABELS = {
  not_started: { label: 'Chưa trích xuất', tone: 'neutral', icon: 'schedule' },
  processing: { label: 'Đang xử lý', tone: 'info', icon: 'hourglass_top' },
  completed: { label: 'Đã trích xuất', tone: 'success', icon: 'check_circle' },
  empty: { label: 'Không có văn bản', tone: 'warning', icon: 'text_fields' },
  failed: { label: 'Trích xuất lỗi', tone: 'danger', icon: 'error' },
}

/** Trạng thái hiệu lực: API chi tiết luôn có extraction_status; phòng thủ khi thiếu thì suy từ has_content */
const extractionStatus = computed(
  () =>
    props.document.extractionStatus ?? (props.document.hasContent ? 'completed' : 'not_started'),
)
const statusLabel = computed(() => STATUS_LABELS[extractionStatus.value])
const canExtract = computed(() => ['not_started', 'failed'].includes(extractionStatus.value))

const storedErrorMessage = computed(() => {
  const error = props.document.extractionError
  if (extractionStatus.value !== 'failed' || !error) return ''
  return SERVER_ERROR_CODES.includes(error.code) || !error.message
    ? GENERIC_SERVER_MESSAGE
    : error.message
})

function errorMessageOf(error, { isExtract = false } = {}) {
  const apiError = normalizeCourseApiError(error, {
    notFoundMessage: 'Tài liệu không tồn tại hoặc bạn không thể truy cập.',
  })
  if (apiError.isTimeout) return isExtract ? TIMEOUT_MESSAGE : apiError.message
  if (apiError.status >= 500) return GENERIC_SERVER_MESSAGE
  return apiError.message
}

// ---------- Trích xuất ----------
const extracting = ref(false)
const actionError = ref('')
let alive = true

async function extract() {
  if (extracting.value || !canExtract.value) return
  extracting.value = true
  actionError.value = ''
  try {
    const { document: fresh } = await extractDocument(props.document.id)
    if (!alive) return
    emit('updated', fresh)
  } catch (error) {
    if (!alive) return
    const status = error?.response?.status
    if (status === 401 || status === 403) return // cơ chế xác thực/phân quyền sẵn có xử lý
    actionError.value = errorMessageOf(error, { isExtract: true })
    // Trạng thái trên server có thể đã đổi (đang xử lý, đã trích xuất, thất bại) → đọc lại, không gửi lại yêu cầu
    emit('refresh')
  } finally {
    if (alive) extracting.value = false
  }
}

// ---------- Nội dung ----------
const content = ref(null)
const contentStatus = ref('idle') // idle | loading | ready | error
const contentError = ref('')
let contentRequest = 0

async function loadContent() {
  const current = ++contentRequest
  contentStatus.value = 'loading'
  contentError.value = ''
  try {
    const result = await getDocumentContent(props.document.id)
    if (current !== contentRequest) return
    content.value = result
    contentStatus.value = 'ready'
  } catch (error) {
    if (current !== contentRequest) return
    contentError.value = errorMessageOf(error)
    contentStatus.value = 'error'
  }
}

// Chỉ tải nội dung khi backend cho biết đã có văn bản; đổi tài liệu → bỏ nội dung cũ
watch(
  () => [props.document.id, props.document.hasContent],
  ([, hasContent], previous) => {
    if (previous && previous[0] !== props.document.id) actionError.value = ''
    if (hasContent) {
      if (contentStatus.value !== 'ready' || (previous && previous[0] !== props.document.id)) {
        loadContent()
      }
    } else {
      contentRequest++
      content.value = null
      contentStatus.value = 'idle'
    }
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  alive = false
  contentRequest++
})
</script>

<template>
  <BaseCard aria-labelledby="content-heading">
    <div class="flex flex-col gap-space-md">
      <div class="flex flex-wrap items-center justify-between gap-space-sm">
        <div class="flex items-center gap-space-xs">
          <MaterialIcon name="article" :size="20" class="text-secondary" />
          <h2 id="content-heading" class="font-headline-sm text-headline-sm text-on-surface">
            Nội dung văn bản
          </h2>
          <StatusChip :tone="statusLabel.tone" :icon="statusLabel.icon">
            {{ statusLabel.label }}
          </StatusChip>
        </div>
        <BaseButton
          v-if="canExtract"
          variant="dark"
          :icon-left="extractionStatus === 'failed' ? 'refresh' : 'text_snippet'"
          :loading="extracting"
          :disabled="extracting"
          @click="extract"
        >
          {{
            extracting
              ? 'Đang trích xuất...'
              : extractionStatus === 'failed'
                ? 'Thử trích xuất lại'
                : 'Trích xuất nội dung'
          }}
        </BaseButton>
        <BaseButton
          v-else-if="extractionStatus === 'processing'"
          variant="secondary"
          icon-left="refresh"
          @click="emit('refresh')"
        >
          Làm mới trạng thái
        </BaseButton>
      </div>

      <BaseAlert v-if="actionError" tone="error" title="Trích xuất chưa thành công">
        {{ actionError }}
      </BaseAlert>

      <p
        v-if="extractionStatus === 'not_started'"
        class="font-body-sm text-body-sm text-on-surface-variant"
      >
        Tài liệu chưa được trích xuất nội dung. Bấm “Trích xuất nội dung” để lấy văn bản từ tệp (có
        thể mất đến vài phút với tệp lớn).
      </p>
      <BaseAlert v-else-if="extractionStatus === 'processing'" tone="info">
        Tài liệu đang được trích xuất nội dung. Vui lòng chờ rồi làm mới trạng thái.
      </BaseAlert>
      <BaseAlert v-else-if="extractionStatus === 'empty'" tone="warning">
        Tệp không chứa văn bản có thể trích xuất (ví dụ tài liệu chỉ có hình ảnh).
      </BaseAlert>
      <BaseAlert
        v-else-if="extractionStatus === 'failed' && !actionError"
        tone="error"
        title="Lần trích xuất trước không thành công"
      >
        {{ storedErrorMessage }}
      </BaseAlert>

      <template v-if="document.hasContent">
        <div v-if="contentStatus === 'loading'" class="flex flex-col gap-space-sm" aria-busy="true">
          <SkeletonBlock class="h-4 w-full" />
          <SkeletonBlock class="h-4 w-11/12" />
          <SkeletonBlock class="h-40 w-full" />
        </div>
        <BaseAlert
          v-else-if="contentStatus === 'error'"
          tone="error"
          title="Không tải được nội dung"
        >
          {{ contentError }}
          <div class="mt-space-sm">
            <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="loadContent"
              >Thử lại</BaseButton
            >
          </div>
        </BaseAlert>
        <ExtractedTextView
          v-else-if="contentStatus === 'ready' && content"
          :content="content"
          label="Nội dung tài liệu"
        />
      </template>
    </div>
  </BaseCard>
</template>
