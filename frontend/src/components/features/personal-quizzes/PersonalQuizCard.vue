<script setup>
import { computed, ref } from 'vue'

import BaseButton from '@/components/base/BaseButton.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { listPersonalQuizSubmissions } from '@/services/personalQuizService'
import { formatDateTime } from '@/utils/format'
import { formatDuration, formatScore } from './personalQuizFormat'

/**
 * Một quiz cá nhân: nguồn, số câu, thống kê bài làm của chính sinh viên; "Lịch sử" tải danh sách bài làm khi mở
 * (GET …/submissions) và dẫn tới trang xem lại từng bài.
 */
const props = defineProps({
  /** toPersonalQuiz() */
  quiz: { type: Object, required: true },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['delete'])

const historyOpen = ref(false)
const historyStatus = ref('idle') // idle | loading | ready | error
const history = ref([])
const historyError = ref('')

const hasAttempts = computed(() => props.quiz.stats.attempts > 0)

async function loadHistory() {
  historyStatus.value = 'loading'
  try {
    history.value = await listPersonalQuizSubmissions(props.quiz.id)
    historyStatus.value = 'ready'
  } catch (error) {
    historyError.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Quiz không còn tồn tại.',
    }).message
    historyStatus.value = 'error'
  }
}

function toggleHistory() {
  historyOpen.value = !historyOpen.value
  if (historyOpen.value && historyStatus.value !== 'ready') loadHistory()
}
</script>

<template>
  <li
    class="flex flex-col gap-space-md rounded-xl bg-surface-container-lowest p-space-md shadow-sm md:p-space-lg"
    :data-quiz-id="quiz.id"
  >
    <div class="flex flex-col gap-space-sm md:flex-row md:items-start md:justify-between">
      <div class="flex min-w-0 flex-col gap-space-xs">
        <div class="flex flex-wrap items-center gap-space-xs">
          <StatusChip tone="info" icon="quiz">{{ quiz.questionCount }} câu hỏi</StatusChip>
          <StatusChip v-if="hasAttempts" tone="success" icon="task_alt">
            Đã làm {{ quiz.stats.attempts }} lần
          </StatusChip>
          <StatusChip v-else tone="neutral" icon="hourglass_empty">Chưa làm</StatusChip>
        </div>
        <h3
          class="font-headline-sm text-headline-sm break-words text-on-surface"
          data-testid="quiz-title"
        >
          {{ quiz.title }}
        </h3>
        <p
          class="flex items-center gap-1 font-body-sm text-body-sm break-words text-on-surface-variant"
        >
          <MaterialIcon name="description" :size="16" class="shrink-0 text-outline" />
          <span>
            Nguồn: {{ quiz.source.title || 'Tài liệu' }}
            <span v-if="!quiz.source.available">(tài liệu đã bị xóa)</span>
          </span>
        </p>
        <p v-if="quiz.createdAt" class="font-label-sm text-label-sm text-outline">
          Tạo lúc {{ formatDateTime(quiz.createdAt) }}
        </p>
      </div>

      <dl
        v-if="hasAttempts"
        class="grid shrink-0 grid-cols-2 gap-space-sm font-body-sm text-body-sm md:w-64"
        data-testid="quiz-stats"
      >
        <div class="rounded-lg bg-surface-container-low p-space-sm">
          <dt class="font-label-sm text-label-sm text-outline">Cao nhất</dt>
          <dd class="font-headline-sm text-headline-sm text-on-surface">
            {{ formatScore(quiz.stats.bestScore) }}
          </dd>
        </div>
        <div class="rounded-lg bg-surface-container-low p-space-sm">
          <dt class="font-label-sm text-label-sm text-outline">Lần gần nhất</dt>
          <dd class="font-headline-sm text-headline-sm text-on-surface">
            {{ formatScore(quiz.stats.lastScore) }}
          </dd>
        </div>
      </dl>
    </div>

    <div class="flex flex-wrap items-center gap-space-sm">
      <BaseButton
        variant="primary"
        icon-left="play_arrow"
        :to="{ name: 'personal-quiz', params: { quizId: String(quiz.id) } }"
        :disabled="disabled"
        data-testid="quiz-start"
      >
        {{ hasAttempts ? 'Làm lại' : 'Làm bài' }}
      </BaseButton>
      <BaseButton
        v-if="hasAttempts"
        variant="soft"
        :icon-left="historyOpen ? 'expand_less' : 'history'"
        :aria-expanded="historyOpen ? 'true' : 'false'"
        :disabled="disabled"
        data-testid="quiz-history-toggle"
        @click="toggleHistory"
      >
        {{ historyOpen ? 'Ẩn lịch sử' : 'Lịch sử làm bài' }}
      </BaseButton>
      <BaseButton
        variant="ghost"
        icon-left="delete"
        class="ml-auto text-error"
        :disabled="disabled"
        :aria-label="`Xóa quiz ${quiz.title}`"
        data-testid="quiz-delete"
        @click="emit('delete', quiz)"
      >
        Xóa
      </BaseButton>
    </div>

    <div
      v-if="historyOpen"
      class="border-t border-outline-variant/30 pt-space-md"
      data-testid="quiz-history"
    >
      <div v-if="historyStatus === 'loading'" class="flex flex-col gap-space-xs" aria-busy="true">
        <SkeletonBlock class="h-10 rounded-lg" />
        <SkeletonBlock class="h-10 rounded-lg" />
      </div>
      <p v-else-if="historyStatus === 'error'" class="font-body-sm text-body-sm text-error">
        {{ historyError }}
        <button type="button" class="ml-1 font-semibold underline" @click="loadHistory">
          Thử lại
        </button>
      </p>
      <p v-else-if="!history.length" class="font-body-sm text-body-sm text-on-surface-variant">
        Chưa có bài làm nào.
      </p>
      <ol v-else class="flex flex-col gap-space-xs">
        <li
          v-for="(item, index) in history"
          :key="item.id"
          class="flex flex-wrap items-center gap-x-space-md gap-y-1 rounded-lg bg-surface-container-low px-space-sm py-space-xs font-body-sm text-body-sm"
          :data-submission-id="item.id"
        >
          <span class="font-label-md text-label-md text-outline"
            >#{{ history.length - index }}</span
          >
          <span class="font-label-lg text-label-lg font-bold text-on-surface">
            {{ formatScore(item.score) }} điểm
          </span>
          <span class="text-on-surface-variant">
            {{ item.correctCount }}/{{ item.questionCount }} câu đúng ·
            {{ formatDuration(item.timeSpentSeconds) }}
          </span>
          <span class="text-outline">{{ formatDateTime(item.submittedAt) }}</span>
          <RouterLink
            :to="{
              name: 'personal-quiz-review',
              params: { quizId: String(quiz.id), submissionId: String(item.id) },
            }"
            class="ml-auto font-label-md text-label-md font-semibold text-secondary hover:underline"
          >
            Xem lại
          </RouterLink>
        </li>
      </ol>
    </div>
  </li>
</template>
