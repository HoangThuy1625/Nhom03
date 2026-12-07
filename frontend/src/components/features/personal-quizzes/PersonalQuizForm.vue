<script setup>
import { computed, ref, useId, watch } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseSelect from '@/components/base/BaseSelect.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import {
  PERSONAL_QUIZ_FIELD_MAP,
  PERSONAL_QUIZ_LIMITS,
  generatePersonalQuiz,
} from '@/services/personalQuizService'

/**
 * Tạo quiz cá nhân bằng AI (POST /student/personal-quizzes – backend gọi AI một lần). Nguồn là tài liệu cá nhân đã
 * trích xuất hoặc học liệu văn bản của khóa học đã ghi danh (danh sách do backend lọc sẵn: /sources).
 */
const props = defineProps({
  /** [{ documentId, title, kind: 'personal'|'course', course: { id, title }|null }] */
  sources: { type: Array, default: () => [] },
  sourcesStatus: { type: String, default: 'ready' }, // loading | ready | error
  remaining: { type: Number, default: null },
  dailyLimit: { type: Number, default: null },
  limitReached: { type: Boolean, default: false },
})

const emit = defineEmits(['generated', 'failed', 'retry-sources'])

const sourceKey = ref('')
const questionCount = ref(PERSONAL_QUIZ_LIMITS.defaultQuestions)
const errors = ref({})
const message = ref('')
const generating = ref(false)
const countId = useId()

const keyOf = (source) => `${source.kind}:${source.course?.id ?? 0}:${source.documentId}`

const sourceOptions = computed(() =>
  props.sources.map((source) => ({
    value: keyOf(source),
    label:
      source.kind === 'personal'
        ? `Tài liệu của tôi · ${source.title}`
        : `${source.course.title} · ${source.title}`,
  })),
)
const selectedSource = computed(() =>
  props.sources.find((source) => keyOf(source) === sourceKey.value),
)

// Chọn sẵn nguồn đầu tiên; nguồn đang chọn biến mất (tải lại danh sách) → chọn lại
watch(
  () => props.sources,
  (list) => {
    if (!list.some((source) => keyOf(source) === sourceKey.value)) {
      sourceKey.value = list.length ? keyOf(list[0]) : ''
    }
  },
  { immediate: true },
)

for (const [field, source] of [
  ['source', sourceKey],
  ['questionCount', questionCount],
]) {
  watch(source, () => {
    if (errors.value[field]) {
      const next = { ...errors.value }
      delete next[field]
      errors.value = next
    }
  })
}

const outOfQuota = computed(() => props.remaining === 0)
const noSources = computed(() => props.sourcesStatus === 'ready' && props.sources.length === 0)
const blocked = computed(
  () =>
    outOfQuota.value || props.limitReached || noSources.value || props.sourcesStatus !== 'ready',
)

async function submit() {
  if (generating.value || blocked.value) return
  message.value = ''
  const source = selectedSource.value
  const count = Number(questionCount.value)
  const next = {}
  if (!source) next.source = 'Vui lòng chọn tài liệu nguồn.'
  if (
    !Number.isInteger(count) ||
    count < PERSONAL_QUIZ_LIMITS.minQuestions ||
    count > PERSONAL_QUIZ_LIMITS.maxQuestions
  ) {
    next.questionCount = `Chọn từ ${PERSONAL_QUIZ_LIMITS.minQuestions} đến ${PERSONAL_QUIZ_LIMITS.maxQuestions} câu.`
  }
  errors.value = next
  if (Object.keys(next).length) return

  generating.value = true
  try {
    const quiz = await generatePersonalQuiz({
      documentId: source.documentId,
      courseId: source.kind === 'course' ? source.course.id : null,
      questionCount: count,
    })
    emit('generated', quiz)
  } catch (error) {
    const apiError = normalizeCourseApiError(error, { fieldMap: PERSONAL_QUIZ_FIELD_MAP })
    errors.value = apiError.fieldErrors
    if (apiError.isTimeout) {
      message.value =
        'AI phản hồi quá lâu nên trình duyệt đã ngừng chờ. Hãy tải lại trang sau ít phút để xem quiz đã được tạo chưa trước khi tạo lại.'
    } else if (apiError.status === 429 && !apiError.code) {
      message.value = 'Bạn gửi yêu cầu quá nhanh. Vui lòng chờ một phút rồi thử lại.'
    } else if (apiError.status >= 500 && !apiError.code) {
      message.value = 'Máy chủ đang gặp sự cố. Vui lòng thử lại sau.'
    } else {
      message.value = Object.keys(apiError.fieldErrors).length ? '' : apiError.message
    }
    emit('failed')
  } finally {
    generating.value = false
  }
}
</script>

