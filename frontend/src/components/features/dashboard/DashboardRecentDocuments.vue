<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import DocumentFileIcon from '@/components/features/documents/DocumentFileIcon.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { listDocuments } from '@/services/documentService'
import { formatDateTime } from '@/utils/format'

/**
 * Tổng quan – "Tài liệu gần đây" (S4, Q2/Q3): 5 tài liệu cá nhân MỚI TẢI LÊN gần nhất – GET /documents?page=1&per_page=5,
 * thứ tự created_at giảm dần do backend quyết định (không phải "vừa mở"). Gọi service trực tiếp, không qua store
 * documents để không đổi bộ lọc của trang /documents. Trạng thái nội dung chỉ dựa trên has_content (không gọi API chi
 * tiết từng tài liệu; không suy đoán processing/failed).
 */
const MAX_ITEMS = 5

const documents = ref([])
const status = ref('loading') // loading | ready | error
const errorMessage = ref('')
let requestId = 0

async function load() {
  const current = ++requestId
  status.value = 'loading'
  try {
    const result = await listDocuments({ page: 1, perPage: MAX_ITEMS })
    if (current !== requestId) return
    documents.value = result.items.slice(0, MAX_ITEMS)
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
  requestId++
})
</script>

<template>
  <section class="flex flex-col gap-space-md" aria-labelledby="dashboard-documents-heading">
    <div class="flex flex-wrap items-center justify-between gap-space-sm">
      <h2
        id="dashboard-documents-heading"
        class="font-headline-sm text-headline-sm text-on-surface"
      >
        Tài liệu gần đây
      </h2>
      <RouterLink
        :to="{ name: 'documents' }"
        class="inline-flex items-center gap-1 font-label-md text-label-md text-secondary hover:underline"
      >
        Xem tất cả tài liệu<MaterialIcon name="arrow_forward" :size="16" />
      </RouterLink>
    </div>

    <div
      v-if="status === 'loading'"
      class="flex flex-col gap-space-sm"
      aria-busy="true"
      aria-label="Đang tải tài liệu gần đây"
    >
      <SkeletonBlock v-for="index in 3" :key="index" class="h-16 rounded-xl" />
    </div>
    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được tài liệu gần đây">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>
    <EmptyState
      v-else-if="documents.length === 0"
      icon="description"
      title="Bạn chưa tải lên tài liệu nào"
      description="Tải tài liệu học tập lên để trích xuất và xem nội dung."
    >
      <BaseButton variant="dark" icon-left="upload_file" :to="{ name: 'documents' }">
        Đến trang tài liệu
      </BaseButton>
    </EmptyState>
    <ol v-else class="flex flex-col gap-space-sm">
      <li v-for="item in documents" :key="item.id">
        <RouterLink
          :to="{ name: 'document-detail', params: { id: item.id }, query: { from: 'dashboard' } }"
          class="flex items-start gap-space-sm rounded-xl bg-surface-container-lowest p-space-md shadow-sm transition-shadow hover:shadow-tier-2 focus:ring-2 focus:ring-secondary/30 focus:outline-none"
        >
          <DocumentFileIcon :type="item.fileType" :size="28" class="shrink-0" />
          <div class="flex min-w-0 flex-1 flex-col gap-1">
            <h3 class="font-label-lg text-label-lg break-words text-on-surface">
              {{ item.title }}
            </h3>
            <p class="font-body-sm text-body-sm break-words text-on-surface-variant">
              <span v-if="item.subject">{{ item.subject }} · </span>Tải lên
              {{ formatDateTime(item.createdAt) }}
            </p>
          </div>
          <StatusChip
            :tone="item.hasContent ? 'success' : 'neutral'"
            :icon="item.hasContent ? 'check_circle' : 'schedule'"
            class="shrink-0"
          >
            {{ item.hasContent ? 'Đã có nội dung' : 'Chưa có nội dung' }}
          </StatusChip>
        </RouterLink>
      </li>
    </ol>
  </section>
</template>
