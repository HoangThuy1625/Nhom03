<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseModal from '@/components/base/BaseModal.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import ProgressBar from '@/components/base/ProgressBar.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import { formatClock } from '@/components/features/personal-quizzes/personalQuizFormat'
import QuizQuestionCard from '@/components/features/student-quizzes/QuizQuestionCard.vue'
import QuizQuestionNav from '@/components/features/student-quizzes/QuizQuestionNav.vue'
import QuizResultView from '@/components/features/student-quizzes/QuizResultView.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { getPersonalQuiz, submitPersonalQuiz } from '@/services/personalQuizService'
import { buildSubmissionPayload, elapsedSeconds } from '@/services/studentQuizService'
import { useAuthStore } from '@/stores/auth'
import { createUuidV4, SecureRandomUnavailableError } from '@/utils/uuid'

/**
 * Làm quiz cá nhân (QUIZ-CÁ-NHÂN C3) – bố cục Stitch "Luyện tập Quiz AI": thẻ đầu (nhãn quiz AI, nguồn, tiến độ, đồng
 * hồ), câu hỏi bên trái, bảng trạng thái câu hỏi + nút nộp bên phải. Đồng hồ ĐẾM thời gian đã làm (không có giới hạn
 * thời gian); không có gợi ý/phân tích AI thời gian thực (không có dữ liệu backend tương ứng).
 *
 * Cùng cơ chế nộp với quiz khóa học (QuizTakePage): xác nhận → ĐÓNG BĂNG payload (mã lượt nộp UUID, thời gian, đủ mọi
 * câu) → POST một lần; lỗi có thể gửi lại giữ nguyên payload, server idempotent theo mã lượt nộp. Cảnh báo khi rời
 * trang lúc đang làm dở. Bài làm là lượt luyện tập: không ảnh hưởng tiến độ, điểm hay chứng chỉ khóa học.
 */
const props = defineProps({
  quizId: { type: String, required: true },
})

const router = useRouter()
const backRoute = { name: 'quizzes' }
const PRACTICE_NOTE =
  'Quiz cá nhân là lượt luyện tập: kết quả được lưu vào lịch sử và thống kê của bạn nhưng không ảnh hưởng tiến độ, điểm hay chứng chỉ khóa học.'

const quiz = ref(null)
const status = ref('loading') // loading | ready | error
const notFound = ref(false)
const errorMessage = ref('')
const answers = ref({})
const currentIndex = ref(0)
let startedAt = 0
let requestId = 0

const now = ref(Date.now())
let clockTimer = null

const confirmOpen = ref(false)
const frozenPayload = ref(null)
const submitting = ref(false)
const submitError = ref(null)
const submission = ref(null)
let submitRequestId = 0

function resetAttemptState() {
  answers.value = {}
  currentIndex.value = 0
  confirmOpen.value = false
  frozenPayload.value = null
  submitting.value = false
  submitError.value = null
  submission.value = null
}

function startClock() {
  stopClock()
  now.value = Date.now()
  clockTimer = window.setInterval(() => {
    now.value = Date.now()
  }, 1000)
}

function stopClock() {
  if (clockTimer !== null) window.clearInterval(clockTimer)
  clockTimer = null
}

async function load() {
  const current = ++requestId
  submitRequestId++
  status.value = 'loading'
  quiz.value = null
  resetAttemptState()
  notFound.value = false
  errorMessage.value = ''
  try {
    const result = await getPersonalQuiz(props.quizId)
    if (current !== requestId) return
    quiz.value = result
    answers.value = Object.fromEntries(result.questions.map((question) => [question.id, null]))
    startedAt = Date.now()
    startClock()
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    const apiError = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy quiz hoặc quiz đã bị xóa.',
    })
    if (apiError.kind === 'forbidden') {
      router.replace({ name: 'forbidden' })
      return
    }
    notFound.value = apiError.isNotFound
    errorMessage.value = apiError.message
    status.value = 'error'
  }
}

watch(
  () => props.quizId,
  () => {
    load()
    window.scrollTo({ top: 0 })
  },
  { immediate: true },
)

