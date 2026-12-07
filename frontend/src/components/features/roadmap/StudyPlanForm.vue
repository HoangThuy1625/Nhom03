<script setup>
import { computed, reactive, ref, useId, watch } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import BaseSelect from '@/components/base/BaseSelect.vue'
import BaseTextarea from '@/components/base/BaseTextarea.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import {
  STUDY_PLAN_FIELD_MAP,
  STUDY_PLAN_LIMITS,
  generateStudyPlan,
} from '@/services/studyPlanService'

import { LEVEL_OPTIONS } from './roadmapFormat'

/**
 * Bảng "Cấu hình lộ trình" (Stitch: l_tr_nh_h_c_t_p_c_nh_n_h_a_ai – khối AI Path Generator). Gửi yêu cầu tạo lộ trình
 * thật (POST /student/study-plans – backend gọi AI một lần). Không có số liệu minh họa: nguồn dữ liệu cá nhân hóa là
 * khóa học đã ghi danh của chính sinh viên.
 */
const props = defineProps({
  /** [{ id, title }] – khóa học đã ghi danh */
  courses: { type: Array, default: () => [] },
  remaining: { type: Number, default: null },
  dailyLimit: { type: Number, default: null },
  limitReached: { type: Boolean, default: false },
})
const emit = defineEmits(['generated', 'failed'])

const FREE_SUBJECT = ''
const form = reactive({
  courseId: FREE_SUBJECT,
  subject: '',
  hoursPerWeek: 6,
  durationWeeks: 4,
  level: 'beginner',
  focus: '',
})
const errors = ref({})
const message = ref('')
const generating = ref(false)
const durationId = useId()

const courseOptions = computed(() => [
  { value: FREE_SUBJECT, label: 'Môn tự chọn (không gắn khóa học)' },
  ...props.courses.map((course) => ({ value: String(course.id), label: course.title })),
])

const selectedCourse = computed(() =>
  props.courses.find((course) => String(course.id) === form.courseId),
)

watch(
  () => form.courseId,
  (next, previous) => {
    const previousCourse = props.courses.find((course) => String(course.id) === previous)
    // Điền tên khóa học vào môn học nếu sinh viên chưa tự sửa
    if (selectedCourse.value && (!form.subject || form.subject === previousCourse?.title)) {
      form.subject = selectedCourse.value.title.slice(0, STUDY_PLAN_LIMITS.subjectMax)
    } else if (!selectedCourse.value && previousCourse && form.subject === previousCourse.title) {
      form.subject = ''
    }
  },
)

// Sửa một trường → bỏ lỗi cũ của trường đó (lỗi còn lại vẫn hiển thị đến lần gửi sau)
for (const field of ['courseId', 'subject', 'hoursPerWeek', 'durationWeeks', 'level', 'focus']) {
  watch(
    () => form[field],
    () => {
      if (errors.value[field]) {
        const next = { ...errors.value }
        delete next[field]
        errors.value = next
      }
    },
  )
}

const dailyHint = computed(() => {
  const hours = Number(form.hoursPerWeek)
  if (!Number.isFinite(hours) || hours <= 0) return ''
  const perDay = new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 1 }).format(hours / 7)
  return `Khoảng ${perDay} giờ mỗi ngày nếu học đều 7 ngày.`
})

const outOfQuota = computed(() => props.remaining === 0)
const blocked = computed(() => outOfQuota.value || props.limitReached)

function validate() {
  const next = {}
  const subject = form.subject.trim()
  if (subject.length < 2) next.subject = 'Vui lòng nhập môn học hoặc chủ đề (ít nhất 2 ký tự).'
  else if (subject.length > STUDY_PLAN_LIMITS.subjectMax)
    next.subject = `Môn học tối đa ${STUDY_PLAN_LIMITS.subjectMax} ký tự.`
  const hours = Number(form.hoursPerWeek)
  if (
    !Number.isInteger(hours) ||
    hours < STUDY_PLAN_LIMITS.minHours ||
    hours > STUDY_PLAN_LIMITS.maxHours
  ) {
    next.hoursPerWeek = `Nhập số giờ nguyên từ ${STUDY_PLAN_LIMITS.minHours} đến ${STUDY_PLAN_LIMITS.maxHours}.`
  }
  if (form.focus.trim().length > STUDY_PLAN_LIMITS.focusMax)
    next.focus = `Ghi chú tối đa ${STUDY_PLAN_LIMITS.focusMax} ký tự.`
  errors.value = next
  return Object.keys(next).length === 0
}

