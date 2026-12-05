<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import CertificateStatusNotice from '@/components/features/certificates/CertificateStatusNotice.vue'
import DocumentFileIcon from '@/components/features/documents/DocumentFileIcon.vue'
import ExtractedTextView from '@/components/features/documents/ExtractedTextView.vue'
import EnrollmentProgress from '@/components/features/student-courses/EnrollmentProgress.vue'
import VideoMaterialPlayer from '@/components/features/student-courses/VideoMaterialPlayer.vue'
import { DOCUMENT_TYPES, VIDEO_MATERIAL, formatVideoDuration } from '@/config/documentTypes'
import { pickCourseSource } from '@/config/studentCourses'
import { normalizeCourseApiError } from '@/services/courseApiError'
import {
  canConfirmCompletion,
  completeCourseMaterial,
  getCourseMaterial,
  getCourseMaterialContent,
  listCourseMaterials,
} from '@/services/studentCourseMaterialService'
import { getStudentCourse } from '@/services/studentCourseService'
import { formatDateTime, formatFileSize } from '@/utils/format'

/**
 * Trình đọc nội dung văn bản đã trích xuất của một học liệu (S3). Không xem/tải file gốc (P0.3). Backend quyết định
 * quyền (đăng ký của chính mình, quy tắc ngừng sử dụng, đúng khóa học) và trả 404 khi không được xem; giao diện không
 * suy đoán nguyên nhân.
 *
 * P2-3 – xác nhận hoàn thành (POST …/completion): chỉ khi sinh viên bấm nút; một request tại một thời điểm; không cập
 * nhật lạc quan – trạng thái "Đã hoàn thành" và thanh tiến độ chỉ đổi theo phản hồi thành công của server (progress do
 * backend tính, frontend không tự tính tỷ lệ). Video không có nút (hoàn thành theo thời gian xem). Trạng thái ban đầu
 * lấy từ GET học liệu (is_completed) và GET khóa học (enrollment.progress) nên luôn đúng sau khi tải lại trang.
 *
 * Mỗi lần mở: chi tiết học liệu + danh sách học liệu (để điều hướng, giữ trong bộ nhớ khi vẫn cùng khóa học) song song,
 * rồi nội dung của CHÍNH học liệu đó (không tải trước bài khác). Bài trước/bài sau theo đúng thứ tự backend trả về,
 * kể cả học liệu đã ngừng sử dụng mà sinh viên còn được xem; bỏ qua học liệu chưa có nội dung văn bản.
 *
 * P0.3-3C – hoàn thành khóa học/chứng chỉ: lấy từ GET khóa học (enrollment.status, enrollment.certificate). Sau khi
 * xác nhận thành công, đọc lại khóa học (GET) vì backend có thể vừa cấp chứng chỉ và chuyển enrollment sang completed
 * – frontend không tự suy ra từ tiến độ 100%.
 *
 * P0.5c V-4B – học liệu video: KHÔNG gọi /content; hiển thị VideoMaterialPlayer (ghi nhận thời gian xem theo phiên do
 * máy chủ tính). Khi máy chủ báo vừa hoàn thành (completed_now) → đọc lại học liệu và khóa học (tiến độ, chứng chỉ).
 * Bài trước/bài sau tính cả video.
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
const status = ref('loading') // loading | ready | not-ready | video | video-unavailable | error
const notFound = ref(false)
const message = ref('')
/** Tiến độ khóa học (enrollment.progress) – null khi không tải được: ẩn thanh, không đoán số */
const progress = ref(null)
const enrollmentCompleted = ref(false)
/** Tóm tắt chứng chỉ của lượt đăng ký (enrollment.certificate) – null khi chưa có / không tải được */
const certificate = ref(null)
const submitting = ref(false)
const completionError = ref('')
let requestId = 0
let completionRequestId = 0
let listCache = { courseId: null, items: [] }