const questions = computed(() => quiz.value?.questions ?? [])
const currentQuestion = computed(() => questions.value[currentIndex.value] ?? null)
const answeredCount = computed(
  () => questions.value.filter((question) => answers.value[question.id] != null).length,
)
const unansweredCount = computed(() => questions.value.length - answeredCount.value)
const progressPercent = computed(() =>
  questions.value.length ? Math.round((answeredCount.value / questions.value.length) * 100) : 0,
)
const hasPrevious = computed(() => currentIndex.value > 0)
const hasNext = computed(() => currentIndex.value < questions.value.length - 1)
const answersLocked = computed(() => frozenPayload.value !== null)
const canOpenConfirm = computed(
  () => status.value === 'ready' && !answersLocked.value && !submission.value,
)
const canRetry = computed(
  () =>
    frozenPayload.value !== null &&
    !submitting.value &&
    !submission.value &&
    submitError.value?.retryable === true,
)
const elapsedLabel = computed(() =>
  formatClock(
    frozenPayload.value ? frozenPayload.value.time_spent_seconds : (now.value - startedAt) / 1000,
  ),
)

function setAnswer(questionId, key) {
  if (answersLocked.value) return
  answers.value = { ...answers.value, [questionId]: key }
}

function goTo(index) {
  if (index >= 0 && index < questions.value.length) currentIndex.value = index
}

function openConfirm() {
  if (canOpenConfirm.value) confirmOpen.value = true
}

function describeSubmitError(error) {
  const apiError = normalizeCourseApiError(error, {
    notFoundMessage: 'Quiz không còn tồn tại (có thể đã bị xóa).',
  })
  if (apiError.kind === 'network') {
    return {
      kind: 'network',
      title: 'Chưa nhận được phản hồi từ máy chủ',
      message: `${apiError.isTimeout ? 'Máy chủ phản hồi quá lâu.' : 'Kết nối tới máy chủ bị gián đoạn.'} Bài làm có thể đã được ghi nhận. Bấm "Gửi lại" để gửi lại đúng bài làm này – hệ thống không tạo bài nộp trùng.`,
      retryable: true,
    }
  }
  if (apiError.kind === 'invalid_response') {
    return {
      kind: 'invalid_response',
      title: 'Không đọc được kết quả',
      message:
        'Máy chủ đã phản hồi nhưng dữ liệu kết quả không đúng định dạng. Bấm "Gửi lại" để nhận lại kết quả của chính bài làm này.',
      retryable: true,
    }
  }
  switch (apiError.status) {
    case 503:
      return {
        kind: 'busy',
        title: 'Hệ thống đang bận',
        message: `${apiError.code === 'submission_busy' ? apiError.message : 'Máy chủ tạm thời không xử lý được bài nộp.'} Vui lòng đợi vài giây rồi bấm "Gửi lại".`,
        retryable: true,
      }
    case 429:
      return {
        kind: 'rate_limited',
        title: 'Gửi quá nhanh',
        message:
          'Bạn đã gửi bài quá nhiều lần trong thời gian ngắn. Vui lòng đợi khoảng một phút rồi bấm "Gửi lại" – bài làm vẫn được giữ nguyên.',
        retryable: true,
      }
    case 409:
      return {
        kind: 'conflict',
        title: 'Mã lượt nộp bị xung đột',
        message: `${apiError.code === 'submission_token_conflict' ? apiError.message : 'Bài nộp xung đột với dữ liệu trên máy chủ.'} Hãy tải lại đề để bắt đầu một lượt làm mới.`,
        retryable: false,
      }
    case 422:
      return {
        kind: 'validation',
        title: 'Bài nộp không hợp lệ',
        message: `${apiError.message} Hãy tải lại đề để làm lượt mới.`,
        retryable: false,
      }
    case 404:
      return {
        kind: 'not_found',
        title: 'Quiz không còn tồn tại',
        message: apiError.message,
        retryable: false,
        notFound: true,
      }
    case 401:
    case 419:
      return {
        kind: 'session',
        title: 'Phiên đăng nhập đã hết hạn',
        message: 'Vui lòng đăng nhập lại. Câu trả lời trên trang này chưa được nộp.',
        retryable: false,
      }
    default:
      if (apiError.status >= 500) {
        return {
          kind: 'server',
          title: 'Máy chủ gặp sự cố',
          message: `${apiError.message} Bài làm có thể đã được ghi nhận – bấm "Gửi lại" để gửi lại đúng bài làm này.`,
          retryable: true,
        }
      }
      return {
        kind: apiError.kind,
        title: 'Không nộp được bài',
        message: apiError.message,
        retryable: false,
      }
  }
}

