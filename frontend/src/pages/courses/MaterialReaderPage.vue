<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import DocumentFileIcon from '@/components/features/documents/DocumentFileIcon.vue'
import { DOCUMENT_TYPES } from '@/config/documentTypes'
import { pickCourseSource } from '@/config/studentCourses'
import { normalizeCourseApiError } from '@/services/courseApiError'
import {
  getCourseMaterial,
  getCourseMaterialContent,
  listCourseMaterials,
} from '@/services/studentCourseMaterialService'
import { formatFileSize } from '@/utils/format'

/**
 * Trình đọc nội dung văn bản đã trích xuất của một học liệu (S3). Chỉ đọc – không ghi tiến độ (P0.3), không xem/tải
 * file gốc (P0.3). Backend quyết định quyền (đăng ký của chính mình, quy tắc ngừng sử dụng, đúng khóa học) và trả 404
 * khi không được xem; giao diện không suy đoán nguyên nhân.
 *
 * Mỗi lần mở: chi tiết học liệu + danh sách học liệu (để điều hướng, giữ trong bộ nhớ khi vẫn cùng khóa học) song song,
 * rồi nội dung của CHÍNH học liệu đó (không tải trước bài khác). Bài trước/bài sau theo đúng thứ tự backend trả về,
 * kể cả học liệu đã ngừng sử dụng mà sinh viên còn được xem; bỏ qua học liệu chưa có nội dung văn bản.
 */
const props = defineProps({
  id: { type: String, required: true },
  documentId: { type: String, required: true },
})

const route = useRoute()
const router = useRouter()

const material = ref(null)
const materials = ref([])
const content = ref(null)
const status = ref('loading') // loading | ready | not-ready | error
const notFound = ref(false)
const message = ref('')
let requestId = 0
let listCache = { courseId: null, items: [] }

async function materialList(courseId) {
  if (listCache.courseId === courseId) return listCache.items
  const items = await listCourseMaterials(courseId)
  listCache = { courseId, items }
  return items
}

async function load() {
  const current = ++requestId
  const courseId = props.id
  const documentId = props.documentId
  status.value = 'loading'
  material.value = null
  content.value = null
  notFound.value = false
  message.value = ''
  try {
    const [found, list] = await Promise.all([
      getCourseMaterial(courseId, documentId),
      materialList(courseId),
    ])
    if (current !== requestId) return
    material.value = found
    materials.value = list
    if (!found.hasContent) {
      message.value = 'Học liệu này chưa có nội dung văn bản để đọc.'
      status.value = 'not-ready'
      return
    }
    const result = await getCourseMaterialContent(courseId, documentId)
    if (current !== requestId) return
    content.value = result
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    const apiError = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy học liệu hoặc bạn không có quyền truy cập.',
    })
    if (apiError.kind === 'forbidden') {
      router.replace({ name: 'forbidden' })
      return
    }
    if (apiError.code === 'content_not_ready') {
      // Message backend của mã này hướng dẫn trích xuất (thao tác của admin) → dùng thông báo dành cho sinh viên
      message.value = 'Nội dung tài liệu hiện chưa sẵn sàng. Vui lòng quay lại sau.'
      status.value = 'not-ready'
      return
    }
    message.value = apiError.message
    notFound.value = apiError.isNotFound
    status.value = 'error'
  }
}

watch(
  () => [props.id, props.documentId],
  () => {
    load()
    window.scrollTo({ top: 0 })
  },
  { immediate: true },
)
onBeforeUnmount(() => {
  requestId++
})

const courseSource = computed(() => pickCourseSource(route.query.from))
const sourceQuery = computed(() => (courseSource.value ? { from: courseSource.value } : {}))

const backRoute = computed(() => ({
  name: 'course-detail',
  params: { id: props.id },
  query: { tab: 'materials', ...sourceQuery.value },
}))

function readerRoute(target) {
  return {
    name: 'course-material',
    params: { id: props.id, documentId: target.id },
    query: sourceQuery.value,
  }
}

/** Láng giềng có nội dung văn bản gần nhất theo thứ tự danh sách backend (học liệu hiện tại có thể chưa có nội dung) */
const neighbours = computed(() => {
  const index = materials.value.findIndex((item) => String(item.id) === String(props.documentId))
  if (index < 0) return { previous: null, next: null }
  const readable = (item) => item.hasContent
  return {
    previous: materials.value.slice(0, index).reverse().find(readable) ?? null,
    next: materials.value.slice(index + 1).find(readable) ?? null,
  }
})

