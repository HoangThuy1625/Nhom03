<script setup>
import { computed, onMounted, reactive, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import DocumentFileIcon from '@/components/features/documents/DocumentFileIcon.vue'
import { formatVideoDuration, VIDEO_MATERIAL } from '@/config/documentTypes'
import {
  detachMaterial,
  extractMaterial,
  listMaterials,
  MATERIAL_SORT_ORDER_MAX,
  retireMaterial,
  updateMaterialSortOrder,
} from '@/services/adminCourseMaterialService'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { formatDateTime, formatFileSize } from '@/utils/format'

import AttachMaterialDialog from './AttachMaterialDialog.vue'
import ConfirmActionDialog from './ConfirmActionDialog.vue'
import MaterialContentDialog from './MaterialContentDialog.vue'
import MaterialUploadForm from './MaterialUploadForm.vue'
import MaterialVideoForm from './MaterialVideoForm.vue'

/**
 * Học liệu của khóa học (P0.2b-3). Phân biệt rõ:
 *  - Ngừng sử dụng (retire): một chiều, bắt buộc lý do; KHÔNG xóa học liệu hay tệp; sinh viên đăng ký trước thời điểm
 *    ngừng sử dụng vẫn truy cập được, người đăng ký sau không thấy.
 *  - Gỡ liên kết (DELETE): chỉ xóa liên kết với khóa học này, KHÔNG xóa tệp; chỉ được khi chưa có enrollment.
 * Không có tải tệp gốc, không hiển thị đường dẫn lưu trữ. Mọi thay đổi lấy kết quả từ server; phát `changed` để trang
 * cha tải lại điều kiện công bố.
 */
const props = defineProps({
  courseId: { type: [Number, String], required: true },
  enrollmentsCount: { type: Number, default: null },
})

const emit = defineEmits(['changed'])

const materials = ref([])
const status = ref('loading') // loading | ready | error
const loadError = ref('')
const notice = ref({ tone: 'success', text: '' })
/** Thao tác đang chạy theo id học liệu (chặn bấm lặp) */
const busyIds = reactive(new Set())
/** Giá trị sort_order đang sửa theo id học liệu */
const sortDrafts = reactive({})

const hasEnrollments = computed(() => (props.enrollmentsCount ?? 0) > 0)
const attachedIds = computed(() => materials.value.map((material) => material.id))
const activeCount = computed(() => materials.value.filter((material) => !material.isRetired).length)

/** silent: tải lại sau thao tác, giữ nguyên danh sách đang hiển thị (không chớp skeleton) */
async function load({ silent = false } = {}) {
  if (!silent || status.value !== 'ready') status.value = 'loading'
  loadError.value = ''
  try {
    const items = await listMaterials(props.courseId)
    materials.value = items
    items.forEach((material) => (sortDrafts[material.id] = String(material.sortOrder)))
    status.value = 'ready'
  } catch (error) {
    loadError.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy khóa học.',
    }).message
    status.value = 'error'
  }
}

onMounted(() => load())

function showNotice(text, tone = 'success') {
  notice.value = { tone, text }
}

async function refreshAfterChange(message) {
  showNotice(message)
  await load({ silent: true })
  emit('changed')
}

// ---------- Sắp xếp ----------
function sortDraftError(material) {
  const text = String(sortDrafts[material.id] ?? '').trim()
  if (!/^\d+$/.test(text)) return 'Số nguyên ≥ 0'
  if (Number(text) > MATERIAL_SORT_ORDER_MAX) return `≤ ${MATERIAL_SORT_ORDER_MAX}`
  return ''
}

function isSortChanged(material) {
  return String(sortDrafts[material.id] ?? '').trim() !== String(material.sortOrder)
}

async function saveSortOrder(material) {
  if (busyIds.has(material.id) || sortDraftError(material)) return
  busyIds.add(material.id)
  try {
    await updateMaterialSortOrder(
      props.courseId,
      material.id,
      Number(String(sortDrafts[material.id]).trim()),
    )
    await refreshAfterChange(`Đã cập nhật thứ tự “${material.title}”.`)
  } catch (error) {
    showNotice(
      normalizeCourseApiError(error, { notFoundMessage: 'Không tìm thấy học liệu.' }).message,
      'error',
    )
  } finally {
    busyIds.delete(material.id)
  }
}