async function sendFrozenPayload() {
  if (submitting.value || submission.value || frozenPayload.value === null) return
  const current = ++submitRequestId
  const payload = frozenPayload.value
  submitting.value = true
  submitError.value = null
  try {
    const outcome = await submitPersonalQuiz(props.quizId, payload)
    if (current !== submitRequestId) return
    submission.value = outcome
    stopClock()
    window.scrollTo({ top: 0 })
  } catch (error) {
    if (current !== submitRequestId) return
    if (error?.response?.status === 403) {
      router.replace({ name: 'forbidden' })
      return
    }
    submitError.value = describeSubmitError(error)
  } finally {
    if (current === submitRequestId) submitting.value = false
  }
}

function confirmSubmit() {
  if (!canOpenConfirm.value || submitting.value) return
  confirmOpen.value = false
  try {
    frozenPayload.value = buildSubmissionPayload({
      token: createUuidV4(),
      timeSpentSeconds: elapsedSeconds(startedAt, Date.now()),
      questions: questions.value,
      answers: answers.value,
    })
  } catch (error) {
    submitError.value = {
      kind: 'client',
      title: 'Không thể nộp bài trên trình duyệt này',
      message:
        error instanceof SecureRandomUnavailableError
          ? 'Trình duyệt không hỗ trợ tạo mã lượt nộp an toàn. Vui lòng dùng trình duyệt khác hoặc truy cập qua HTTPS.'
          : 'Không tạo được bài nộp. Vui lòng tải lại đề và thử lại.',
      retryable: false,
    }
    return
  }
  stopClock()
  sendFrozenPayload()
}

function retake() {
  load()
  window.scrollTo({ top: 0 })
}

// ---- Đang làm dở: cảnh báo khi tải lại/đóng tab và khi điều hướng trong ứng dụng ----
const hasUnsavedWork = computed(
  () =>
    status.value === 'ready' &&
    !submission.value &&
    (answeredCount.value > 0 || frozenPayload.value !== null),
)

function onBeforeUnload(event) {
  if (!hasUnsavedWork.value) return
  event.preventDefault()
  event.returnValue = ''
}

watch(
  hasUnsavedWork,
  (warn) => {
    if (warn) window.addEventListener('beforeunload', onBeforeUnload)
    else window.removeEventListener('beforeunload', onBeforeUnload)
  },
  { immediate: true },
)

const authStore = useAuthStore()
const FORCED_DESTINATIONS = Object.freeze(['login', 'forbidden'])
const leaveConfirmOpen = ref(false)
let resolveLeave = null

function settleLeave(allow) {
  const resolve = resolveLeave
  resolveLeave = null
  leaveConfirmOpen.value = false
  resolve?.(allow)
}

function confirmLeave(to) {
  settleLeave(false)
  if (!hasUnsavedWork.value) return true
  if (!authStore.isAuthenticated || FORCED_DESTINATIONS.includes(to.name)) return true
  return new Promise((resolve) => {
    resolveLeave = resolve
    leaveConfirmOpen.value = true
  })
}

watch(leaveConfirmOpen, (open) => {
  if (!open && resolveLeave) settleLeave(false)
})

onBeforeRouteLeave((to) => confirmLeave(to))
onBeforeRouteUpdate((to, from) =>
  to.params.quizId === from.params.quizId ? true : confirmLeave(to),
)

onBeforeUnmount(() => {
  requestId++
  submitRequestId++
  stopClock()
  settleLeave(false)
  window.removeEventListener('beforeunload', onBeforeUnload)
})
</script>

