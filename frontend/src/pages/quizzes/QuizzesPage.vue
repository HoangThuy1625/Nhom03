<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseModal from '@/components/base/BaseModal.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import PersonalQuizCard from '@/components/features/personal-quizzes/PersonalQuizCard.vue'
import PersonalQuizForm from '@/components/features/personal-quizzes/PersonalQuizForm.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import {
  deletePersonalQuiz,
  listPersonalQuizSources,
  listPersonalQuizzes,
} from '@/services/personalQuizService'

/**
 * Luyện tập Quiz AI – quiz cá nhân (QUIZ-CÁ-NHÂN C3). Dữ liệu thật: /student/personal-quizzes. Sinh viên chọn tài liệu
 * nguồn (tài liệu cá nhân hoặc học liệu khóa học đã ghi danh) → AI ở backend soạn câu hỏi → làm bài ở trang riêng
 * (bố cục Stitch "Luyện tập Quiz AI"). Danh sách hiển thị thống kê bài làm của chính sinh viên; xóa là xóa mềm.
 */
const router = useRouter()

const quizzes = ref([])
const meta = ref({ maxQuizzes: null, dailyLimit: null, remainingGenerations: null })
const listStatus = ref('loading') // loading | ready | error
const listError = ref('')

const sources = ref([])
const sourcesStatus = ref('loading')

const notice = ref('')
const createdId = ref(null)
const deleting = ref(null)
const deleteOpen = ref(false)
const deleteBusy = ref(false)
const deleteError = ref('')

let alive = true

const limitReached = computed(
  () => meta.value.maxQuizzes !== null && quizzes.value.length >= meta.value.maxQuizzes,
)
const totalAttempts = computed(() =>
  quizzes.value.reduce((sum, quiz) => sum + quiz.stats.attempts, 0),
)

function serverMessage(error) {
  const apiError = normalizeCourseApiError(error)
  return apiError.status >= 500 && !apiError.code
    ? 'Máy chủ đang gặp sự cố. Vui lòng thử lại sau.'
    : apiError.message
}

async function loadList({ silent = false } = {}) {
  if (!silent) listStatus.value = 'loading'
  try {
    const result = await listPersonalQuizzes()
    if (!alive) return
    quizzes.value = result.items
    meta.value = {
      maxQuizzes: result.maxQuizzes,
      dailyLimit: result.dailyLimit,
      remainingGenerations: result.remainingGenerations,
    }
    listStatus.value = 'ready'
  } catch (error) {
    if (!alive) return
    if (silent && listStatus.value === 'ready') return
    listError.value = serverMessage(error) || 'Không tải được danh sách quiz.'
    listStatus.value = 'error'
  }
}

async function loadSources() {
  sourcesStatus.value = 'loading'
  try {
    const result = await listPersonalQuizSources()
    if (!alive) return
    sources.value = result
    sourcesStatus.value = 'ready'
  } catch {
    if (alive) sourcesStatus.value = 'error'
  }
}

function init() {
  return Promise.all([loadList(), loadSources()])
}

async function onGenerated(quiz) {
  quizzes.value = [quiz, ...quizzes.value.filter((item) => item.id !== quiz.id)]
  notice.value = `AI đã tạo quiz "${quiz.title}" với ${quiz.questionCount} câu hỏi.`
  createdId.value = quiz.id
  await loadList({ silent: true })
}

function startNew() {
  if (createdId.value)
    router.push({ name: 'personal-quiz', params: { quizId: String(createdId.value) } })
}

function askDelete(quiz) {
  deleting.value = quiz
  deleteError.value = ''
  deleteOpen.value = true
}

async function confirmDelete() {
  if (!deleting.value || deleteBusy.value) return
  deleteBusy.value = true
  deleteError.value = ''
  const id = deleting.value.id
  try {
    await deletePersonalQuiz(id)
  } catch (error) {
    if (normalizeCourseApiError(error).status !== 404) {
      deleteError.value = serverMessage(error)
      deleteBusy.value = false
      return
    }
  }
  quizzes.value = quizzes.value.filter((item) => item.id !== id)
  deleteOpen.value = false
  deleteBusy.value = false
  notice.value = ''
  createdId.value = null
  await loadList({ silent: true })
}

onMounted(init)
onBeforeUnmount(() => {
  alive = false
})
</script>

