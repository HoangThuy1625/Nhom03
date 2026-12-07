<script setup>
import { ref, watch } from 'vue'
import { useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import QuizResultView from '@/components/features/student-quizzes/QuizResultView.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { getPersonalQuiz, getPersonalQuizSubmission } from '@/services/personalQuizService'

/**
 * Xem lại một bài làm quiz cá nhân (QUIZ-CÁ-NHÂN C3): điểm, đáp án đã chọn, đáp án đúng và giải thích – dữ liệu do
 * server chấm và lưu (GET /student/personal-quizzes/{quiz}/submissions/{submission}). Chỉ người tạo quiz truy cập được.
 */
const props = defineProps({
  quizId: { type: String, required: true },
  submissionId: { type: String, required: true },
})

const router = useRouter()
const backRoute = { name: 'quizzes' }
const PRACTICE_NOTE =
  'Quiz cá nhân là lượt luyện tập: kết quả không ảnh hưởng tiến độ, điểm hay chứng chỉ khóa học.'

const status = ref('loading') // loading | ready | error
const notFound = ref(false)
const errorMessage = ref('')
const result = ref(null)
const quizTitle = ref('')
let requestId = 0

async function load() {
  const current = ++requestId
  status.value = 'loading'
  notFound.value = false
  errorMessage.value = ''
  result.value = null
  quizTitle.value = ''
  // Tải song song; tiêu đề quiz chỉ để hiển thị nên lỗi ở đó không chặn việc xem lại bài làm.
  const [submissionOutcome, quizOutcome] = await Promise.allSettled([
    getPersonalQuizSubmission(props.quizId, props.submissionId),
    getPersonalQuiz(props.quizId),
  ])
  if (current !== requestId) return
  if (submissionOutcome.status === 'rejected') {
    const apiError = normalizeCourseApiError(submissionOutcome.reason, {
      notFoundMessage: 'Không tìm thấy bài làm hoặc quiz đã bị xóa.',
    })
    if (apiError.kind === 'forbidden') {
      router.replace({ name: 'forbidden' })
      return
    }
    notFound.value = apiError.isNotFound
    errorMessage.value = apiError.message
    status.value = 'error'
    return
  }
  if (quizOutcome.status === 'fulfilled') quizTitle.value = quizOutcome.value.title
  result.value = submissionOutcome.value
  status.value = 'ready'
}

watch(
  () => [props.quizId, props.submissionId],
  () => {
    load()
    window.scrollTo({ top: 0 })
  },
  { immediate: true },
)
</script>

<template>
  <div
    class="mx-auto flex w-full max-w-6xl flex-col gap-space-lg"
    data-testid="personal-quiz-review"
  >
    <div v-if="status === 'loading'" class="flex flex-col gap-space-md" aria-busy="true">
      <SkeletonBlock class="h-40 w-full rounded-xl" />
      <SkeletonBlock class="h-64 w-full rounded-xl" />
    </div>

    <EmptyState
      v-else-if="status === 'error' && notFound"
      icon="search_off"
      title="Không tìm thấy bài làm"
      description="Bài làm không tồn tại, quiz đã bị xóa hoặc không phải quiz của bạn."
    >
      <BaseButton variant="secondary" icon-left="arrow_back" :to="backRoute">
        Về Luyện tập Quiz AI
      </BaseButton>
    </EmptyState>

    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được bài làm">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load">
          Thử tải lại
        </BaseButton>
      </div>
    </BaseAlert>

    <QuizResultView
      v-else-if="result"
      :result="result"
      :quiz-title="quizTitle || `Bài làm #${submissionId}`"
      :back-route="backRoute"
      back-label="Về Luyện tập Quiz AI"
      :practice-note="PRACTICE_NOTE"
    >
      <template #actions>
        <BaseButton
          variant="primary"
          icon-left="replay"
          :to="{ name: 'personal-quiz', params: { quizId } }"
          data-testid="quiz-retake"
        >
          Làm lại quiz này
        </BaseButton>
      </template>
    </QuizResultView>
  </div>
</template>
