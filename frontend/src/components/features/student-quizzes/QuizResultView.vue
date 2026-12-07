<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import ProgressRing from '@/components/base/ProgressRing.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import CertificateStatusNotice from '@/components/features/certificates/CertificateStatusNotice.vue'
import { getStudentCourse } from '@/services/studentCourseService'
import { formatDateTime } from '@/utils/format'

/**
 * Kết quả bài nộp (P0.3-1) – dựng HOÀN TOÀN từ phản hồi POST (snapshot đã lưu ở server): điểm, số câu đúng, thời gian
 * làm, thời điểm nộp, loại lượt làm và từng câu với lựa chọn, đáp án đúng, giải thích. Đáp án đúng/giải thích chỉ có ở
 * đây – đề bài (GET) không chứa chúng.
 *
 * P0.3-3C: phản hồi nộp bài không chứa trạng thái khóa học; với bài official, đọc lại khóa học (GET, chỉ đọc) để biết
 * backend đã chuyển enrollment sang completed và cấp chứng chỉ hay chưa. Lỗi → chỉ không hiển thị thông báo (kết quả
 * bài làm không bị ảnh hưởng).
 */
const props = defineProps({
  /** toQuizSubmissionResult() */
  result: { type: Object, required: true },
  quizTitle: { type: String, required: true },
  /** false = server trả 200 (bài nộp đã được ghi nhận trước đó, cùng mã lượt nộp) */
  created: { type: Boolean, default: true },
  backRoute: { type: Object, required: true },
  backLabel: { type: String, default: 'Về danh sách quiz' },
  /** Ghi chú cho lượt luyện tập; null → câu mặc định của quiz khóa học (đã hoàn thành khóa học) */
  practiceNote: { type: String, default: null },
})

const ATTEMPT_TYPE_LABELS = {
  official: { label: 'Chính thức', tone: 'info', icon: 'verified' },
  practice: { label: 'Luyện tập', tone: 'neutral', icon: 'replay' },
}

const attemptType = computed(
  () => ATTEMPT_TYPE_LABELS[props.result.attemptType] ?? ATTEMPT_TYPE_LABELS.official,
)

/** Enrollment sau khi nộp (completed + chứng chỉ) – null khi chưa tải / không tải được */
const enrollmentAfterSubmit = ref(null)
let active = true

onMounted(async () => {
  if (props.result.attemptType !== 'official') return
  try {
    const course = await getStudentCourse(props.result.courseId)
    if (active) enrollmentAfterSubmit.value = course.enrollment ?? null
  } catch {
    // Không hiển thị thông báo chứng chỉ; kết quả bài làm vẫn đầy đủ
  }
})
onBeforeUnmount(() => {
  active = false
})
const scoreLabel = computed(() =>
  props.result.score.toLocaleString('vi-VN', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
  }),
)
const skippedCount = computed(
  () => props.result.answers.filter((answer) => answer.selectedAnswer === null).length,
)
const wrongCount = computed(
  () => props.result.questionCount - props.result.correctCount - skippedCount.value,
)

function formatDuration(totalSeconds) {
  const hours = Math.floor(totalSeconds / 3600)
  const minutes = Math.floor((totalSeconds % 3600) / 60)
  const seconds = totalSeconds % 60
  const parts = []
  if (hours) parts.push(`${hours} giờ`)
  if (minutes) parts.push(`${minutes} phút`)
  if (seconds || parts.length === 0) parts.push(`${seconds} giây`)
  return parts.join(' ')
}

/** Trạng thái một câu: đúng / sai / bỏ trống */
function answerState(answer) {
  if (answer.selectedAnswer === null) {
    return { label: 'Bỏ trống', tone: 'warning', icon: 'remove_circle_outline' }
  }
  return answer.isCorrect
    ? { label: 'Đúng', tone: 'success', icon: 'check_circle' }
    : { label: 'Sai', tone: 'danger', icon: 'cancel' }
}

