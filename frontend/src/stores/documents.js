import { ref } from 'vue'
import { defineStore } from 'pinia'

import { normalizeApiError } from '@/services/apiError'
import * as documentService from '@/services/documentService'

/**
 * Danh sách tài liệu của sinh viên đang đăng nhập. Chỉ chứa dữ liệu server trả về;
 * thêm/xóa chỉ cập nhật sau khi backend xác nhận thành công.
 */
export const useDocumentsStore = defineStore('documents', () => {
  const items = ref([])
  const meta = ref({ currentPage: 1, lastPage: 1, perPage: 10, total: 0, subjects: [] })
  const status = ref('idle') // idle | loading | ready | error
  const error = ref(null)

  let latestRequestId = 0

  /** Tải danh sách theo bộ lọc; bỏ qua phản hồi cũ nếu người dùng đã đổi bộ lọc */
  async function fetchDocuments(filters) {
    const requestId = ++latestRequestId
    status.value = 'loading'
    error.value = null
    try {
      const result = await documentService.listDocuments(filters)
      if (requestId !== latestRequestId) return
      items.value = result.items
      meta.value = result.meta
      status.value = 'ready'
    } catch (exception) {
      if (requestId !== latestRequestId) return
      error.value = normalizeApiError(exception)
      status.value = 'error'
    }
  }

  async function uploadDocument(payload, onProgress) {
    return documentService.uploadDocument(payload, onProgress)
  }

  async function deleteDocument(id) {
    await documentService.deleteDocument(id)
    items.value = items.value.filter((document) => document.id !== id)
    meta.value = { ...meta.value, total: Math.max(0, meta.value.total - 1) }
  }

  function reset() {
    items.value = []
    meta.value = { currentPage: 1, lastPage: 1, perPage: 10, total: 0, subjects: [] }
    status.value = 'idle'
    error.value = null
  }

  return { items, meta, status, error, fetchDocuments, uploadDocument, deleteDocument, reset }
})