// ---------- Trích xuất ----------
async function extract(material) {
  if (busyIds.has(material.id)) return
  busyIds.add(material.id)
  try {
    const { extraction } = await extractMaterial(props.courseId, material.id)
    const message =
      extraction.status === 'empty'
        ? `“${material.title}” không có văn bản để trích xuất.`
        : `Đã trích xuất ${extraction.storedChars.toLocaleString('vi-VN')} ký tự từ “${material.title}”${extraction.truncated ? ' (đã cắt theo giới hạn)' : ''}.`
    await refreshAfterChange(message)
  } catch (error) {
    showNotice(
      normalizeCourseApiError(error, { notFoundMessage: 'Không tìm thấy học liệu.' }).message,
      'error',
    )
  } finally {
    busyIds.delete(material.id)
  }
}

// ---------- Ngừng sử dụng / gỡ liên kết ----------
const action = ref(null) // { kind: 'retire' | 'detach', material }
const actionBusy = ref(false)
const actionError = ref('')
const reasonError = ref('')

const isActionOpen = computed({
  get: () => action.value !== null,
  set: (open) => {
    if (!open && !actionBusy.value) action.value = null
  },
})

function openAction(kind, material) {
  actionError.value = ''
  reasonError.value = ''
  action.value = { kind, material }
}

async function confirmAction(reason) {
  if (actionBusy.value || !action.value) return
  const { kind, material } = action.value
  actionBusy.value = true
  actionError.value = ''
  reasonError.value = ''
  try {
    if (kind === 'retire') {
      await retireMaterial(props.courseId, material.id, reason)
    } else {
      await detachMaterial(props.courseId, material.id)
    }
    action.value = null
    await refreshAfterChange(
      kind === 'retire'
        ? `Đã ngừng sử dụng “${material.title}”.`
        : `Đã gỡ “${material.title}” khỏi khóa học (tệp không bị xóa).`,
    )
  } catch (error) {
    const apiError = normalizeCourseApiError(error, { notFoundMessage: 'Không tìm thấy học liệu.' })
    reasonError.value = apiError.fieldErrors.reason ?? ''
    actionError.value = reasonError.value ? '' : apiError.message
  } finally {
    actionBusy.value = false
  }
}

// ---------- Gắn học liệu đã có / xem nội dung ----------
const isAttachOpen = ref(false)
const contentMaterial = ref(null)
const isContentOpen = computed({
  get: () => contentMaterial.value !== null,
  set: (open) => {
    if (!open) contentMaterial.value = null
  },
})

function onUploaded(material) {
  refreshAfterChange(`Đã tải lên “${material.title}”.`)
}

function onVideoAdded(material) {
  refreshAfterChange(`Đã thêm video “${material.title}”.`)
}

const isVideo = (material) => material.materialType === 'video'

function onAttached(material) {
  refreshAfterChange(`Đã gắn “${material.title}” vào khóa học.`)
}
</script>