/** Ô lựa chọn: đáp án đúng (xanh), lựa chọn sai của sinh viên (đỏ), còn lại trung tính */
function choiceState(answer, choice) {
  const isCorrect = choice.key === answer.correctAnswer
  const isSelected = choice.key === answer.selectedAnswer
  if (isCorrect) {
    return {
      box: 'bg-status-success-container ring-1 ring-status-success/40',
      badge: 'bg-status-success text-white',
      notes: isSelected ? ['Bạn chọn', 'Đáp án đúng'] : ['Đáp án đúng'],
      noteClass: 'text-status-success',
    }
  }
  if (isSelected) {
    return {
      box: 'bg-error-container ring-1 ring-error/40',
      badge: 'bg-error text-on-error',
      notes: ['Bạn chọn'],
      noteClass: 'text-on-error-container',
    }
  }
  return {
    box: 'bg-surface-container-low',
    badge: 'bg-surface-container-lowest text-on-surface-variant',
    notes: [],
    noteClass: '',
  }
}
</script>

<template>
  <div class="flex flex-col gap-space-lg">
    <section
      class="flex flex-col gap-space-md rounded-xl bg-surface-container-lowest p-space-md shadow-sm md:p-space-lg"
      aria-labelledby="quiz-result-heading"
    >
      <div class="flex flex-wrap items-center gap-space-xs">
        <StatusChip tone="success" icon="task_alt">Đã nộp bài</StatusChip>
        <StatusChip :tone="attemptType.tone" :icon="attemptType.icon">
          {{ attemptType.label }}
        </StatusChip>
      </div>
      <h1
        id="quiz-result-heading"
        class="font-headline-lg text-headline-lg break-words text-on-surface"
      >
        Kết quả: {{ quizTitle }}
      </h1>

      <BaseAlert v-if="!created" tone="info">
        Bài làm này đã được hệ thống ghi nhận trước đó (cùng một lượt nộp); kết quả bên dưới là của
        lượt nộp đó, không có bài nộp trùng.
      </BaseAlert>
      <BaseAlert v-if="result.attemptType === 'practice'" tone="info">
        <template v-if="practiceNote">{{ practiceNote }}</template>
        <template v-else>
          Đây là lượt luyện tập vì bạn đã hoàn thành khóa học. Kết quả luyện tập không thay đổi kết
          quả hay chứng chỉ đã có.
        </template>
      </BaseAlert>
      <CertificateStatusNotice v-else :enrollment="enrollmentAfterSubmit" />

      <div class="flex flex-col gap-space-md sm:flex-row sm:items-center">
        <ProgressRing
          :value="result.score"
          :size="112"
          :stroke-width="10"
          :label="`Điểm ${scoreLabel} trên 100`"
        >
          <span class="font-headline-md text-headline-md font-bold text-on-surface">
            {{ scoreLabel }}
          </span>
          <span class="font-label-sm text-label-sm text-on-surface-variant">/ 100 điểm</span>
        </ProgressRing>
        <dl class="grid flex-1 grid-cols-2 gap-space-sm font-body-md text-body-md lg:grid-cols-4">
          <div class="rounded-lg bg-surface-container-low p-space-sm">
            <dt class="font-label-sm text-label-sm text-outline">Số câu đúng</dt>
            <dd class="font-headline-sm text-headline-sm text-on-surface">
              {{ result.correctCount }}/{{ result.questionCount }}
            </dd>
          </div>
          <div class="rounded-lg bg-surface-container-low p-space-sm">
            <dt class="font-label-sm text-label-sm text-outline">Sai / Bỏ trống</dt>
            <dd class="font-headline-sm text-headline-sm text-on-surface">
              {{ wrongCount }} / {{ skippedCount }}
            </dd>
          </div>
          <div class="rounded-lg bg-surface-container-low p-space-sm">
            <dt class="font-label-sm text-label-sm text-outline">Thời gian làm bài</dt>
            <dd class="font-label-lg text-label-lg text-on-surface">
              {{ formatDuration(result.timeSpentSeconds) }}
            </dd>
          </div>
          <div class="rounded-lg bg-surface-container-low p-space-sm">
            <dt class="font-label-sm text-label-sm text-outline">Thời điểm nộp</dt>
            <dd class="font-label-lg text-label-lg text-on-surface">
              {{ formatDateTime(result.submittedAt) }}
            </dd>
          </div>
        </dl>
      </div>

      <div class="flex flex-wrap gap-space-sm">
        <BaseButton variant="secondary" icon-left="arrow_back" :to="backRoute">
          {{ backLabel }}
        </BaseButton>
        <slot name="actions" />
      </div>
    </section>

    <section class="flex flex-col gap-space-md" aria-labelledby="quiz-review-heading">
      <h2 id="quiz-review-heading" class="font-headline-sm text-headline-sm text-on-surface">
        Xem lại từng câu
      </h2>
      <ol class="flex flex-col gap-space-md">
        <li
          v-for="answer in result.answers"
          :key="answer.questionId"
          class="flex flex-col gap-space-md rounded-xl bg-surface-container-lowest p-space-md shadow-sm md:p-space-lg"
          :data-answer-state="answerState(answer).label"
        >
          <div class="flex flex-wrap items-center justify-between gap-space-sm">
            <span class="font-label-md text-label-md text-on-surface-variant">
              Câu {{ answer.position }} / {{ result.questionCount }}
            </span>
            <StatusChip :tone="answerState(answer).tone" :icon="answerState(answer).icon">
              {{ answerState(answer).label }}
            </StatusChip>
          </div>
          <h3
            class="font-label-lg text-label-lg leading-relaxed break-words whitespace-pre-line text-on-surface"
          >
            {{ answer.content }}
          </h3>
          <ul class="flex flex-col gap-space-xs">
            <li
              v-for="choice in answer.choices"
              :key="choice.key"
              class="flex items-start gap-space-sm rounded-lg p-space-sm"
              :class="choiceState(answer, choice).box"
            >
              <span
                class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg font-label-lg text-label-lg font-bold shadow-sm"
                :class="choiceState(answer, choice).badge"
                aria-hidden="true"
              >
                {{ choice.key }}
              </span>
              <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                <span
                  class="font-body-md text-body-md break-words whitespace-pre-line text-on-surface"
                >
                  <span class="sr-only">Lựa chọn {{ choice.key }}: </span>{{ choice.text }}
                </span>
                <span
                  v-if="choiceState(answer, choice).notes.length"
                  class="font-label-sm text-label-sm font-semibold"
                  :class="choiceState(answer, choice).noteClass"
                >
                  {{ choiceState(answer, choice).notes.join(' · ') }}
                </span>
              </span>
            </li>
          </ul>
          <p
            v-if="answer.selectedAnswer === null"
            class="font-body-sm text-body-sm text-on-surface-variant"
          >
            Bạn chưa chọn đáp án cho câu này.
          </p>
          <div class="flex items-start gap-space-sm rounded-lg bg-surface-container-low p-space-sm">
            <MaterialIcon name="lightbulb" :size="20" class="mt-px text-secondary" />
            <div class="flex min-w-0 flex-col gap-0.5">
              <span class="font-label-md text-label-md font-semibold text-on-surface">
                Giải thích
              </span>
              <p
                class="font-body-sm text-body-sm break-words whitespace-pre-line text-on-surface-variant"
              >
                {{ answer.explanation }}
              </p>
            </div>
          </div>
        </li>
      </ol>
    </section>

    <BaseButton variant="secondary" icon-left="arrow_back" class="self-start" :to="backRoute">
      Về danh sách quiz
    </BaseButton>
  </div>
</template>