const typeLabel = computed(() =>
  material.value
    ? (DOCUMENT_TYPES[material.value.fileType]?.label ??
      (material.value.fileType || 'Tài liệu').toUpperCase())
    : '',
)
</script>

<template>
  <div class="mx-auto flex w-full max-w-4xl flex-col gap-space-lg">
    <BaseButton variant="ghost" size="sm" icon-left="arrow_back" class="self-start" :to="backRoute">
      Học liệu của khóa học
    </BaseButton>

    <div v-if="status === 'loading'" class="flex flex-col gap-space-md" aria-busy="true">
      <SkeletonBlock class="h-24 w-full rounded-xl" />
      <SkeletonBlock class="h-96 w-full rounded-xl" />
    </div>

    <EmptyState
      v-else-if="status === 'error' && notFound"
      icon="search_off"
      title="Không tìm thấy học liệu"
      description="Học liệu không tồn tại hoặc bạn không có quyền truy cập."
    >
      <BaseButton variant="secondary" icon-left="arrow_back" :to="backRoute">
        Về học liệu của khóa học
      </BaseButton>
    </EmptyState>

    <template v-else>
      <header
        v-if="material"
        class="flex items-start gap-space-sm rounded-xl bg-surface-container-lowest p-space-lg shadow-sm"
      >
        <DocumentFileIcon :type="material.fileType" :size="32" class="shrink-0" />
        <div class="flex min-w-0 flex-col gap-1">
          <h1 class="font-headline-md text-headline-md break-words text-on-surface">
            {{ material.title }}
          </h1>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            {{ typeLabel }} · {{ formatFileSize(material.fileSize) }}
          </p>
          <StatusChip v-if="material.isRetired" tone="warning" icon="block" class="self-start">
            Đã ngừng sử dụng
          </StatusChip>
        </div>
      </header>

      <BaseAlert v-if="status === 'not-ready'" tone="info" title="Nội dung văn bản chưa sẵn sàng">
        {{ message }}
      </BaseAlert>
      <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được học liệu">
        {{ message }}
        <div class="mt-space-sm">
          <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
            >Thử lại</BaseButton
          >
        </div>
      </BaseAlert>

      <template v-else-if="status === 'ready' && content">
        <BaseAlert v-if="content.truncatedForDisplay" tone="warning">
          Nội dung quá dài nên chỉ hiển thị {{ content.returnedChars.toLocaleString('vi-VN') }} /
          {{ content.storedChars.toLocaleString('vi-VN') }} ký tự đầu tiên.
        </BaseAlert>
        <BaseAlert v-if="content.truncatedAtStorage" tone="warning">
          Văn bản trích xuất đã bị giới hạn khi lưu nên có thể thiếu phần cuối của tài liệu gốc.
        </BaseAlert>
        <article
          class="rounded-xl bg-surface-container-lowest p-space-lg font-body-md text-body-md break-words whitespace-pre-wrap text-on-surface shadow-sm"
          aria-label="Nội dung học liệu"
        >
          {{ content.text }}
        </article>
      </template>

      <nav
        v-if="material"
        class="flex flex-col gap-space-sm sm:flex-row sm:justify-between"
        aria-label="Điều hướng học liệu"
      >
        <BaseButton
          v-if="neighbours.previous"
          variant="secondary"
          icon-left="arrow_back"
          :to="readerRoute(neighbours.previous)"
          class="min-w-0"
        >
          <span class="truncate">Bài trước: {{ neighbours.previous.title }}</span>
        </BaseButton>
        <BaseButton v-else variant="secondary" icon-left="arrow_back" disabled>
          Bài trước
        </BaseButton>
        <BaseButton
          v-if="neighbours.next"
          variant="secondary"
          icon-right="arrow_forward"
          :to="readerRoute(neighbours.next)"
          class="min-w-0"
        >
          <span class="truncate">Bài sau: {{ neighbours.next.title }}</span>
        </BaseButton>
        <BaseButton v-else variant="secondary" icon-right="arrow_forward" disabled>
          Bài sau
        </BaseButton>
      </nav>
    </template>
  </div>
</template>
