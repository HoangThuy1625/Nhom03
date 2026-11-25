<script setup>
import { computed, onMounted, reactive, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import BaseCheckbox from '@/components/base/BaseCheckbox.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import { QUIZ_REVIEW_LABELS, QUIZ_SOURCE_LABELS } from '@/config/courseAdmin'
import { MATERIAL_SORT_ORDER_MAX } from '@/services/adminCourseMaterialService'
import {
  attachCourseQuiz,
  detachCourseQuiz,
  listCourseQuizzes,
  updateCourseQuiz,
} from '@/services/adminCourseQuizService'
import { normalizeCourseApiError } from '@/services/courseApiError'

import ConfirmActionDialog from './ConfirmActionDialog.vue'

/**
 * Quiz của khóa học (P0.2b-4) – chỉ quản lý LIÊN KẾT quiz AI đã có: gắn theo ID, đặt/bỏ bắt buộc, sắp xếp, gỡ.
 * Không tạo quiz, không soạn/sửa câu hỏi, không hiển thị đáp án (Resource không trả). Tạo quiz bằng AI và duyệt quiz
 * thuộc P0.2c – chưa khả dụng. Sau enrollment đầu tiên backend khóa is_required và việc gỡ quiz.
 */
const props = defineProps({
  courseId: { type: [Number, String], required: true },
  enrollmentsCount: { type: Number, default: null },
})

const emit = defineEmits(['changed'])

const quizzes = ref([])
const status = ref('loading')
const loadError = ref('')
const notice = ref({ tone: 'success', text: '', conditions: [] })
const busyIds = reactive(new Set())
const sortDrafts = reactive({})

const hasEnrollments = computed(() => (props.enrollmentsCount ?? 0) > 0)

/** silent: tải lại sau thao tác, giữ nguyên danh sách đang hiển thị (không chớp skeleton) */
async function load({ silent = false } = {}) {
  if (!silent || status.value !== 'ready') status.value = 'loading'
  loadError.value = ''
  try {
    const items = await listCourseQuizzes(props.courseId)
    quizzes.value = items
    items.forEach((quiz) => (sortDrafts[quiz.id] = String(quiz.sortOrder)))
    status.value = 'ready'
  } catch (error) {
    loadError.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy khóa học.',
    }).message
    status.value = 'error'
  }
}

onMounted(() => load())

function showError(error) {
  const apiError = normalizeCourseApiError(error, {
    notFoundMessage: 'Không tìm thấy quiz trong khóa học.',
  })
  notice.value = { tone: 'error', text: apiError.message, conditions: apiError.failedConditions }
}

async function refreshAfterChange(text) {
  notice.value = { tone: 'success', text, conditions: [] }
  await load({ silent: true })
  emit('changed')
}

function sortDraftError(quiz) {
  const text = String(sortDrafts[quiz.id] ?? '').trim()
  return /^\d+$/.test(text) && Number(text) <= MATERIAL_SORT_ORDER_MAX ? '' : 'Số nguyên 0–100000'
}

async function update(quiz, changes, message) {
  if (busyIds.has(quiz.id)) return
  busyIds.add(quiz.id)
  try {
    await updateCourseQuiz(props.courseId, quiz.id, changes)
    await refreshAfterChange(message)
  } catch (error) {
    showError(error)
  } finally {
    busyIds.delete(quiz.id)
  }
}

function toggleRequired(quiz) {
  update(
    quiz,
    { isRequired: !quiz.isRequired },
    quiz.isRequired
      ? `Đã bỏ bắt buộc “${quiz.title}”.`
      : `Đã đặt “${quiz.title}” là quiz bắt buộc.`,
  )
}

function saveSortOrder(quiz) {
  if (sortDraftError(quiz)) return
  update(
    quiz,
    { sortOrder: Number(String(sortDrafts[quiz.id]).trim()) },
    `Đã cập nhật thứ tự “${quiz.title}”.`,
  )
}

// ---------- Gắn quiz theo ID ----------
const attachForm = reactive({ quizId: '', isRequired: false, sortOrder: '' })
const attachErrors = reactive({ quizId: '', sortOrder: '' })
const attaching = ref(false)