<template>
  <section
    class="flex flex-col gap-space-lg rounded-xl bg-surface-container-lowest p-space-md shadow-sm md:p-space-xl"
    aria-labelledby="personal-quiz-form-heading"
    data-testid="personal-quiz-form"
  >
    <div class="flex flex-col justify-between gap-space-sm md:flex-row md:items-center">
      <div class="flex items-center gap-space-sm">
        <div
          class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-secondary-fixed text-secondary"
        >
          <MaterialIcon name="auto_awesome" :size="22" />
        </div>
        <div>
          <h2
            id="personal-quiz-form-heading"
            class="font-headline-sm text-headline-sm text-on-surface"
          >
            Tạo quiz luyện tập bằng AI
          </h2>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            AI soạn câu hỏi trắc nghiệm chỉ từ nội dung tài liệu bạn chọn.
          </p>
        </div>
      </div>
      <span
        v-if="remaining !== null && dailyLimit !== null"
        class="inline-flex items-center gap-1 self-start rounded-full bg-secondary-fixed px-space-sm py-1 font-label-md text-label-md text-on-secondary-fixed md:self-auto"
        data-testid="quiz-quota"
      >
        <MaterialIcon name="bolt" :size="16" />
        Còn {{ remaining }}/{{ dailyLimit }} lượt tạo hôm nay
      </span>
    </div>

    <BaseAlert
      v-if="sourcesStatus === 'error'"
      tone="error"
      title="Không tải được danh sách tài liệu"
    >
      <div class="flex flex-wrap items-center gap-space-sm">
        <span>Vui lòng thử tải lại.</span>
        <BaseButton
          variant="secondary"
          size="sm"
          icon-left="refresh"
          @click="emit('retry-sources')"
        >
          Thử lại
        </BaseButton>
      </div>
    </BaseAlert>

    <BaseAlert v-else-if="noSources" tone="info" title="Chưa có tài liệu dùng được">
      <span data-testid="quiz-no-sources">
        Cần một tài liệu đã trích xuất nội dung văn bản. Hãy tải lên và trích xuất tài liệu ở mục
        <RouterLink :to="{ name: 'documents' }" class="font-semibold text-secondary underline"
          >Tài liệu &amp; Tóm tắt AI</RouterLink
        >, hoặc ghi danh một khóa học có học liệu văn bản.
      </span>
    </BaseAlert>

    <form class="flex flex-col gap-space-lg" novalidate @submit.prevent="submit">
      <div class="grid grid-cols-1 gap-space-lg lg:grid-cols-3">
        <div class="lg:col-span-2">
          <BaseSelect
            v-model="sourceKey"
            label="Tài liệu nguồn"
            :options="sourceOptions"
            :placeholder="
              sourcesStatus === 'loading' ? 'Đang tải danh sách tài liệu…' : 'Chọn tài liệu'
            "
            required
            :error="errors.source"
            :disabled="generating || sourcesStatus !== 'ready' || noSources"
            data-testid="quiz-source"
          />
        </div>

        <div class="flex flex-col gap-1.5">
          <div class="flex items-center justify-between gap-2">
            <label :for="countId" class="font-label-md text-label-md font-semibold text-on-surface">
              Số câu hỏi
            </label>
            <span
              class="rounded bg-surface-container-high px-2 py-0.5 font-label-lg text-label-lg font-bold text-secondary"
              data-testid="quiz-count-value"
            >
              {{ questionCount }} câu
            </span>
          </div>
          <input
            :id="countId"
            v-model.number="questionCount"
            type="range"
            :min="PERSONAL_QUIZ_LIMITS.minQuestions"
            :max="PERSONAL_QUIZ_LIMITS.maxQuestions"
            step="1"
            class="mt-space-sm h-2 w-full cursor-pointer accent-secondary"
            :aria-valuetext="`${questionCount} câu`"
            :disabled="generating"
            data-testid="quiz-count"
          />
          <div class="flex justify-between pt-1 font-label-sm text-label-sm text-outline">
            <span>{{ PERSONAL_QUIZ_LIMITS.minQuestions }} câu</span>
            <span>{{ PERSONAL_QUIZ_LIMITS.maxQuestions }} câu</span>
          </div>
          <p v-if="errors.questionCount" class="font-label-sm text-label-sm text-error">
            {{ errors.questionCount }}
          </p>
        </div>
      </div>

      <BaseAlert v-if="message" tone="error" title="Chưa tạo được quiz">
        <span data-testid="quiz-form-error">{{ message }}</span>
      </BaseAlert>
      <BaseAlert v-else-if="limitReached" tone="warning" title="Đã đủ số quiz được lưu">
        Hãy xóa bớt quiz cũ trong danh sách bên dưới trước khi tạo quiz mới.
      </BaseAlert>
      <BaseAlert v-else-if="outOfQuota" tone="warning" title="Đã hết lượt tạo">
        Bạn đã dùng hết lượt tạo quiz bằng AI hôm nay. Vui lòng quay lại vào ngày mai.
      </BaseAlert>

      <div class="flex flex-col items-center justify-between gap-space-md sm:flex-row">
        <p
          class="flex items-start gap-space-xs font-body-sm text-body-sm text-on-surface-variant"
          aria-live="polite"
          data-testid="quiz-form-status"
        >
          <MaterialIcon name="info" :size="18" class="mt-0.5 shrink-0 text-secondary" />
          <span v-if="generating">
            AI đang soạn {{ questionCount }} câu hỏi từ tài liệu đã chọn. Việc này có thể mất đến 1
            phút, vui lòng không đóng trang.
          </span>
          <span v-else>
            Quiz cá nhân chỉ mình bạn xem được. Kết quả là lượt luyện tập, không ảnh hưởng điểm hay
            chứng chỉ khóa học.
          </span>
        </p>
        <BaseButton
          type="submit"
          variant="dark"
          size="lg"
          icon-left="auto_awesome"
          class="w-full shrink-0 sm:w-auto"
          :loading="generating"
          :disabled="blocked"
          data-testid="quiz-submit"
        >
          {{ generating ? 'AI đang tạo quiz…' : 'Yêu cầu AI tạo quiz' }}
        </BaseButton>
      </div>
    </form>
  </section>
</template>
