<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import MaterialIcon from '@/components/base/MaterialIcon.vue'
import DeleteDocumentDialog from '@/components/features/documents/DeleteDocumentDialog.vue'
import DocumentList from '@/components/features/documents/DocumentList.vue'
import DocumentUploadPanel from '@/components/features/documents/DocumentUploadPanel.vue'
import { DOCUMENT_TYPES } from '@/config/documentTypes'
import { normalizeApiError } from '@/services/apiError'
import { useDocumentsStore } from '@/stores/documents'

const SEARCH_DEBOUNCE_MS = 350

const route = useRoute()
const router = useRouter()
const documentsStore = useDocumentsStore()

/** Đọc bộ lọc từ URL (?q=&subject=&type=&page=) – hỗ trợ ô tìm kiếm trên header và nút quay lại */
function filtersFromQuery(query) {
  const page = Number.parseInt(query.page, 10)
  return {
    q: typeof query.q === 'string' ? query.q : '',
    subject: typeof query.subject === 'string' ? query.subject : '',
    type: typeof query.type === 'string' && query.type in DOCUMENT_TYPES ? query.type : '',
    page: Number.isInteger(page) && page > 0 ? page : 1,
  }
}

function queryFromFilters(filters) {
  return Object.fromEntries(
    Object.entries({
      q: filters.q.trim(),
      subject: filters.subject,
      type: filters.type,
      page: filters.page > 1 ? String(filters.page) : '',
    }).filter(([, value]) => value),
  )
}

const filters = ref(filtersFromQuery(route.query))
let searchTimer = null

function loadDocuments() {
  return documentsStore.fetchDocuments(filtersFromQuery(route.query))
}

// URL là nguồn sự thật: mỗi khi query đổi thì tải lại danh sách
watch(
  () => route.query,
  (query) => {
    // Khi chuyển sang trang khác, query đổi trước lúc component bị hủy → bỏ qua
    if (route.name !== 'documents') return
    filters.value = filtersFromQuery(query)
    loadDocuments()
  },
  { immediate: true },
)

// Bộ lọc trên giao diện → cập nhật URL (ô tìm kiếm có độ trễ để không gọi API mỗi phím gõ)
watch(filters, (next, previous) => {
  clearTimeout(searchTimer)
  const nextQuery = queryFromFilters(next)
  const apply = () => {
    if (
      JSON.stringify(nextQuery) !== JSON.stringify(queryFromFilters(filtersFromQuery(route.query)))
    ) {
      router.replace({ query: nextQuery })
    }
  }
  if (next.q !== previous.q) searchTimer = setTimeout(apply, SEARCH_DEBOUNCE_MS)
  else apply()
})

onBeforeUnmount(() => {
  clearTimeout(searchTimer)
  // Không giữ dữ liệu tài liệu trong bộ nhớ khi rời trang (vd: sau đó đăng xuất)
  documentsStore.reset()
})

const errorMessage = computed(() => documentsStore.error?.message ?? '')

function onUploaded() {
  // Tài liệu mới nhất nằm ở trang 1 khi không lọc
  if (route.query.page || route.query.q || route.query.subject || route.query.type) {
    router.replace({ query: {} })
  } else {
    loadDocuments()
  }
}

// ---------- Xóa ----------
const documentToDelete = ref(null)
const isDeleteDialogOpen = ref(false)
const isDeleting = ref(false)
const deleteError = ref('')

function askDelete(document) {
  documentToDelete.value = document
  deleteError.value = ''
  isDeleteDialogOpen.value = true
}

async function confirmDelete() {
  if (!documentToDelete.value) return
  isDeleting.value = true
  deleteError.value = ''
  try {
    await documentsStore.deleteDocument(documentToDelete.value.id)
    isDeleteDialogOpen.value = false
    // Trang hiện tại trống sau khi xóa → lùi một trang
    const { currentPage } = documentsStore.meta
    if (documentsStore.items.length === 0 && currentPage > 1) {
      filters.value = { ...filters.value, page: currentPage - 1 }
    } else {
      loadDocuments()
    }
  } catch (error) {
    deleteError.value = normalizeApiError(error).message
    if (error?.response?.status === 404) {
      deleteError.value = 'Tài liệu không còn tồn tại hoặc bạn không có quyền xóa.'
      loadDocuments()
    }
  } finally {
    isDeleting.value = false
  }
}
</script>