async function attach() {
  if (attaching.value) return
  attachErrors.quizId = /^[1-9]\d*$/.test(String(attachForm.quizId).trim())
    ? ''
    : 'Vui lòng nhập mã quiz hợp lệ.'
  const sortText = String(attachForm.sortOrder ?? '').trim()
  attachErrors.sortOrder =
    sortText === '' || (/^\d+$/.test(sortText) && Number(sortText) <= MATERIAL_SORT_ORDER_MAX)
      ? ''
      : `Thứ tự hiển thị phải là số nguyên từ 0 đến ${MATERIAL_SORT_ORDER_MAX}.`
  if (attachErrors.quizId || attachErrors.sortOrder) return

  attaching.value = true
  try {
    const quiz = await attachCourseQuiz(props.courseId, {
      quizId: Number(String(attachForm.quizId).trim()),
      isRequired: attachForm.isRequired,
      sortOrder: sortText === '' ? null : Number(sortText),
    })
    attachForm.quizId = ''
    attachForm.isRequired = false
    attachForm.sortOrder = ''
    await refreshAfterChange(`Đã gắn quiz “${quiz.title}”.`)
  } catch (error) {
    const apiError = normalizeCourseApiError(error, { notFoundMessage: 'Không tìm thấy khóa học.' })
    attachErrors.quizId = apiError.fieldErrors.quiz_id ?? ''
    attachErrors.sortOrder = apiError.fieldErrors.sort_order ?? ''
    if (!attachErrors.quizId && !attachErrors.sortOrder) {
      notice.value = {
        tone: 'error',
        text: apiError.message,
        conditions: apiError.failedConditions,
      }
    }
  } finally {
    attaching.value = false
  }
}

// ---------- Gỡ liên kết ----------
const detachTarget = ref(null)
const detaching = ref(false)
const detachError = ref('')
const isDetachOpen = computed({
  get: () => detachTarget.value !== null,
  set: (open) => {
    if (!open && !detaching.value) detachTarget.value = null
  },
})

function askDetach(quiz) {
  detachError.value = ''
  detachTarget.value = quiz
}

