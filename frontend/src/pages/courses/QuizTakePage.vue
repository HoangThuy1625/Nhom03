<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseModal from '@/components/base/BaseModal.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import ProgressBar from '@/components/base/ProgressBar.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import QuizQuestionCard from '@/components/features/student-quizzes/QuizQuestionCard.vue'
import QuizQuestionNav from '@/components/features/student-quizzes/QuizQuestionNav.vue'
import QuizResultView from '@/components/features/student-quizzes/QuizResultView.vue'
import { pickCourseSource } from '@/config/studentCourses'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { useAuthStore } from '@/stores/auth'
import {
  buildSubmissionPayload,
  elapsedSeconds,
  getQuizAttempt,
  submitQuizAttempt,
} from '@/services/studentQuizService'
import { createUuidV4, SecureRandomUnavailableError } from '@/utils/uuid'

/**
 * Làm và nộp quiz của khóa học (P0.3-1). Bố cục theo Stitch "Luyện tập Quiz AI" (đã lược bỏ đồng hồ, gợi ý/phân tích
 * AI và trích dẫn tài liệu – không có dữ liệu backend).
 *
 * Luồng: tải đề (GET) → làm bài → "Nộp bài" mở hộp xác nhận → xác nhận thì ĐÓNG BĂNG payload (mã lượt nộp UUID mới,
 * thời gian làm, đủ mọi câu – câu bỏ trống là null) và gửi POST một lần → 201/200 hiển thị kết quả ngay trên trang.
 * Lỗi có thể gửi lại (mất kết nối/timeout, 429, 5xx, 503 submission_busy, phản hồi 2xx sai cấu trúc) → GIỮ NGUYÊN
 * payload và mã lượt nộp; sinh viên tự bấm "Gửi lại" (không tự động thử lại). Server idempotent theo mã lượt nộp nên
 * gửi lại không tạo bài trùng. Từ khi đóng băng, câu trả lời bị khóa.
 *
 * Toàn bộ state nằm trong ref của trang – không Pinia, không localStorage/sessionStorage/IndexedDB; tải lại trang sẽ
 * mất câu trả lời và mã lượt nộp. Khi đang làm dở: cảnh báo beforeunload (tải lại/đóng tab) và hộp xác nhận khi điều
 * hướng trong ứng dụng – trừ điều hướng bắt buộc (phiên đã bị xóa: 401/419, đăng xuất; hoặc đích login/forbidden).
 */
const props = defineProps({
  id: { type: String, required: true },
  quizId: { type: String, required: true },
})

const route = useRoute()
const router = useRouter()

const attempt = ref(null)
const status = ref('loading') // loading | ready | error
const notFound = ref(false)
const errorMessage = ref('')
/** { [questionId]: 'A'|'B'|'C'|'D'|null } – mọi câu có khóa, null = chưa trả lời */
const answers = ref({})
const currentIndex = ref(0)
let startedAt = 0
let requestId = 0

// ---- Nộp bài ----
const confirmOpen = ref(false)
/** Payload đã đóng băng (kèm mã lượt nộp) – null cho tới khi xác nhận nộp; gửi lại dùng nguyên object này */
const frozenPayload = ref(null)
const submitting = ref(false)
/** { kind, title, message, retryable, notFound } | null */
const submitError = ref(null)
/** { result, created } sau khi server trả 201/200 */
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