<template>
  <div class="mx-auto flex w-full max-w-7xl flex-col gap-space-xl">
    <!-- Khối tiêu đề theo Stitch; chỉ số giả (lượt xử lý, độ chính xác AI) thay bằng số liệu thật -->
    <header
      class="relative overflow-hidden rounded-xl bg-surface-container-lowest p-space-lg shadow-sm md:p-space-xl"
    >
      <div
        class="pointer-events-none absolute -top-16 -right-16 size-80 rounded-full bg-secondary-fixed-dim/30 blur-3xl"
      />
      <div
        class="pointer-events-none absolute -bottom-12 -left-12 size-64 rounded-full bg-tertiary-fixed/40 blur-2xl"
      />
      <div
        class="relative z-10 flex flex-col gap-space-lg lg:flex-row lg:items-center lg:justify-between"
      >
        <div class="max-w-3xl space-y-space-xs">
          <div
            class="inline-flex items-center gap-space-xs rounded-full bg-secondary-fixed/50 px-space-sm py-1 font-label-md text-label-md text-secondary"
          >
            <MaterialIcon name="menu_book" :size="16" />
            <span>Tài liệu &amp; Tóm tắt AI</span>
          </div>
          <h1
            class="font-headline-xl-mobile text-headline-xl-mobile font-bold tracking-tight text-on-surface md:font-headline-lg md:text-headline-lg"
          >
            Tài liệu học tập
          </h1>
          <p class="font-body-md text-body-md leading-relaxed text-on-surface-variant">
            Tải lên giáo trình, slide bài giảng (PDF, DOCX, PPTX, TXT) và sắp xếp theo môn học. Tóm
            tắt và tạo câu hỏi bằng AI từ tài liệu sẽ được bổ sung ở giai đoạn tiếp theo.
          </p>
        </div>
        <dl class="flex shrink-0 items-center gap-space-sm">
          <div class="rounded-xl bg-surface-container-low px-space-md py-space-sm text-center">
            <dt class="sr-only">Tổng số tài liệu</dt>
            <dd
              class="font-headline-sm text-headline-sm font-bold text-primary"
              data-testid="stat-total"
            >
              {{ documentsStore.status === 'ready' ? documentsStore.meta.total : '—' }}
            </dd>
            <dd class="font-label-sm text-label-sm text-outline" aria-hidden="true">Tài liệu</dd>
          </div>
          <div class="rounded-xl bg-surface-container-low px-space-md py-space-sm text-center">
            <dt class="sr-only">Số môn học</dt>
            <dd
              class="font-headline-sm text-headline-sm font-bold text-secondary"
              data-testid="stat-subjects"
            >
              {{ documentsStore.status === 'ready' ? documentsStore.meta.subjects.length : '—' }}
            </dd>
            <dd class="font-label-sm text-label-sm text-outline" aria-hidden="true">Môn học</dd>
          </div>
        </dl>
      </div>
    </header>

    <DocumentUploadPanel :subjects="documentsStore.meta.subjects" @uploaded="onUploaded" />

    <DocumentList
      v-model:filters="filters"
      :items="documentsStore.items"
      :meta="documentsStore.meta"
      :status="documentsStore.status === 'idle' ? 'loading' : documentsStore.status"
      :error-message="errorMessage"
      @delete="askDelete"
      @retry="loadDocuments"
    />

    <DeleteDocumentDialog
      v-model:open="isDeleteDialogOpen"
      :document="documentToDelete"
      :deleting="isDeleting"
      :error-message="deleteError"
      @confirm="confirmDelete"
    />
  </div>
</template>