<template>
  <div class="mx-auto flex w-full max-w-6xl flex-col gap-space-lg" data-testid="personal-quiz-take">
    <BaseButton variant="ghost" size="sm" icon-left="arrow_back" class="self-start" :to="backRoute">
      Về Luyện tập Quiz AI
    </BaseButton>

    <div v-if="status === 'loading'" class="flex flex-col gap-space-md" aria-busy="true">
      <SkeletonBlock class="h-32 w-full rounded-xl" />
      <div class="grid gap-space-lg xl:grid-cols-12">
        <SkeletonBlock class="h-96 rounded-xl xl:col-span-8" />
        <SkeletonBlock class="h-64 rounded-xl xl:col-span-4" />
      </div>
    </div>

    <EmptyState
      v-else-if="status === 'error' && notFound"
      icon="search_off"
      title="Không tìm thấy quiz"
      description="Quiz không tồn tại, đã bị xóa hoặc không phải quiz của bạn."
    >
      <BaseButton variant="secondary" icon-left="arrow_back" :to="backRoute">
        Về Luyện tập Quiz AI
      </BaseButton>
    </EmptyState>

    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được đề quiz">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load">
          Thử tải lại
        </BaseButton>
      </div>
    </BaseAlert>

    <QuizResultView
      v-else-if="quiz && submission"
      :result="submission.result"
      :quiz-title="quiz.title"
      :created="submission.created"
      :back-route="backRoute"
      back-label="Về Luyện tập Quiz AI"
      :practice-note="PRACTICE_NOTE"
    >
      <template #actions>
        <BaseButton variant="primary" icon-left="replay" data-testid="quiz-retake" @click="retake">
          Làm lại quiz này
        </BaseButton>
      </template>
    </QuizResultView>

    <template v-else-if="quiz && currentQuestion">
      <header
        class="flex flex-col gap-space-md rounded-xl bg-surface-container-lowest p-space-md shadow-sm md:p-space-lg lg:flex-row lg:items-center lg:justify-between"
      >
        <div class="flex min-w-0 flex-col gap-space-xs">
          <div class="flex flex-wrap items-center gap-space-xs">
            <StatusChip tone="info" icon="psychology_alt">
              Quiz AI cá nhân · {{ quiz.questionCount }} câu hỏi
            </StatusChip>
            <StatusChip tone="neutral" icon="replay">Luyện tập</StatusChip>
          </div>
          <p
            class="flex items-center gap-1 font-label-sm text-label-sm break-words text-on-surface-variant"
          >
            <MaterialIcon name="description" :size="16" class="shrink-0 text-outline" />
            Nguồn: {{ quiz.source.title || 'Tài liệu' }}
          </p>
          <h1 class="font-headline-lg text-headline-lg break-words text-on-surface">
            {{ quiz.title }}
          </h1>
        </div>
        <div class="flex shrink-0 flex-col gap-space-sm sm:flex-row lg:flex-col xl:flex-row">
          <div
            class="flex items-center gap-space-sm rounded-xl bg-surface-container-low p-space-md"
            data-testid="quiz-clock"
          >
            <MaterialIcon name="timer" :size="24" class="text-secondary" />
            <div>
              <div class="font-label-sm text-label-sm text-outline uppercase">Đã làm</div>
              <div
                class="font-headline-sm text-headline-sm font-bold text-on-surface tabular-nums"
                aria-live="off"
              >
                {{ elapsedLabel }}
              </div>
            </div>
          </div>
          <div class="rounded-xl bg-surface-container-low p-space-md sm:w-56">
            <div
              class="mb-1 flex justify-between font-label-sm text-label-sm text-on-surface-variant"
            >
              <span>Đã trả lời</span>
              <span data-testid="quiz-answered">{{ answeredCount }}/{{ quiz.questionCount }}</span>
            </div>
            <ProgressBar :value="progressPercent" size="sm" aria-hidden="true" />
          </div>
        </div>
      </header>

      <BaseAlert v-if="submitting" tone="info" title="Đang nộp bài">
        Vui lòng không đóng hoặc tải lại trang cho tới khi có kết quả.
      </BaseAlert>
      <BaseAlert
        v-else-if="submitError"
        :tone="submitError.retryable ? 'warning' : 'error'"
        :title="submitError.title"
      >
        <span data-testid="quiz-submit-error">{{ submitError.message }}</span>
        <div class="mt-space-sm flex flex-wrap gap-space-sm">
          <BaseButton
            v-if="submitError.retryable"
            variant="primary"
            size="sm"
            icon-left="send"
            :disabled="!canRetry"
            data-testid="quiz-resend"
            @click="sendFrozenPayload"
          >
            Gửi lại
          </BaseButton>
          <BaseButton
            v-else-if="!submitError.notFound && submitError.kind !== 'session'"
            variant="secondary"
            size="sm"
            icon-left="refresh"
            @click="load"
          >
            Tải lại đề và làm lượt mới
          </BaseButton>
          <BaseButton
            v-if="submitError.notFound"
            variant="secondary"
            size="sm"
            icon-left="arrow_back"
            :to="backRoute"
          >
            Về Luyện tập Quiz AI
          </BaseButton>
        </div>
      </BaseAlert>
      <BaseAlert v-else-if="answersLocked" tone="info">
        Câu trả lời đã được khóa để gửi đúng bài làm đã xác nhận.
      </BaseAlert>

      <div class="grid items-start gap-space-lg xl:grid-cols-12">
        <article
          class="flex flex-col gap-space-lg rounded-xl bg-surface-container-lowest p-space-md shadow-sm md:p-space-lg xl:col-span-8"
          aria-live="polite"
        >
          <QuizQuestionCard
            :key="currentQuestion.id"
            :question="currentQuestion"
            :total="quiz.questionCount"
            :model-value="answers[currentQuestion.id]"
            :disabled="answersLocked"
            @update:model-value="setAnswer(currentQuestion.id, $event)"
          />

          <nav
            class="flex items-center justify-between gap-space-sm border-t border-outline-variant/30 pt-space-md"
            aria-label="Chuyển câu hỏi"
          >
            <BaseButton
              variant="soft"
              icon-left="arrow_back"
              :disabled="!hasPrevious"
              @click="goTo(currentIndex - 1)"
            >
              Câu trước
            </BaseButton>
            <BaseButton
              variant="primary"
              icon-right="arrow_forward"
              :disabled="!hasNext"
              @click="goTo(currentIndex + 1)"
            >
              Câu tiếp theo
            </BaseButton>
          </nav>
        </article>

        <aside
          class="flex flex-col gap-space-md rounded-xl bg-surface-container-lowest p-space-md shadow-sm xl:col-span-4"
        >
          <QuizQuestionNav
            :questions="questions"
            :answers="answers"
            :current-index="currentIndex"
            @select="goTo"
          />
          <BaseButton
            variant="dark"
            icon-left="publish"
            block
            :loading="submitting"
            :disabled="!canOpenConfirm"
            data-testid="quiz-open-submit"
            @click="openConfirm"
          >
            {{ submitting ? 'Đang nộp bài…' : 'Nộp bài & chấm điểm' }}
          </BaseButton>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            Câu trả lời chỉ được giữ tạm trên trang này: tải lại hoặc đóng trang sẽ làm mất câu trả
            lời. Bài nộp được lưu vào lịch sử làm bài của quiz.
          </p>
        </aside>
      </div>

      <BaseModal v-model:open="confirmOpen" title="Xác nhận nộp bài">
        <div class="flex flex-col gap-space-sm font-body-md text-body-md text-on-surface-variant">
          <p>
            Bạn đã trả lời
            <strong class="text-on-surface">{{ answeredCount }}/{{ quiz.questionCount }}</strong>
            câu.
          </p>
          <BaseAlert v-if="unansweredCount > 0" tone="warning">
            Còn {{ unansweredCount }} câu chưa trả lời. Câu chưa trả lời sẽ được tính là bỏ trống
            (không có điểm).
          </BaseAlert>
          <p>Sau khi nộp, bạn không thể sửa câu trả lời của lượt làm này.</p>
        </div>
        <template #footer>
          <BaseButton variant="secondary" @click="confirmOpen = false">Làm tiếp</BaseButton>
          <BaseButton
            variant="primary"
            icon-left="publish"
            :disabled="!canOpenConfirm || submitting"
            data-testid="quiz-confirm-submit"
            @click="confirmSubmit"
          >
            Xác nhận nộp bài
          </BaseButton>
        </template>
      </BaseModal>
    </template>

    <BaseModal v-model:open="leaveConfirmOpen" title="Rời khỏi bài làm?">
      <div class="flex flex-col gap-space-sm font-body-md text-body-md text-on-surface-variant">
        <p v-if="frozenPayload">
          Bài làm đã được xác nhận nộp nhưng chưa nhận được kết quả. Nếu rời trang, bạn sẽ không thể
          gửi lại lượt nộp này; bài có thể đã được hệ thống ghi nhận.
        </p>
        <p v-else>
          Bạn đã trả lời
          <strong class="text-on-surface">{{ answeredCount }}/{{ questions.length }}</strong> câu
          nhưng chưa nộp bài. Nếu rời trang, các câu trả lời này sẽ bị mất.
        </p>
      </div>
      <template #footer>
        <BaseButton variant="danger" icon-left="logout" @click="settleLeave(true)">
          Rời trang
        </BaseButton>
        <BaseButton variant="primary" @click="settleLeave(false)">Ở lại làm bài</BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