async function load() {
  const current = ++requestId
  submitRequestId++ // phản hồi nộp bài của lượt trước (nếu còn) không được cập nhật trang
  status.value = 'loading'
  attempt.value = null
  resetAttemptState()
  notFound.value = false
  errorMessage.value = ''
  try {
    const result = await getQuizAttempt(props.id, props.quizId)
    if (current !== requestId) return
    attempt.value = result
    answers.value = Object.fromEntries(result.questions.map((question) => [question.id, null]))
    startedAt = Date.now()
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    const apiError = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy quiz hoặc bạn không có quyền làm quiz này.',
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
  () => [props.id, props.quizId],
  () => {
    load()
    window.scrollTo({ top: 0 })
  },
  { immediate: true },
)

const courseSource = computed(() => pickCourseSource(route.query.from))
const backRoute = computed(() => ({
  name: 'course-detail',
  params: { id: props.id },
  query: { tab: 'quizzes', ...(courseSource.value ? { from: courseSource.value } : {}) },
}))

const questions = computed(() => attempt.value?.questions ?? [])
const currentQuestion = computed(() => questions.value[currentIndex.value] ?? null)
const answeredCount = computed(
  () => questions.value.filter((question) => answers.value[question.id] != null).length,
)
const unansweredCount = computed(() => questions.value.length - answeredCount.value)
const progressPercent = computed(() =>
  questions.value.length ? (answeredCount.value / questions.value.length) * 100 : 0,
)
const hasPrevious = computed(() => currentIndex.value > 0)
const hasNext = computed(() => currentIndex.value < questions.value.length - 1)
/** Câu trả lời bị khóa từ khi đóng băng payload (đang gửi, chờ gửi lại, hoặc đã có kết quả) */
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

/** Phân loại lỗi nộp bài → thông báo + có được gửi lại cùng payload hay không */
function describeSubmitError(error) {
  const apiError = normalizeCourseApiError(error, {
    notFoundMessage: 'Quiz không còn khả dụng hoặc bạn không còn quyền làm quiz này.',
  })
  const noResponse = apiError.kind === 'network'
  if (noResponse) {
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
        'Máy chủ đã phản hồi nhưng dữ liệu kết quả không đúng định dạng. Bài làm có thể đã được ghi nhận – bấm "Gửi lại" để nhận lại kết quả của chính bài làm này.',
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
        message: `${apiError.code === 'submission_token_conflict' ? apiError.message : 'Bài nộp xung đột với dữ liệu trên máy chủ.'} Bài làm này không được gửi lại tự động. Hãy tải lại đề để bắt đầu một lượt làm mới.`,
        retryable: false,
      }
    case 422:
      return {
        kind: 'validation',
        title: 'Bài nộp không hợp lệ',
        message: `${apiError.message} Đề quiz có thể vừa thay đổi – hãy tải lại đề để làm lượt mới.`,
        retryable: false,
      }
    case 404:
      return {
        kind: 'not_found',
        title: 'Quiz không còn khả dụng',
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

/** Gửi payload ĐÃ ĐÓNG BĂNG; một request tại một thời điểm, không tự thử lại */
async function sendFrozenPayload() {
  if (submitting.value || submission.value || frozenPayload.value === null) return
  const current = ++submitRequestId
  const payload = frozenPayload.value
  submitting.value = true
  submitError.value = null
  try {
    const outcome = await submitQuizAttempt(props.id, props.quizId, payload)
    if (current !== submitRequestId) return
    submission.value = outcome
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

/** Xác nhận nộp: tạo mã lượt nộp + đóng băng payload đúng MỘT lần, rồi gửi */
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
  sendFrozenPayload()
}

// ---- Đang làm dở: đã trả lời ít nhất một câu hoặc đã đóng băng payload, và chưa có kết quả ----
const hasUnsavedWork = computed(
  () =>
    status.value === 'ready' &&
    !submission.value &&
    (answeredCount.value > 0 || frozenPayload.value !== null),
)

// Cảnh báo rời trang khi tải lại / đóng tab
function onBeforeUnload(event) {
  if (!hasUnsavedWork.value) return
  event.preventDefault()
  event.returnValue = '' // trình duyệt cũ cần returnValue để hiện hộp xác nhận
}

watch(
  hasUnsavedWork,
  (warn) => {
    if (warn) window.addEventListener('beforeunload', onBeforeUnload)
    else window.removeEventListener('beforeunload', onBeforeUnload)
  },
  { immediate: true },
)

// Xác nhận khi điều hướng trong ứng dụng (menu, nút quay lại, nút Back của trình duyệt, đổi sang quiz khác)
const authStore = useAuthStore()
/** Đích của điều hướng bắt buộc: interceptor 401/419 → login, thiếu quyền → forbidden */
const FORCED_DESTINATIONS = Object.freeze(['login', 'forbidden'])
const leaveConfirmOpen = ref(false)
let resolveLeave = null

/** Trả lời cho lần hỏi đang chờ (nếu có) và đóng hộp thoại */
function settleLeave(allow) {
  const resolve = resolveLeave
  resolveLeave = null
  leaveConfirmOpen.value = false
  resolve?.(allow)
}

/**
 * true = cho đi ngay; Promise<boolean> = hỏi sinh viên. Điều hướng bắt buộc luôn được cho đi: phiên đã bị xóa
 * (interceptor 401/419 xóa phiên TRƯỚC khi chuyển tới login; đăng xuất cũng vậy) hoặc đích là login/forbidden.
 */
function confirmLeave(to) {
  settleLeave(false) // lần hỏi trước (nếu còn) bị thay bằng điều hướng mới
  if (!hasUnsavedWork.value) return true
  if (!authStore.isAuthenticated || FORCED_DESTINATIONS.includes(to.name)) return true
  return new Promise((resolve) => {
    resolveLeave = resolve
    leaveConfirmOpen.value = true
  })
}

// Đóng hộp thoại bằng Escape / nút X / bấm nền = ở lại
watch(leaveConfirmOpen, (open) => {
  if (!open && resolveLeave) settleLeave(false)
})

onBeforeRouteLeave((to) => confirmLeave(to))
// Cùng component nhưng đổi khóa học/quiz → load() sẽ xóa bài đang làm, nên cũng phải hỏi
onBeforeRouteUpdate((to, from) =>
  to.params.id === from.params.id && to.params.quizId === from.params.quizId
    ? true
    : confirmLeave(to),
)

onBeforeUnmount(() => {
  requestId++
  submitRequestId++
  settleLeave(false)
  window.removeEventListener('beforeunload', onBeforeUnload)
})
</script>

<template>
  <div class="mx-auto flex w-full max-w-6xl flex-col gap-space-lg">
    <BaseButton variant="ghost" size="sm" icon-left="arrow_back" class="self-start" :to="backRoute">
      Về danh sách quiz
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
      description="Quiz không tồn tại, không còn khả dụng hoặc bạn không có quyền làm quiz này."
    >
      <BaseButton variant="secondary" icon-left="arrow_back" :to="backRoute">
        Về danh sách quiz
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
      v-else-if="attempt && submission"
      :result="submission.result"
      :quiz-title="attempt.title"
      :created="submission.created"
      :back-route="backRoute"
    />

    <template v-else-if="attempt && currentQuestion">
      <header
        class="flex flex-col gap-space-md rounded-xl bg-surface-container-lowest p-space-md shadow-sm md:p-space-lg lg:flex-row lg:items-center lg:justify-between"
      >
        <div class="flex min-w-0 flex-col gap-space-xs">
          <div class="flex flex-wrap items-center gap-space-xs">
            <StatusChip tone="info" icon="quiz">{{ attempt.questionCount }} câu hỏi</StatusChip>
            <StatusChip v-if="attempt.isRequired" tone="info" icon="star">Bắt buộc</StatusChip>
            <StatusChip v-else tone="neutral">Không bắt buộc</StatusChip>
          </div>
          <h1 class="font-headline-lg text-headline-lg break-words text-on-surface">
            {{ attempt.title }}
          </h1>
        </div>
        <div class="shrink-0 rounded-xl bg-surface-container-low p-space-md lg:w-64">
          <ProgressBar
            :value="progressPercent"
            size="sm"
            :label="`Đã trả lời ${answeredCount}/${attempt.questionCount} câu`"
          />
        </div>
      </header>

      <!-- Trạng thái nộp bài: đang gửi / lỗi (có thể gửi lại hoặc không) -->
      <BaseAlert v-if="submitting" tone="info" title="Đang nộp bài">
        Vui lòng không đóng hoặc tải lại trang cho tới khi có kết quả.
      </BaseAlert>
      <BaseAlert
        v-else-if="submitError"
        :tone="submitError.retryable ? 'warning' : 'error'"
        :title="submitError.title"
      >
        {{ submitError.message }}
        <div class="mt-space-sm flex flex-wrap gap-space-sm">
          <BaseButton
            v-if="submitError.retryable"
            variant="primary"
            size="sm"
            icon-left="send"
            :disabled="!canRetry"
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
            Về danh sách quiz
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
            :total="attempt.questionCount"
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
            variant="primary"
            icon-left="publish"
            block
            :loading="submitting"
            :disabled="!canOpenConfirm"
            @click="openConfirm"
          >
            {{ submitting ? 'Đang nộp bài…' : 'Nộp bài' }}
          </BaseButton>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            Câu trả lời chỉ được giữ tạm trên trang này: tải lại hoặc đóng trang sẽ làm mất câu trả
            lời và mã lượt nộp. Nếu mất kết nối ngay sau khi nộp, bài có thể đã được ghi nhận – hãy
            kiểm tra lịch sử làm bài (khi tính năng này có) trước khi làm lại.
          </p>
        </aside>
      </div>

      <BaseModal v-model:open="confirmOpen" title="Xác nhận nộp bài">
        <div class="flex flex-col gap-space-sm font-body-md text-body-md text-on-surface-variant">
          <p>
            Bạn đã trả lời
            <strong class="text-on-surface">{{ answeredCount }}/{{ attempt.questionCount }}</strong>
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
