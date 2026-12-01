<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import DocumentFileIcon from '@/components/features/documents/DocumentFileIcon.vue'
import { DOCUMENT_TYPES } from '@/config/documentTypes'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { listCourseMaterials } from '@/services/studentCourseMaterialService'
import { formatFileSize } from '@/utils/format'

/**
 * Danh sách học liệu của khóa học đã đăng ký (GET /student/courses/{c}/materials), đúng thứ tự backend trả về.
 * Chỉ mở trình đọc khi học liệu đã có nội dung văn bản; không có nút tải file gốc (P0.3), không hiển thị file_path.
 * P2-3: nhãn "Đã hoàn thành" và "Không tính vào tiến độ" lấy nguyên từ backend (is_completed, counts_toward_progress
 * của enrollment chính mình) – học liệu ngoài mốc vẫn hiện đã hoàn thành nhưng không tính.
 */
const props = defineProps({
  courseId: { type: [Number, String], required: true },
  /** Nguồn điều hướng đã kiểm tra (pickCourseSource) – chuyển tiếp sang trình đọc để quay lại đúng trang */
  from: { type: String, default: null },
})

const materials = ref([])
const status = ref('loading')
const errorMessage = ref('')
let requestId = 0

async function load() {
  const current = ++requestId
  status.value = 'loading'
  try {
    const result = await listCourseMaterials(props.courseId)
    if (current !== requestId) return
    materials.value = result
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    errorMessage.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy học liệu hoặc bạn không có quyền truy cập.',
    }).message
    status.value = 'error'
  }
}

watch(() => props.courseId, load, { immediate: true })
onBeforeUnmount(() => {
  requestId++
})

function readerRoute(material) {
  return {
    name: 'course-material',
    params: { id: props.courseId, documentId: material.id },
    ...(props.from ? { query: { from: props.from } } : {}),
  }
}

function typeLabel(material) {
  return DOCUMENT_TYPES[material.fileType]?.label ?? (material.fileType || 'Tài liệu').toUpperCase()
}
</script>

<template>
  <section class="flex flex-col gap-space-md" aria-labelledby="course-materials-heading">
    <h2 id="course-materials-heading" class="font-headline-sm text-headline-sm text-on-surface">
      Học liệu của khóa học
    </h2>

    <div v-if="status === 'loading'" class="flex flex-col gap-space-sm" aria-busy="true">
      <SkeletonBlock v-for="index in 3" :key="index" class="h-20 rounded-xl" />
    </div>
    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được học liệu">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>
    <EmptyState
      v-else-if="materials.length === 0"
      icon="folder_open"
      title="Khóa học chưa có học liệu"
      description="Học liệu sẽ xuất hiện tại đây khi được quản trị viên bổ sung."
    />
    <ol v-else class="flex flex-col gap-space-sm">
      <li
        v-for="material in materials"
        :key="material.id"
        class="flex flex-col gap-space-sm rounded-xl bg-surface-container-lowest p-space-md shadow-sm sm:flex-row sm:items-center sm:justify-between"
      >
        <div class="flex min-w-0 items-start gap-space-sm">
          <DocumentFileIcon :type="material.fileType" :size="28" class="shrink-0" />
          <div class="flex min-w-0 flex-col gap-1">
            <h3 class="font-label-lg text-label-lg break-words text-on-surface">
              {{ material.title }}
            </h3>
            <p class="font-body-sm text-body-sm text-on-surface-variant">
              {{ typeLabel(material) }} · {{ formatFileSize(material.fileSize) }}
            </p>
            <div
              v-if="
                material.isCompleted ||
                !material.countsTowardProgress ||
                material.isRetired ||
                !material.hasContent
              "
              class="flex flex-wrap gap-space-xs"
            >
              <StatusChip v-if="material.isCompleted" tone="success" icon="check_circle">
                Đã hoàn thành
              </StatusChip>
              <StatusChip v-if="!material.countsTowardProgress" tone="neutral" icon="info">
                Không tính vào tiến độ
              </StatusChip>
              <StatusChip v-if="material.isRetired" tone="warning" icon="block">
                Đã ngừng sử dụng
              </StatusChip>
              <StatusChip v-if="!material.hasContent" tone="neutral" icon="hourglass_empty">
                Chưa có nội dung văn bản
              </StatusChip>
            </div>
          </div>
        </div>
        <RouterLink
          v-if="material.hasContent"
          :to="readerRoute(material)"
          class="inline-flex shrink-0 items-center gap-1 self-start rounded-lg px-space-sm py-1.5 font-label-md text-label-md text-secondary hover:bg-surface-container-low hover:underline sm:self-center"
        >
          Đọc nội dung<MaterialIcon name="arrow_forward" :size="16" />
        </RouterLink>
      </li>
    </ol>
  </section>
</template>