<template>
  <div class="mx-auto flex w-full max-w-[1600px] flex-col gap-space-xl" data-testid="quizzes-page">
    <header
      class="relative overflow-hidden rounded-xl bg-gradient-to-r from-primary via-primary-container to-primary p-space-lg text-on-primary shadow-xl md:p-space-xl"
    >
      <div
        class="pointer-events-none absolute -top-24 -right-20 size-96 rounded-full bg-secondary-container/20 blur-3xl"
        aria-hidden="true"
      />
      <div
        class="relative z-10 flex flex-col justify-between gap-space-lg lg:flex-row lg:items-center"
      >
        <div class="max-w-3xl space-y-space-xs">
          <div
            class="inline-flex items-center gap-space-xs rounded-full bg-white/10 px-space-sm py-1 font-label-md text-label-md text-secondary-fixed backdrop-blur-md"
          >
            <MaterialIcon name="psychology_alt" :size="16" class="text-secondary-fixed-dim" />
            Quiz do AI soạn từ chính tài liệu của bạn
          </div>
          <h1
            class="font-headline-xl-mobile text-headline-xl-mobile tracking-tight text-white md:font-headline-xl md:text-headline-xl"
          >
            Luyện tập Quiz AI
          </h1>
          <p class="font-body-md text-body-md text-primary-fixed-dim">
            Chọn tài liệu, để AI tạo bộ câu hỏi trắc nghiệm, làm bài và xem chấm điểm kèm giải thích
            ngay sau khi nộp.
          </p>
        </div>
        <div
          v-if="listStatus === 'ready' && quizzes.length"
          class="flex items-center gap-space-md self-start rounded-xl bg-white/10 p-space-md backdrop-blur-md lg:self-center"
          data-testid="quiz-hero-stats"
        >
          <div
            class="flex size-12 items-center justify-center rounded-lg bg-on-tertiary-container/20 text-on-tertiary-container"
          >
            <MaterialIcon name="quiz" :size="28" />
          </div>
          <div>
            <div
              class="font-label-sm text-label-sm tracking-wider text-secondary-fixed-dim uppercase"
            >
              Quiz của bạn
            </div>
            <div class="font-headline-md text-headline-md font-bold whitespace-nowrap text-white">
              {{ quizzes.length }} quiz · {{ totalAttempts }} lượt làm
            </div>
          </div>
        </div>
      </div>
    </header>

    <PersonalQuizForm
      :sources="sources"
      :sources-status="sourcesStatus"
      :remaining="meta.remainingGenerations"
      :daily-limit="meta.dailyLimit"
      :limit-reached="limitReached"
      @generated="onGenerated"
      @failed="loadList({ silent: true })"
      @retry-sources="loadSources"
    />

    <BaseAlert v-if="notice" tone="success">
      <div class="flex flex-wrap items-center justify-between gap-space-sm">
        <span data-testid="quiz-notice">{{ notice }}</span>
        <BaseButton
          v-if="createdId"
          variant="primary"
          size="sm"
          icon-left="play_arrow"
          data-testid="quiz-start-new"
          @click="startNew"
        >
          Làm ngay
        </BaseButton>
      </div>
    </BaseAlert>

    <section class="flex flex-col gap-space-md" aria-labelledby="quiz-list-heading">
      <div class="flex items-center justify-between gap-space-sm">
        <h2 id="quiz-list-heading" class="font-headline-md text-headline-md text-on-surface">
          Quiz của tôi
        </h2>
        <span
          v-if="listStatus === 'ready' && meta.maxQuizzes !== null"
          class="font-label-md text-label-md text-outline"
        >
          {{ quizzes.length }}/{{ meta.maxQuizzes }} quiz
        </span>
      </div>

      <div
        v-if="listStatus === 'loading'"
        class="flex flex-col gap-space-md"
        aria-busy="true"
        aria-label="Đang tải danh sách quiz"
      >
        <SkeletonBlock class="h-40 rounded-xl" />
        <SkeletonBlock class="h-40 rounded-xl" />
      </div>

      <BaseAlert
        v-else-if="listStatus === 'error'"
        tone="error"
        title="Không tải được danh sách quiz"
      >
        {{ listError }}
        <div class="mt-space-sm">
          <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="init()">
            Thử lại
          </BaseButton>
        </div>
      </BaseAlert>

      <div
        v-else-if="!quizzes.length"
        class="rounded-xl bg-surface-container-lowest shadow-sm"
        data-testid="quiz-empty"
      >
        <EmptyState
          icon="psychology_alt"
          title="Bạn chưa có quiz nào"
          description="Chọn tài liệu nguồn ở trên và bấm “Yêu cầu AI tạo quiz” để bắt đầu luyện tập."
        />
      </div>

      <ul v-else class="flex flex-col gap-space-md" data-testid="quiz-list">
        <PersonalQuizCard
          v-for="quiz in quizzes"
          :key="quiz.id"
          :quiz="quiz"
          :disabled="deleteBusy"
          @delete="askDelete"
        />
      </ul>
    </section>

    <BaseModal v-model:open="deleteOpen" title="Xóa quiz?">
      <p class="font-body-md text-body-md break-words text-on-surface-variant">
        Quiz "{{ deleting?.title }}" sẽ bị xóa khỏi danh sách. Các bài làm đã nộp vẫn được lưu trong
        thống kê học tập. Thao tác này không trả lại lượt tạo bằng AI.
      </p>
      <BaseAlert v-if="deleteError" tone="error" class="mt-space-md">{{ deleteError }}</BaseAlert>
      <template #footer>
        <BaseButton variant="secondary" :disabled="deleteBusy" @click="deleteOpen = false">
          Giữ lại
        </BaseButton>
        <BaseButton
          variant="danger"
          icon-left="delete"
          :loading="deleteBusy"
          data-testid="quiz-delete-confirm"
          @click="confirmDelete"
        >
          Xóa quiz
        </BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
