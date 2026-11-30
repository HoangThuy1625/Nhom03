<script setup>
import { computed, onMounted, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import BaseModal from '@/components/base/BaseModal.vue'
import BaseSelect from '@/components/base/BaseSelect.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import { QUIZ_REVIEW_LABELS } from '@/config/courseAdmin'
import {
  AI_QUESTION_COUNT_MAX,
  AI_QUESTION_COUNT_MIN,
  approveAiQuiz,
  generateAiQuiz,
  getAiQuiz,
  listAiQuizzes,
  rejectAiQuiz,
} from '@/services/adminAiQuizService'
import { listMaterials } from '@/services/adminCourseMaterialService'
import { attachCourseQuiz } from '@/services/adminCourseQuizService'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { formatDateTime } from '@/utils/format'

import ConfirmActionDialog from './ConfirmActionDialog.vue'

/**
 * AI tạo quiz từ học liệu đã trích xuất (AI-MVP). Lời gọi AI thật nằm ở backend; quiz mới ở trạng thái "Chờ duyệt",
 * admin xem trước câu hỏi + đáp án + giải thích rồi duyệt hoặc từ chối. Chỉ quiz đã duyệt mới gắn được vào khóa học
 * bằng API gắn quiz sẵn có (sau đó bật "bắt buộc" ở danh sách quiz bên dưới); sinh viên chỉ thấy quiz đã duyệt.
 */
const props = defineProps({
  courseId: { type: [Number, String], required: true },
})

const emit = defineEmits(['changed'])

const materials = ref([])
const quizzes = ref([])
const status = ref('loading') // loading | ready | error
const loadError = ref('')
const notice = ref('')
const actionError = ref('')

async function load() {
  status.value = 'loading'
  try {
    const [materialList, quizList] = await Promise.all([
      listMaterials(props.courseId),
      listAiQuizzes(props.courseId),
    ])
    materials.value = materialList
    quizzes.value = quizList
    status.value = 'ready'
  } catch (error) {
    loadError.value = normalizeCourseApiError(error).message
    status.value = 'error'
  }
}

onMounted(load)

/** Chỉ học liệu đang dùng đã có văn bản trích xuất mới làm nguồn được */
const sourceOptions = computed(() =>
  materials.value
    .filter((material) => !material.isRetired && material.hasContent)
    .map((material) => ({ value: String(material.id), label: material.title })),
)

// ---- Tạo quiz ----
const form = ref({ documentId: '', questionCount: '10' })
const formErrors = ref({ documentId: '', questionCount: '' })
const generating = ref(false)

async function generate() {
  if (generating.value) return
  notice.value = ''
  actionError.value = ''
  const count = Number(String(form.value.questionCount).trim())
  formErrors.value = {
    documentId: form.value.documentId ? '' : 'Vui lòng chọn học liệu.',
    questionCount:
      Number.isInteger(count) && count >= AI_QUESTION_COUNT_MIN && count <= AI_QUESTION_COUNT_MAX
        ? ''
        : `Số câu hỏi từ ${AI_QUESTION_COUNT_MIN} đến ${AI_QUESTION_COUNT_MAX}.`,
  }
  if (formErrors.value.documentId || formErrors.value.questionCount) return

  generating.value = true
  try {
    const quiz = await generateAiQuiz(props.courseId, {
      documentId: Number(form.value.documentId),
      questionCount: count,
    })
    notice.value = `AI đã tạo "${quiz.title}" (${quiz.questionCount} câu). Hãy xem trước và duyệt.`
    quizzes.value = [quiz, ...quizzes.value.filter((item) => item.id !== quiz.id)]
    openPreview(quiz)
  } catch (error) {
    const apiError = normalizeCourseApiError(error)
    formErrors.value.documentId = apiError.fieldErrors.document_id ?? ''
    formErrors.value.questionCount = apiError.fieldErrors.question_count ?? ''
    actionError.value = apiError.isTimeout
      ? 'AI phản hồi quá lâu. Vui lòng thử lại (có thể giảm số câu hỏi).'
      : apiError.message
  } finally {
    generating.value = false
  }
}

// ---- Xem trước ----
const previewOpen = ref(false)
const preview = ref(null)
const previewLoading = ref(false)

async function openPreview(quiz) {
  actionError.value = ''
  previewOpen.value = true
  if (quiz.questions) {
    preview.value = quiz
    return
  }
  preview.value = { ...quiz, questions: null }
  previewLoading.value = true
  try {
    preview.value = await getAiQuiz(props.courseId, quiz.id)
  } catch (error) {
    actionError.value = normalizeCourseApiError(error).message
    previewOpen.value = false
  } finally {
    previewLoading.value = false
  }
}

function replaceQuiz(updated) {
  quizzes.value = quizzes.value.map((item) =>
    item.id === updated.id ? { ...item, ...updated } : item,
  )
  if (preview.value?.id === updated.id)
    preview.value = { ...preview.value, ...updated, questions: preview.value.questions }
}

// ---- Duyệt / từ chối / gắn ----
const busyId = ref(null)

async function approve(quiz) {
  if (busyId.value) return
  busyId.value = quiz.id
  actionError.value = ''
  try {
    const updated = await approveAiQuiz(props.courseId, quiz.id)
    replaceQuiz(updated)
    notice.value = `Đã duyệt "${updated.title}". Có thể gắn quiz vào khóa học.`
  } catch (error) {
    actionError.value = normalizeCourseApiError(error).message
  } finally {
    busyId.value = null
  }
}

const rejectTarget = ref(null)
const rejectOpen = ref(false)
const rejecting = ref(false)
const rejectError = ref('')

function askReject(quiz) {
  previewOpen.value = false
  rejectTarget.value = quiz
  rejectError.value = ''
  rejectOpen.value = true
}

async function confirmReject(note) {
  if (!rejectTarget.value || rejecting.value) return
  rejecting.value = true
  rejectError.value = ''
  try {
    const updated = await rejectAiQuiz(props.courseId, rejectTarget.value.id, note)
    replaceQuiz(updated)
    rejectOpen.value = false
    notice.value = `Đã từ chối "${updated.title}".`
  } catch (error) {
    rejectError.value = normalizeCourseApiError(error).message
  } finally {
    rejecting.value = false
  }
}

async function attach(quiz) {
  if (busyId.value) return
  busyId.value = quiz.id
  actionError.value = ''
  try {
    await attachCourseQuiz(props.courseId, { quizId: quiz.id })
    replaceQuiz({ id: quiz.id, linkedCourseId: Number(props.courseId) })
    notice.value = `Đã gắn "${quiz.title}" vào khóa học (không bắt buộc). Có thể đặt bắt buộc ở danh sách quiz.`
    emit('changed')
  } catch (error) {
    actionError.value = normalizeCourseApiError(error).message
  } finally {
    busyId.value = null
  }
}

const isLinkedHere = (quiz) => String(quiz.linkedCourseId ?? '') === String(props.courseId)
const reviewLabel = (quiz) =>
  QUIZ_REVIEW_LABELS[quiz.reviewStatus] ?? { label: quiz.reviewStatus ?? '—', tone: 'neutral' }
</script>

<template>
  <BaseCard class="flex flex-col gap-space-md">
    <div class="flex flex-wrap items-center gap-space-sm">
      <MaterialIcon name="auto_awesome" :size="22" class="text-secondary" />
      <h2 class="font-headline-sm text-headline-sm text-on-surface">Tạo quiz bằng AI</h2>
      <StatusChip tone="ai" icon="smart_toy">AI thật</StatusChip>
    </div>
    <p class="font-body-sm text-body-sm text-on-surface-variant">
      AI soạn câu hỏi trắc nghiệm A–D kèm đáp án và giải thích từ nội dung văn bản đã trích xuất của
      học liệu. Quiz mới ở trạng thái <strong>Chờ duyệt</strong>; sinh viên chỉ làm được quiz đã
      duyệt và đã gắn vào khóa học.
    </p>

    <div v-if="status === 'loading'" class="flex flex-col gap-space-sm" aria-busy="true">
      <SkeletonBlock class="h-24 rounded-xl" />
    </div>
    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được dữ liệu">
      {{ loadError }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>

    <template v-else>
      <form
        class="grid gap-space-sm md:grid-cols-[1fr_10rem_auto] md:items-end"
        @submit.prevent="generate"
      >
        <BaseSelect
          v-model="form.documentId"
          label="Học liệu nguồn"
          :options="sourceOptions"
          placeholder="Chọn học liệu đã trích xuất"
          :error="formErrors.documentId"
          :disabled="generating"
          required
        />
        <BaseInput
          v-model="form.questionCount"
          label="Số câu hỏi"
          type="number"
          :hint="`${AI_QUESTION_COUNT_MIN}–${AI_QUESTION_COUNT_MAX} câu`"
          :error="formErrors.questionCount"
          :disabled="generating"
          required
        />
        <BaseButton
          type="submit"
          variant="dark"
          icon-left="auto_awesome"
          :loading="generating"
          :disabled="generating || sourceOptions.length === 0"
        >
          {{ generating ? 'AI đang tạo câu hỏi…' : 'Tạo quiz bằng AI' }}
        </BaseButton>
      </form>
      <p
        v-if="sourceOptions.length === 0"
        class="font-body-sm text-body-sm text-on-surface-variant"
      >
        Chưa có học liệu đang dùng nào có nội dung văn bản. Hãy tải lên và trích xuất nội dung ở tab
        Học liệu trước.
      </p>
      <BaseAlert v-if="generating" tone="info">
        AI đang đọc học liệu và soạn câu hỏi, thường mất 10–60 giây. Vui lòng không rời trang.
      </BaseAlert>
      <BaseAlert v-if="notice" tone="success">{{ notice }}</BaseAlert>
      <BaseAlert v-if="actionError" tone="error">{{ actionError }}</BaseAlert>

      <EmptyState
        v-if="quizzes.length === 0"
        icon="psychology_alt"
        title="Chưa có quiz AI"
        description="Quiz do AI tạo từ học liệu của khóa học sẽ xuất hiện tại đây."
      />
      <ul v-else class="flex flex-col gap-space-sm" aria-label="Quiz do AI tạo">
        <li
          v-for="quiz in quizzes"
          :key="quiz.id"
          class="flex flex-col gap-space-sm rounded-xl bg-surface-container-low p-space-md lg:flex-row lg:items-center lg:justify-between"
        >
          <div class="flex min-w-0 flex-col gap-1">
            <div class="flex flex-wrap items-center gap-space-xs">
              <StatusChip :tone="reviewLabel(quiz).tone">{{ reviewLabel(quiz).label }}</StatusChip>
              <StatusChip v-if="isLinkedHere(quiz)" tone="info" icon="link"
                >Đã gắn vào khóa học</StatusChip
              >
              <span class="font-label-sm text-label-sm text-outline">#{{ quiz.id }}</span>
            </div>
            <p class="font-label-lg text-label-lg break-words text-on-surface">{{ quiz.title }}</p>
            <p class="font-body-sm text-body-sm break-words text-on-surface-variant">
              {{ quiz.questionCount }} câu · Nguồn: {{ quiz.sourceTitle ?? '—' }} ·
              {{ quiz.aiModel }} ·
              {{ formatDateTime(quiz.generatedAt) }}
            </p>
            <p v-if="quiz.reviewNote" class="font-body-sm text-body-sm text-on-error-container">
              Lý do từ chối: {{ quiz.reviewNote }}
            </p>
          </div>
          <div class="flex flex-wrap gap-space-xs">
            <BaseButton
              variant="secondary"
              size="sm"
              icon-left="visibility"
              @click="openPreview(quiz)"
            >
              Xem trước
            </BaseButton>
            <template v-if="quiz.reviewStatus === 'pending'">
              <BaseButton
                variant="primary"
                size="sm"
                icon-left="check"
                :loading="busyId === quiz.id"
                :disabled="busyId !== null"
                @click="approve(quiz)"
              >
                Duyệt
              </BaseButton>
              <BaseButton
                variant="ghost"
                size="sm"
                icon-left="block"
                :disabled="busyId !== null"
                @click="askReject(quiz)"
              >
                Từ chối
              </BaseButton>
            </template>
            <BaseButton
              v-else-if="quiz.reviewStatus === 'approved' && !quiz.linkedCourseId"
              variant="primary"
              size="sm"
              icon-left="add_link"
              :loading="busyId === quiz.id"
              :disabled="busyId !== null"
              @click="attach(quiz)"
            >
              Gắn vào khóa học
            </BaseButton>
          </div>
        </li>
      </ul>
    </template>

    <BaseModal
      v-model:open="previewOpen"
      :title="preview ? `Xem trước: ${preview.title}` : 'Xem trước quiz'"
    >
      <div
        v-if="previewLoading || !preview?.questions"
        class="flex flex-col gap-space-sm"
        aria-busy="true"
      >
        <SkeletonBlock v-for="index in 3" :key="index" class="h-24 rounded-xl" />
      </div>
      <ol v-else class="flex flex-col gap-space-md" aria-label="Câu hỏi của quiz">
        <li
          v-for="question in preview.questions"
          :key="question.id"
          class="flex flex-col gap-space-xs"
        >
          <p class="font-label-lg text-label-lg break-words whitespace-pre-line text-on-surface">
            {{ question.position }}. {{ question.content }}
          </p>
          <ul class="flex flex-col gap-1">
            <li
              v-for="choice in question.choices"
              :key="choice.key"
              class="flex items-start gap-space-xs rounded-lg px-space-sm py-1 font-body-sm text-body-sm"
              :class="
                choice.key === question.correctAnswer
                  ? 'bg-status-success-container text-status-success font-semibold'
                  : 'text-on-surface-variant'
              "
            >
              <span class="shrink-0 font-bold">{{ choice.key }}.</span>
              <span class="break-words">{{ choice.text }}</span>
              <MaterialIcon
                v-if="choice.key === question.correctAnswer"
                name="check_circle"
                :size="18"
                class="ml-auto"
              />
            </li>
          </ul>
          <p
            class="rounded-lg bg-surface-container-low px-space-sm py-1 font-body-sm text-body-sm text-on-surface-variant"
          >
            <strong>Giải thích:</strong> {{ question.explanation }}
          </p>
        </li>
      </ol>
      <template v-if="preview?.reviewStatus === 'pending' && preview?.questions" #footer>
        <BaseButton
          variant="secondary"
          icon-left="block"
          :disabled="busyId !== null"
          @click="askReject(preview)"
        >
          Từ chối
        </BaseButton>
        <BaseButton
          variant="primary"
          icon-left="check"
          :loading="busyId === preview.id"
          :disabled="busyId !== null"
          @click="approve(preview)"
        >
          Duyệt quiz
        </BaseButton>
      </template>
    </BaseModal>

    <ConfirmActionDialog
      v-model:open="rejectOpen"
      title="Từ chối quiz AI?"
      confirm-label="Từ chối"
      busy-label="Đang từ chối..."
      confirm-icon="block"
      tone="danger"
      reason-label="Lý do từ chối"
      :busy="rejecting"
      :error-message="rejectError"
      @confirm="confirmReject"
    >
      Quiz "{{ rejectTarget?.title }}" sẽ không được dùng cho khóa học. Lý do được lưu để tham khảo.
    </ConfirmActionDialog>
  </BaseCard>
</template>