/** Tiến độ của khóa học – lỗi không làm hỏng trình đọc (chỉ ẩn thanh tiến độ) */
async function loadProgress(courseId, current) {
  try {
    const course = await getStudentCourse(courseId)
    if (current !== requestId) return
    progress.value = course.enrollment?.progress ?? null
    enrollmentCompleted.value = course.enrollment?.status === 'completed'
    certificate.value = course.enrollment?.certificate ?? null
  } catch {
    if (current !== requestId) return
    progress.value = null
  }
}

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
  completionError.value = ''
  // Request xác nhận của học liệu trước (nếu còn chạy) không còn cập nhật giao diện của học liệu này
  completionRequestId++
  submitting.value = false
  if (listCache.courseId !== courseId) {
    progress.value = null
    enrollmentCompleted.value = false
    certificate.value = null
  }
  loadProgress(courseId, current)
  try {
    const [found, list] = await Promise.all([
      getCourseMaterial(courseId, documentId),
      materialList(courseId),
    ])
    if (current !== requestId) return
    material.value = found
    materials.value = list
    if (found.materialType === 'video') {
      // Video không có nội dung văn bản – không gọi /content
      if (found.video) {
        status.value = 'video'
      } else {
        message.value = 'Video của học liệu này hiện chưa sẵn sàng để phát. Vui lòng quay lại sau.'
        status.value = 'video-unavailable'
      }
      return
    }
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

const canConfirm = computed(
  () =>
    canConfirmCompletion(material.value) &&
    !material.value.isCompleted &&
    !enrollmentCompleted.value,
)

async function confirmCompletion() {
  if (submitting.value || !material.value || material.value.isCompleted) return
  const current = ++completionRequestId
  const courseId = props.id
  const documentId = props.documentId
  submitting.value = true
  completionError.value = ''
  try {
    const result = await completeCourseMaterial(courseId, documentId)
    const status = {
      isCompleted: result.completion.isCompleted,
      completedAt: result.completion.completedAt,
      countsTowardProgress: result.completion.countsTowardProgress,
    }
    // Danh sách trong bộ nhớ (điều hướng) cũng phản ánh trạng thái server vừa xác nhận
    if (listCache.courseId === courseId) {
      listCache.items = listCache.items.map((item) =>
        String(item.id) === String(documentId) ? { ...item, ...status } : item,
      )
    }
    if (current !== completionRequestId) return
    material.value = { ...material.value, ...status }
    materials.value = listCache.courseId === courseId ? listCache.items : materials.value
    progress.value = result.progress
    // Backend có thể vừa cấp chứng chỉ (enrollment → completed): đọc lại trạng thái khóa học, không tự suy luận
    loadProgress(courseId, requestId)
  } catch (error) {
    if (current !== completionRequestId) return
    const apiError = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy học liệu hoặc bạn không có quyền truy cập.',
    })
    if (apiError.kind === 'forbidden') {
      router.replace({ name: 'forbidden' })
      return
    }
    if (apiError.code === 'enrollment_completed') enrollmentCompleted.value = true
    completionError.value = apiError.message
  } finally {
    if (current === completionRequestId) submitting.value = false
  }
}

/**
 * Máy chủ báo video vừa hoàn thành (completed_now): đọc lại học liệu (completed_at, counts_toward_progress) và khóa học
 * (tiến độ, có thể vừa được cấp chứng chỉ) – không tự suy luận.
 */
async function onVideoCompleted() {
  const current = requestId
  const courseId = props.id
  const documentId = props.documentId
  loadProgress(courseId, current)
  try {
    const fresh = await getCourseMaterial(courseId, documentId)
    if (current !== requestId || !material.value) return
    const status = {
      isCompleted: fresh.isCompleted,
      completedAt: fresh.completedAt,
      countsTowardProgress: fresh.countsTowardProgress,
      videoProgress: fresh.videoProgress,
    }
    material.value = { ...material.value, ...status }
    if (listCache.courseId === courseId) {
      listCache.items = listCache.items.map((item) =>
        String(item.id) === String(documentId) ? { ...item, ...status } : item,
      )
      materials.value = listCache.items
    }
  } catch {
    // Giữ nguyên trạng thái đang hiển thị; lần tải lại trang sẽ lấy từ backend
  }
}