<template>
  <div class="flex flex-col gap-space-lg">
    <BaseCard class="flex flex-col gap-space-md">
      <div class="flex flex-col gap-space-sm sm:flex-row sm:items-start sm:justify-between">
        <div class="flex flex-col gap-1">
          <h2 class="font-headline-sm text-headline-sm text-on-surface">Học liệu khóa học</h2>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            {{ activeCount }} học liệu đang sử dụng · {{ materials.length }} liên kết (kể cả đã
            ngừng sử dụng)
          </p>
        </div>
        <BaseButton
          variant="secondary"
          icon-left="link"
          :disabled="hasEnrollments"
          :title="hasEnrollments ? 'Khóa học đã có sinh viên đăng ký' : undefined"
          @click="isAttachOpen = true"
        >
          Gắn học liệu đã có
        </BaseButton>
      </div>

      <BaseAlert tone="info">
        <strong>Ngừng sử dụng</strong> không xóa học liệu: sinh viên đã đăng ký trước thời điểm đó
        vẫn xem được, người đăng ký sau thì không. <strong>Gỡ liên kết</strong> chỉ bỏ học liệu khỏi
        khóa học này (không xóa tệp) và chỉ thực hiện được khi khóa học chưa có sinh viên đăng ký.
      </BaseAlert>
      <BaseAlert v-if="notice.text" :tone="notice.tone">{{ notice.text }}</BaseAlert>

      <div v-if="status === 'loading'" class="flex flex-col gap-space-sm">
        <SkeletonBlock v-for="index in 3" :key="index" class="h-16 w-full rounded-xl" />
      </div>
      <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được học liệu">
        {{ loadError }}
        <div class="mt-space-sm">
          <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
            >Thử lại</BaseButton
          >
        </div>
      </BaseAlert>
      <EmptyState
        v-else-if="materials.length === 0"
        icon="folder_open"
        title="Chưa có học liệu"
        description="Tải học liệu mới, thêm video YouTube hoặc gắn học liệu đã có. Khóa học cần ít nhất một học liệu đang sử dụng để công bố."
      />
      <ul v-else class="flex flex-col gap-space-sm">
        <li
          v-for="material in materials"
          :key="material.id"
          class="flex flex-col gap-space-sm rounded-xl border border-outline-variant/30 bg-surface-container-lowest p-space-md lg:flex-row lg:items-center"
          :class="material.isRetired ? 'opacity-80' : ''"
        >
          <div class="flex min-w-0 flex-1 items-start gap-space-sm">
            <MaterialIcon
              v-if="isVideo(material)"
              :name="VIDEO_MATERIAL.icon"
              :size="24"
              :class="['shrink-0', VIDEO_MATERIAL.iconClass]"
            />
            <DocumentFileIcon v-else :type="material.fileType" />
            <div class="min-w-0 flex-1">
              <p class="truncate font-label-lg text-label-lg text-on-surface">
                {{ material.title }}
              </p>
              <p class="truncate font-body-sm text-body-sm text-on-surface-variant">
                <template v-if="isVideo(material)">
                  {{ VIDEO_MATERIAL.label }} YouTube ·
                  {{ formatVideoDuration(material.video?.durationSeconds ?? Number.NaN) }}
                </template>
                <template v-else>
                  {{ material.originalName }} · {{ formatFileSize(material.fileSize) }}
                </template>
                · Gắn {{ formatDateTime(material.attachedAt) }}
              </p>
              <div class="mt-1 flex flex-wrap gap-space-xs">
                <StatusChip v-if="material.isRetired" tone="warning" icon="block"
                  >Đã ngừng sử dụng</StatusChip
                >
                <StatusChip v-else tone="success" icon="check_circle">Đang sử dụng</StatusChip>
                <StatusChip
                  v-if="!isVideo(material)"
                  :tone="material.hasContent ? 'info' : 'neutral'"
                  icon="article"
                >
                  {{ material.hasContent ? 'Đã trích xuất' : 'Chưa có nội dung' }}
                </StatusChip>
              </div>
              <p
                v-if="material.isRetired"
                class="mt-1 font-body-sm text-body-sm text-on-surface-variant"
              >
                Ngừng sử dụng {{ formatDateTime(material.retiredAt) }}
                <span v-if="material.retiredBy">bởi {{ material.retiredBy.fullName }}</span>
                – Lý do: {{ material.retiredReason }}
              </p>
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-space-xs">
            <label
              class="flex items-center gap-1 font-label-sm text-label-sm text-on-surface-variant"
            >
              Thứ tự
              <input
                v-model="sortDrafts[material.id]"
                inputmode="numeric"
                class="h-9 w-20 rounded-lg border border-outline-variant/30 bg-surface-container-low px-2 font-body-sm text-body-sm text-on-surface"
                :aria-invalid="sortDraftError(material) ? 'true' : undefined"
                :title="sortDraftError(material) || undefined"
                :disabled="busyIds.has(material.id)"
              />
            </label>
            <BaseButton
              v-if="isSortChanged(material)"
              size="sm"
              variant="soft"
              icon-left="save"
              :disabled="Boolean(sortDraftError(material))"
              :loading="busyIds.has(material.id)"
              @click="saveSortOrder(material)"
            >
              Lưu
            </BaseButton>
            <BaseButton
              v-if="!isVideo(material) && !material.hasContent && !material.isRetired"
              size="sm"
              variant="soft"
              icon-left="text_snippet"
              :loading="busyIds.has(material.id)"
              @click="extract(material)"
            >
              Trích xuất
            </BaseButton>
            <a
              v-if="isVideo(material) && material.video?.videoUrl"
              :href="material.video.videoUrl"
              target="_blank"
              rel="noopener noreferrer"
              class="inline-flex h-9 items-center gap-1 rounded-lg px-space-sm font-label-md text-label-md text-on-surface-variant hover:bg-surface-container-high"
            >
              <MaterialIcon name="open_in_new" :size="16" />Mở trên YouTube
            </a>
            <BaseButton
              v-if="!isVideo(material) && material.hasContent"
              size="sm"
              variant="ghost"
              icon-left="visibility"
              :disabled="busyIds.has(material.id)"
              @click="contentMaterial = material"
            >
              Xem nội dung
            </BaseButton>
            <BaseButton
              v-if="!material.isRetired"
              size="sm"
              variant="ghost"
              icon-left="block"
              :disabled="busyIds.has(material.id)"
              @click="openAction('retire', material)"
            >
              Ngừng sử dụng
            </BaseButton>
            <BaseButton
              size="sm"
              variant="ghost"
              icon-left="link_off"
              :disabled="busyIds.has(material.id) || hasEnrollments"
              :title="
                hasEnrollments ? 'Khóa học đã có sinh viên đăng ký – dùng Ngừng sử dụng' : undefined
              "
              @click="openAction('detach', material)"
            >
              Gỡ liên kết
            </BaseButton>
          </div>
        </li>
      </ul>
    </BaseCard>

    <BaseCard class="flex flex-col gap-space-md">
      <MaterialUploadForm :course-id="courseId" @uploaded="onUploaded" />
      <MaterialVideoForm :course-id="courseId" @added="onVideoAdded" />
    </BaseCard>

    <ConfirmActionDialog
      v-model:open="isActionOpen"
      :title="action?.kind === 'retire' ? 'Ngừng sử dụng học liệu?' : 'Gỡ học liệu khỏi khóa học?'"
      :confirm-label="action?.kind === 'retire' ? 'Ngừng sử dụng' : 'Gỡ liên kết'"
      :busy-label="action?.kind === 'retire' ? 'Đang xử lý...' : 'Đang gỡ...'"
      :confirm-icon="action?.kind === 'retire' ? 'block' : 'link_off'"
      tone="danger"
      :busy="actionBusy"
      :error-message="actionError"
      :reason-label="action?.kind === 'retire' ? 'Lý do ngừng sử dụng' : ''"
      :reason-error="reasonError"
      @confirm="confirmAction"
    >
      <template v-if="action?.kind === 'retire'">
        <p>
          <strong class="text-on-surface">“{{ action.material.title }}”</strong> sẽ ngừng sử dụng.
          Thao tác này <strong>không thể hoàn tác</strong>; học liệu và tệp vẫn được giữ.
        </p>
        <p>
          Sinh viên đăng ký trước thời điểm này vẫn xem được; sinh viên đăng ký sau sẽ không thấy
          học liệu.
        </p>
      </template>
      <template v-else-if="action">
        <p>
          Liên kết giữa <strong class="text-on-surface">“{{ action.material.title }}”</strong> và
          khóa học này sẽ bị xóa. Tệp không bị xóa; nếu học liệu không còn được dùng ở đâu, máy chủ
          chỉ ẩn bản ghi.
        </p>
      </template>
    </ConfirmActionDialog>

    <AttachMaterialDialog
      v-model:open="isAttachOpen"
      :course-id="courseId"
      :attached-document-ids="attachedIds"
      @attached="onAttached"
    />
    <MaterialContentDialog
      v-model:open="isContentOpen"
      :course-id="courseId"
      :material="contentMaterial"
    />
  </div>
</template>