async function submit() {
  if (generating.value || blocked.value) return
  message.value = ''
  if (!validate()) return
  generating.value = true
  try {
    const plan = await generateStudyPlan({
      subject: form.subject.trim(),
      courseId: form.courseId === FREE_SUBJECT ? null : Number(form.courseId),
      level: form.level,
      durationWeeks: Number(form.durationWeeks),
      hoursPerWeek: Number(form.hoursPerWeek),
      focus: form.focus.trim(),
    })
    form.focus = ''
    emit('generated', plan)
  } catch (error) {
    const apiError = normalizeCourseApiError(error, { fieldMap: STUDY_PLAN_FIELD_MAP })
    errors.value = apiError.fieldErrors
    if (apiError.isTimeout) {
      message.value =
        'AI phản hồi quá lâu nên trình duyệt đã ngừng chờ. Hãy tải lại danh sách lộ trình sau ít phút trước khi tạo lại.'
    } else if (apiError.status === 429 && !apiError.code) {
      message.value = 'Bạn gửi yêu cầu quá nhanh. Vui lòng chờ một phút rồi thử lại.'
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
    aria-labelledby="plan-form-heading"
    data-testid="study-plan-form"
  >
    <div class="flex flex-col justify-between gap-space-sm md:flex-row md:items-center">
      <div class="flex items-center gap-space-sm">
        <div
          class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-secondary-fixed text-secondary"
        >
          <MaterialIcon name="tune" :size="22" />
        </div>
        <div>
          <h2 id="plan-form-heading" class="font-headline-sm text-headline-sm text-on-surface">
            Cấu hình lộ trình thông minh
          </h2>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            Chọn môn học, quỹ thời gian và trình độ để AI sắp xếp nhiệm vụ phù hợp với kết quả học
            tập của bạn.
          </p>
        </div>
      </div>
      <div
        v-if="remaining !== null && dailyLimit !== null"
        class="flex items-center gap-2 self-start rounded-full bg-surface-container-low px-space-md py-1.5 font-label-md text-label-md text-secondary"
        data-testid="plan-quota"
      >
        <MaterialIcon name="bolt" :size="16" />
        Còn {{ remaining }}/{{ dailyLimit }} lượt tạo trong 24 giờ
      </div>
    </div>

    <form
      id="study-plan-form"
      class="flex flex-col gap-space-lg"
      novalidate
      :aria-busy="generating ? 'true' : undefined"
      @submit.prevent="submit"
    >
      <div class="grid grid-cols-1 gap-space-lg md:grid-cols-2 xl:grid-cols-4">
        <div class="flex flex-col gap-space-sm">
          <BaseSelect
            v-model="form.courseId"
            label="Khóa học dùng để cá nhân hóa"
            :options="courseOptions"
            :error="errors.courseId"
            :disabled="generating"
            data-testid="plan-course"
          />
          <BaseInput
            v-model="form.subject"
            label="Môn học / chủ đề"
            required
            :maxlength="STUDY_PLAN_LIMITS.subjectMax"
            placeholder="Ví dụ: Cơ sở dữ liệu"
            :error="errors.subject"
            :disabled="generating"
            data-testid="plan-subject"
          />
        </div>

        <BaseInput
          v-model.number="form.hoursPerWeek"
          type="number"
          label="Thời gian học (giờ / tuần)"
          required
          :min="STUDY_PLAN_LIMITS.minHours"
          :max="STUDY_PLAN_LIMITS.maxHours"
          step="1"
          icon-left="schedule"
          :hint="errors.hoursPerWeek ? '' : dailyHint"
          :error="errors.hoursPerWeek"
          :disabled="generating"
          data-testid="plan-hours"
        />

        <div class="flex flex-col gap-1.5">
          <div class="flex items-center justify-between gap-2">
            <label
              :for="durationId"
              class="font-label-md text-label-md font-semibold text-on-surface"
            >
              Thời lượng mục tiêu
            </label>
            <span
              class="rounded bg-surface-container-high px-2 py-0.5 font-label-lg text-label-lg font-bold text-secondary"
              data-testid="plan-duration-value"
            >
              {{ form.durationWeeks }} tuần
            </span>
          </div>
          <input
            :id="durationId"
            v-model.number="form.durationWeeks"
            type="range"
            :min="STUDY_PLAN_LIMITS.minWeeks"
            :max="STUDY_PLAN_LIMITS.maxWeeks"
            step="1"
            class="mt-space-sm h-2 w-full cursor-pointer accent-secondary"
            :aria-valuetext="`${form.durationWeeks} tuần`"
            :disabled="generating"
            data-testid="plan-duration"
          />
          <div class="flex justify-between pt-1 font-label-sm text-label-sm text-outline">
            <span>Cấp tốc ({{ STUDY_PLAN_LIMITS.minWeeks }} tuần)</span>
            <span>Chuyên sâu ({{ STUDY_PLAN_LIMITS.maxWeeks }} tuần)</span>
          </div>
          <p v-if="errors.durationWeeks" class="font-label-sm text-label-sm text-error">
            {{ errors.durationWeeks }}
          </p>
        </div>

        <BaseSelect
          v-model="form.level"
          label="Trình độ xuất phát"
          :options="LEVEL_OPTIONS"
          required
          :error="errors.level"
          :disabled="generating"
          data-testid="plan-level"
        />
      </div>

      <BaseTextarea
        v-model="form.focus"
        label="Ghi chú cho AI (không bắt buộc)"
        :rows="2"
        :max-length="STUDY_PLAN_LIMITS.focusMax"
        placeholder="Ví dụ: chuẩn bị thi cuối kỳ, muốn tập trung vào JOIN và chuẩn hóa"
        :error="errors.focus"
        :disabled="generating"
        data-testid="plan-focus"
      />

      <BaseAlert v-if="message" tone="error" title="Chưa tạo được lộ trình">
        <span data-testid="plan-form-error">{{ message }}</span>
      </BaseAlert>
      <BaseAlert v-else-if="limitReached" tone="warning" title="Đã đủ số lộ trình được lưu">
        Hãy xóa bớt lộ trình cũ trong danh sách bên dưới trước khi tạo lộ trình mới.
      </BaseAlert>
      <BaseAlert v-else-if="outOfQuota" tone="warning" title="Đã hết lượt tạo">
        Bạn đã dùng hết lượt tạo lộ trình bằng AI trong 24 giờ. Vui lòng quay lại sau.
      </BaseAlert>

      <div class="flex flex-col items-center justify-between gap-space-md sm:flex-row">
        <p
          class="flex items-start gap-space-xs font-body-sm text-body-sm text-on-surface-variant"
          aria-live="polite"
          data-testid="plan-form-status"
        >
          <MaterialIcon name="info" :size="18" class="mt-0.5 shrink-0 text-secondary" />
          <span v-if="generating">
            AI đang thiết kế lộ trình dựa trên dữ liệu học tập của bạn. Việc này có thể mất đến 1
            phút, vui lòng không đóng trang.
          </span>
          <span v-else-if="selectedCourse">
            Lộ trình sẽ dựa trên tiến độ học liệu, điểm quiz và các câu bạn từng làm sai trong khóa
            học đã chọn.
          </span>
          <span v-else>
            Chọn một khóa học đã ghi danh để AI dựa vào tiến độ và kết quả quiz thật của bạn.
          </span>
        </p>
        <BaseButton
          type="submit"
          variant="dark"
          size="lg"
          icon-left="auto_awesome"
          class="w-full sm:w-auto"
          :loading="generating"
          :disabled="blocked"
          data-testid="plan-submit"
        >
          {{ generating ? 'AI đang tạo lộ trình…' : 'Yêu cầu AI tạo lộ trình' }}
        </BaseButton>
      </div>
    </form>
  </section>
</template>
