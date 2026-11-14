<script setup>
import { ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import DeleteDocumentDialog from '@/components/features/documents/DeleteDocumentDialog.vue'
import DocumentFileIcon from '@/components/features/documents/DocumentFileIcon.vue'
import { DOCUMENT_TYPES } from '@/config/documentTypes'
import { normalizeApiError } from '@/services/apiError'
import { getDocument } from '@/services/documentService'
import { useDocumentsStore } from '@/stores/documents'
import { formatDateTime, formatFileSize } from '@/utils/format'

const route = useRoute()
const router = useRouter()
const documentsStore = useDocumentsStore()

const document = ref(null)
const status = ref('loading') // loading | ready | not_found | error
const errorMessage = ref('')

async function loadDocument() {
  status.value = 'loading'
  errorMessage.value = ''
  try {
    document.value = await getDocument(route.params.id)
    status.value = 'ready'
  } catch (error) {
    // 404 cho cả tài liệu không tồn tại lẫn tài liệu của sinh viên khác
    if (error?.response?.status === 404) {
      status.value = 'not_found'
    } else {
      errorMessage.value = normalizeApiError(error).message
      status.value = 'error'
    }
  }
}

watch(
  () => route.params.id,
  (id) => {
    if (id !== undefined) loadDocument()
  },
  { immediate: true },
)

// ---------- Xóa ----------
const isDeleteDialogOpen = ref(false)
const isDeleting = ref(false)
const deleteError = ref('')

async function confirmDelete() {
  isDeleting.value = true
  deleteError.value = ''
  try {
    await documentsStore.deleteDocument(document.value.id)
    isDeleteDialogOpen.value = false
    router.replace({ name: 'documents' })
  } catch (error) {
    deleteError.value =
      error?.response?.status === 404
        ? 'Tài liệu không còn tồn tại hoặc bạn không có quyền xóa.'
        : normalizeApiError(error).message
  } finally {
    isDeleting.value = false
  }
}
</script>

<template>
  <div class="mx-auto flex w-full max-w-5xl flex-col gap-space-lg">
    <RouterLink
      :to="{ name: 'documents' }"
      class="inline-flex w-max items-center gap-1 font-label-lg text-label-lg text-on-surface-variant transition-colors hover:text-secondary"
    >
      <MaterialIcon name="arrow_back" :size="18" />
      Quay lại danh sách tài liệu
    </RouterLink>

    <BaseCard v-if="status === 'loading'" aria-busy="true">
      <span class="sr-only">Đang tải thông tin tài liệu...</span>
      <div class="flex flex-col gap-space-md">
        <SkeletonBlock class="h-8 w-2/3" />
        <SkeletonBlock class="h-4 w-1/2" />
        <SkeletonBlock class="h-24 w-full" />
      </div>
    </BaseCard>

    <BaseCard v-else-if="status === 'not_found'">
      <EmptyState
        icon="search_off"
        title="Không tìm thấy tài liệu"
        description="Tài liệu không tồn tại, đã bị xóa hoặc không thuộc tài khoản của bạn."
      >
        <BaseButton :to="{ name: 'documents' }" variant="secondary" icon-left="arrow_back">
          Về danh sách tài liệu
        </BaseButton>
      </EmptyState>
    </BaseCard>

    <BaseCard v-else-if="status === 'error'">
      <EmptyState icon="cloud_off" title="Không tải được tài liệu" :description="errorMessage">
        <BaseButton variant="secondary" icon-left="refresh" @click="loadDocument">
          Thử lại
        </BaseButton>
      </EmptyState>
    </BaseCard>

    <template v-else-if="document">
      <!-- Thẻ thông tin tài liệu theo phần "Tài liệu gốc" trong Stitch -->
      <BaseCard as="article" aria-labelledby="document-title">
        <div class="flex flex-col gap-space-lg">
          <div class="flex flex-col gap-space-md sm:flex-row sm:items-start sm:justify-between">
            <div class="flex min-w-0 items-start gap-space-sm">
              <div
                class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-surface-container-low"
              >
                <DocumentFileIcon :type="document.fileType" :size="28" />
              </div>
              <div class="min-w-0">
                <h1
                  id="document-title"
                  class="font-headline-md text-headline-md break-words text-on-surface"
                >
                  {{ document.title }}
                </h1>
                <p class="font-label-md text-label-md break-all text-outline">
                  {{ document.originalName }}
                </p>
              </div>
            </div>
            <BaseButton
              variant="secondary"
              icon-left="delete"
              class="shrink-0 self-start"
              @click="((deleteError = ''), (isDeleteDialogOpen = true))"
            >
              Xóa tài liệu
            </BaseButton>
          </div>

          <dl
            class="grid grid-cols-1 gap-space-sm rounded-xl bg-surface-container-low p-space-md sm:grid-cols-2"
          >
            <div class="flex flex-col gap-0.5">
              <dt class="font-label-sm text-label-sm text-outline uppercase">Môn học</dt>
              <dd class="font-label-lg text-label-lg break-words text-on-surface">
                {{ document.subject }}
              </dd>
            </div>
            <div class="flex flex-col gap-0.5">
              <dt class="font-label-sm text-label-sm text-outline uppercase">Loại tệp</dt>
              <dd class="font-label-lg text-label-lg text-on-surface">
                {{ DOCUMENT_TYPES[document.fileType]?.label ?? document.mimeType }}
              </dd>
            </div>
            <div class="flex flex-col gap-0.5">
              <dt class="font-label-sm text-label-sm text-outline uppercase">Dung lượng</dt>
              <dd class="font-label-lg text-label-lg text-on-surface">
                {{ formatFileSize(document.fileSize) }}
              </dd>
            </div>
            <div class="flex flex-col gap-0.5">
              <dt class="font-label-sm text-label-sm text-outline uppercase">Ngày tải lên</dt>
              <dd class="font-label-lg text-label-lg text-on-surface">
                {{ formatDateTime(document.createdAt) }}
              </dd>
            </div>
          </dl>
        </div>
      </BaseCard>

      <BaseCard aria-labelledby="summary-heading">
        <div class="flex flex-col gap-space-sm">
          <div class="flex flex-wrap items-center gap-space-sm">
            <MaterialIcon name="auto_awesome" :size="20" class="text-ai-accent" />
            <h2 id="summary-heading" class="font-headline-sm text-headline-sm text-on-surface">
              Tóm tắt AI
            </h2>
            <StatusChip v-if="document.hasSummary" tone="ai" icon="check">Đã có tóm tắt</StatusChip>
            <StatusChip v-else tone="neutral" icon="schedule">Chưa có</StatusChip>
          </div>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            Tóm tắt nội dung và tạo câu hỏi trắc nghiệm từ tài liệu này sẽ được bổ sung ở giai đoạn
            tiếp theo. Nội dung do AI tạo luôn được ghi nhãn để bạn đối chiếu với tài liệu gốc.
          </p>
        </div>
      </BaseCard>
    </template>

    <DeleteDocumentDialog
      v-model:open="isDeleteDialogOpen"
      :document="document"
      :deleting="isDeleting"
      :error-message="deleteError"
      @confirm="confirmDelete"
    />
  </div>
</template>