async function confirmDetach() {
  if (detaching.value || !detachTarget.value) return
  const quiz = detachTarget.value
  detaching.value = true
  detachError.value = ''
  try {
    await detachCourseQuiz(props.courseId, quiz.id)
    detachTarget.value = null
    await refreshAfterChange(`Đã gỡ quiz “${quiz.title}” khỏi khóa học (quiz không bị xóa).`)
  } catch (error) {
    detachError.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy quiz trong khóa học.',
    }).message
  } finally {
    detaching.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-space-lg">
    <BaseCard class="flex flex-col gap-space-md">
      <div class="flex flex-col gap-1">
        <h2 class="font-headline-sm text-headline-sm text-on-surface">Quiz của khóa học</h2>
        <p class="font-body-sm text-body-sm text-on-surface-variant">
          Quiz do AI tạo từ học liệu và được quản trị viên duyệt. Khóa học cần ít nhất một quiz bắt
          buộc để công bố.
        </p>
      </div>
      <BaseAlert tone="warning" title="Tạo quiz bằng AI chưa khả dụng">
        Chức năng yêu cầu AI tạo quiz và duyệt quiz thuộc giai đoạn P0.2c. Hiện chỉ quản lý được
        quiz đã có trong hệ thống; không có chức năng tạo quiz hay soạn câu hỏi thủ công.
      </BaseAlert>
      <BaseAlert v-if="hasEnrollments" tone="info">
        Khóa học đã có sinh viên đăng ký: không đổi được trạng thái bắt buộc, không gỡ được quiz;
        chỉ thêm quiz không bắt buộc đã duyệt và sắp xếp.
      </BaseAlert>
      <BaseAlert v-if="notice.text" :tone="notice.tone">
        {{ notice.text }}
        <ul v-if="notice.conditions.length" class="mt-space-xs flex flex-col gap-1">
          <li
            v-for="(condition, index) in notice.conditions"
            :key="`${condition.code}-${index}`"
            class="flex gap-space-xs"
          >
            <MaterialIcon name="close" :size="16" class="mt-0.5 shrink-0" />
            <span>{{ condition.message }}</span>
          </li>
        </ul>
      </BaseAlert>

      <div v-if="status === 'loading'" class="flex flex-col gap-space-sm">
        <SkeletonBlock v-for="index in 2" :key="index" class="h-16 w-full rounded-xl" />
      </div>
      <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được danh sách quiz">
        {{ loadError }}
        <div class="mt-space-sm">
          <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
            >Thử lại</BaseButton
          >
        </div>
      </BaseAlert>
      <EmptyState
        v-else-if="quizzes.length === 0"
        icon="quiz"
        title="Chưa có quiz"
        description="Quiz sẽ xuất hiện ở đây sau khi chức năng tạo quiz bằng AI (P0.2c) được triển khai."
      />
      <ul v-else class="flex flex-col gap-space-sm">
        <li
          v-for="quiz in quizzes"
          :key="quiz.id"
          class="flex flex-col gap-space-sm rounded-xl border border-outline-variant/30 bg-surface-container-lowest p-space-md lg:flex-row lg:items-center"
        >
          <div class="min-w-0 flex-1">
            <p class="truncate font-label-lg text-label-lg text-on-surface">
              #{{ quiz.id }} · {{ quiz.title }}
            </p>
            <p class="font-body-sm text-body-sm text-on-surface-variant">
              {{ quiz.questionCount ?? '—' }} câu (thực tế {{ quiz.actualQuestionCount ?? '—' }})
              <span v-if="quiz.generatedByAi">
                · AI{{ quiz.aiModel ? ` (${quiz.aiModel})` : '' }}</span
              >
              <span v-if="quiz.source?.title"> · Nguồn: {{ quiz.source.title }}</span>
            </p>
            <div class="mt-1 flex flex-wrap gap-space-xs">
              <StatusChip v-if="quiz.isRequired" tone="ai" icon="star">Bắt buộc</StatusChip>
              <StatusChip
                v-if="quiz.reviewStatus"
                :tone="QUIZ_REVIEW_LABELS[quiz.reviewStatus]?.tone ?? 'neutral'"
              >
                {{ QUIZ_REVIEW_LABELS[quiz.reviewStatus]?.label ?? quiz.reviewStatus }}
              </StatusChip>
              <StatusChip
                v-if="quiz.source"
                :tone="QUIZ_SOURCE_LABELS[quiz.source.status]?.tone ?? 'neutral'"
              >
                {{ QUIZ_SOURCE_LABELS[quiz.source.status]?.label ?? quiz.source.status }}
              </StatusChip>
              <StatusChip v-if="quiz.isDeleted" tone="danger">Quiz đã bị xóa</StatusChip>
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-space-xs">
            <label
              class="flex items-center gap-1 font-label-sm text-label-sm text-on-surface-variant"
            >
              Thứ tự
              <input
                v-model="sortDrafts[quiz.id]"
                inputmode="numeric"
                class="h-9 w-20 rounded-lg border border-outline-variant/30 bg-surface-container-low px-2 font-body-sm text-body-sm text-on-surface"
                :aria-invalid="sortDraftError(quiz) ? 'true' : undefined"
                :disabled="busyIds.has(quiz.id)"
              />
            </label>
            <BaseButton
              v-if="String(sortDrafts[quiz.id] ?? '').trim() !== String(quiz.sortOrder)"
              size="sm"
              variant="soft"
              icon-left="save"
              :disabled="Boolean(sortDraftError(quiz))"
              :loading="busyIds.has(quiz.id)"
              @click="saveSortOrder(quiz)"
            >
              Lưu
            </BaseButton>
            <BaseButton
              size="sm"
              variant="soft"
              :icon-left="quiz.isRequired ? 'star_outline' : 'star'"
              :loading="busyIds.has(quiz.id)"
              :disabled="hasEnrollments"
              @click="toggleRequired(quiz)"
            >
              {{ quiz.isRequired ? 'Bỏ bắt buộc' : 'Đặt bắt buộc' }}
            </BaseButton>
            <BaseButton
              size="sm"
              variant="ghost"
              icon-left="link_off"
              :disabled="busyIds.has(quiz.id) || hasEnrollments"
              @click="askDetach(quiz)"
            >
              Gỡ khỏi khóa học
            </BaseButton>
          </div>
        </li>
      </ul>
    </BaseCard>

    <BaseCard>
      <form class="flex flex-col gap-space-md" novalidate @submit.prevent="attach">
        <div class="flex flex-col gap-1">
          <h3 class="font-headline-sm text-headline-sm text-on-surface">Gắn quiz đã có theo mã</h3>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            Chỉ quiz khóa học do AI tạo, chưa thuộc khóa học nào và có tài liệu nguồn là học liệu
            đang dùng của khóa học này. Backend chưa có danh sách quiz để chọn, nên cần nhập mã
            quiz.
          </p>
        </div>
        <div class="grid gap-space-md md:grid-cols-[1fr_200px]">
          <BaseInput
            v-model="attachForm.quizId"
            label="Mã quiz"
            inputmode="numeric"
            :error="attachErrors.quizId"
            :disabled="attaching"
            required
          />
          <BaseInput
            v-model="attachForm.sortOrder"
            label="Thứ tự hiển thị"
            inputmode="numeric"
            hint="Để trống: xếp cuối."
            :error="attachErrors.sortOrder"
            :disabled="attaching"
          />
        </div>
        <BaseCheckbox
          v-model="attachForm.isRequired"
          label="Đặt là quiz bắt buộc (quiz phải đã duyệt, 5–20 câu hợp lệ)"
          :disabled="attaching"
        />
        <div class="flex justify-end">
          <BaseButton type="submit" variant="dark" icon-left="add_link" :loading="attaching">
            {{ attaching ? 'Đang gắn...' : 'Gắn quiz' }}
          </BaseButton>
        </div>
      </form>
    </BaseCard>

    <ConfirmActionDialog
      v-model:open="isDetachOpen"
      title="Gỡ quiz khỏi khóa học?"
      confirm-label="Gỡ quiz"
      busy-label="Đang gỡ..."
      confirm-icon="link_off"
      tone="danger"
      :busy="detaching"
      :error-message="detachError"
      @confirm="confirmDetach"
    >
      <p>
        Quiz <strong class="text-on-surface">“{{ detachTarget?.title }}”</strong> sẽ không còn thuộc
        khóa học này. Quiz, câu hỏi và tài liệu nguồn không bị xóa.
      </p>
    </ConfirmActionDialog>
  </div>
</template>