const isVideo = computed(() => material.value?.materialType === 'video')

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
  completionRequestId++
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
  const readable = (item) => item.hasContent || item.materialType === 'video'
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
        <MaterialIcon
          v-if="isVideo"
          :name="VIDEO_MATERIAL.icon"
          :size="32"
          :class="['shrink-0', VIDEO_MATERIAL.iconClass]"
        />
        <DocumentFileIcon v-else :type="material.fileType" :size="32" class="shrink-0" />
        <div class="flex min-w-0 flex-col gap-1">
          <h1 class="font-headline-md text-headline-md break-words text-on-surface">
            {{ material.title }}
          </h1>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            <template v-if="isVideo">
              {{ VIDEO_MATERIAL.label }} ·
              {{ formatVideoDuration(material.video?.durationSeconds ?? Number.NaN) }}
            </template>
            <template v-else>{{ typeLabel }} · {{ formatFileSize(material.fileSize) }}</template>
          </p>
          <StatusChip v-if="material.isRetired" tone="warning" icon="block" class="self-start">
            Đã ngừng sử dụng
          </StatusChip>
        </div>
      </header>

      <VideoMaterialPlayer
        v-if="status === 'video' && material?.video"
        :key="`${id}:${documentId}`"
        :course-id="id"
        :document-id="documentId"
        :video="material.video"
        :title="material.title"
        :initial-progress="
          material.videoProgress && {
            ...material.videoProgress,
            isCompleted: material.isCompleted,
            countsTowardProgress: material.countsTowardProgress,
          }
        "
        @completed="onVideoCompleted"
      />
      <BaseAlert v-if="status === 'video-unavailable'" tone="info" title="Video chưa sẵn sàng">
        {{ message }}
      </BaseAlert>

      <section
        v-if="material"
        class="flex flex-col gap-space-sm rounded-xl bg-surface-container-lowest p-space-md shadow-sm"
        aria-label="Hoàn thành học liệu"
        data-testid="material-completion"
      >
        <div class="flex flex-col gap-space-sm sm:flex-row sm:items-center sm:justify-between">
          <div class="flex min-w-0 flex-col gap-1">
            <div v-if="material.isCompleted" class="flex flex-wrap gap-space-xs">
              <StatusChip tone="success" icon="check_circle">Đã hoàn thành</StatusChip>
              <StatusChip v-if="!material.countsTowardProgress" tone="neutral" icon="info">
                Không tính vào tiến độ
              </StatusChip>
            </div>
            <p class="font-body-sm text-body-sm text-on-surface-variant">
              <template v-if="material.isCompleted">
                <template v-if="material.completedAt">
                  Hoàn thành lúc {{ formatDateTime(material.completedAt) }}.
                </template>
                <template v-if="!material.countsTowardProgress">
                  Học liệu này không thuộc phạm vi tính tiến độ của lượt đăng ký của bạn.
                </template>
              </template>
              <template v-else-if="!canConfirmCompletion(material)">
                Học liệu video được ghi nhận hoàn thành theo thời gian xem.
              </template>
              <template v-else-if="enrollmentCompleted">
                Bạn đã hoàn thành khóa học nên tiến độ học liệu không còn thay đổi.
              </template>
              <template v-else>Đánh dấu khi bạn đã học xong học liệu này.</template>
            </p>
          </div>
          <BaseButton
            v-if="canConfirm"
            icon-left="task_alt"
            class="shrink-0 self-start sm:self-center"
            :loading="submitting"
            @click="confirmCompletion"
          >
            {{ submitting ? 'Đang ghi nhận…' : 'Đánh dấu đã hoàn thành' }}
          </BaseButton>
        </div>
        <BaseAlert v-if="completionError" tone="error" title="Chưa ghi nhận được hoàn thành">
          {{ completionError }}
        </BaseAlert>
        <EnrollmentProgress :progress="progress" label="Tiến độ khóa học" />
        <CertificateStatusNotice
          :enrollment="enrollmentCompleted ? { status: 'completed', certificate } : null"
        />
      </section>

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

      <ExtractedTextView
        v-else-if="status === 'ready' && content"
        :content="content"
        label="Nội dung học liệu"
      />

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
