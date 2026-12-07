<script setup>
import { computed } from 'vue'

import MaterialIcon from '@/components/base/MaterialIcon.vue'
import ProgressBar from '@/components/base/ProgressBar.vue'
import { formatDateTime, formatScore } from '@/components/features/analytics/analyticsFormat'

import { levelLabel } from './roadmapFormat'

/**
 * Cột phải của lộ trình (Stitch: khối "Dự báo / Mục tiêu môn học" và "Nắm vững theo chủ đề"), thay số liệu dự báo
 * minh họa bằng dữ liệu thật: tiến độ nhiệm vụ, hồ sơ học tập mà AI đã dùng (basis) và lời khuyên của AI.
 */
const props = defineProps({
  plan: { type: Object, required: true },
})

const basis = computed(() => props.plan.basis)
</script>

<template>
  <div class="flex flex-col gap-space-lg">
    <section
      class="rounded-xl bg-primary p-space-md text-on-primary shadow-lg md:p-space-lg"
      aria-labelledby="plan-summary-heading"
      data-testid="plan-summary"
    >
      <div class="mb-space-md flex items-center gap-space-sm">
        <div
          class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-secondary text-on-secondary"
        >
          <MaterialIcon name="auto_awesome" :size="22" />
        </div>
        <div class="min-w-0">
          <p class="font-label-sm text-label-sm tracking-wider text-secondary-fixed-dim uppercase">
            Lộ trình do AI đề xuất
          </p>
          <h2
            id="plan-summary-heading"
            class="font-headline-sm text-headline-sm break-words text-white"
          >
            {{ plan.subject }}
          </h2>
        </div>
      </div>

      <dl
        class="flex flex-col gap-space-sm rounded-lg bg-white/5 p-space-md font-body-sm text-body-sm"
      >
        <div class="flex justify-between gap-space-sm">
          <dt class="text-primary-fixed-dim">Thời lượng</dt>
          <dd class="font-semibold text-white">{{ plan.durationWeeks }} tuần</dd>
        </div>
        <div v-if="plan.hoursPerWeek" class="flex justify-between gap-space-sm">
          <dt class="text-primary-fixed-dim">Quỹ thời gian</dt>
          <dd class="font-semibold text-white">{{ plan.hoursPerWeek }} giờ / tuần</dd>
        </div>
        <div class="flex justify-between gap-space-sm">
          <dt class="text-primary-fixed-dim">Trình độ</dt>
          <dd class="text-right font-semibold text-white">{{ levelLabel(plan.level) }}</dd>
        </div>
        <div class="flex justify-between gap-space-sm">
          <dt class="text-primary-fixed-dim">Tạo lúc</dt>
          <dd class="font-semibold text-white">{{ formatDateTime(plan.createdAt) }}</dd>
        </div>
        <div class="flex flex-col gap-1.5 pt-space-xs">
          <div class="flex justify-between gap-space-sm">
            <dt class="text-primary-fixed-dim">Nhiệm vụ đã xong</dt>
            <dd class="font-semibold text-secondary-fixed-dim" data-testid="plan-progress">
              {{ plan.progress.done }}/{{ plan.progress.total }} ({{ plan.progress.percent }}%)
            </dd>
          </div>
          <ProgressBar :value="plan.progress.percent" size="sm" aria-hidden="true" />
        </div>
      </dl>

      <p
        v-if="plan.overview"
        class="mt-space-md font-body-sm text-body-sm break-words text-primary-fixed-dim"
        data-testid="plan-overview"
      >
        {{ plan.overview }}
      </p>
      <p
        v-if="plan.focus"
        class="mt-space-sm font-label-sm text-label-sm break-words text-primary-fixed-dim"
      >
        Ghi chú của bạn: “{{ plan.focus }}”
      </p>
    </section>

    <section
      v-if="basis"
      class="rounded-xl bg-surface-container-lowest p-space-md shadow-sm md:p-space-lg"
      aria-labelledby="plan-basis-heading"
      data-testid="plan-basis"
    >
      <h2 id="plan-basis-heading" class="font-headline-sm text-headline-sm text-on-surface">
        Lộ trình dựa trên
      </h2>
      <template v-if="basis.mode === 'course'">
        <p class="mt-1 font-body-sm text-body-sm break-words text-on-surface-variant">
          Dữ liệu học tập của bạn trong khóa
          <span class="font-semibold text-on-surface">{{ basis.courseTitle }}</span>
          tại thời điểm tạo lộ trình.
        </p>
        <div class="mt-space-md flex flex-col gap-1.5">
          <div class="flex justify-between font-label-md text-label-md">
            <span class="text-on-surface">Học liệu đã hoàn thành</span>
            <span class="font-bold text-secondary" data-testid="basis-materials">
              {{ basis.materialsCompleted }}/{{ basis.materialsTotal }}
            </span>
          </div>
          <ProgressBar :value="basis.materialPercent ?? 0" size="sm" aria-hidden="true" />
        </div>
        <ul v-if="basis.quizzes.length" class="mt-space-md flex flex-col gap-space-sm">
          <li
            v-for="(quiz, index) in basis.quizzes"
            :key="index"
            class="flex items-center justify-between gap-space-sm font-label-md text-label-md"
          >
            <span class="min-w-0 truncate text-on-surface" :title="quiz.title">{{
              quiz.title
            }}</span>
            <span class="shrink-0 font-semibold text-on-surface-variant">
              {{
                quiz.bestScore === null
                  ? quiz.attempts
                    ? `${quiz.attempts} lần ôn tập`
                    : 'Chưa làm'
                  : `${formatScore(quiz.bestScore)}/100`
              }}
            </span>
          </li>
        </ul>
        <p
          class="mt-space-md flex items-center gap-space-xs rounded-lg bg-surface-container-low p-space-sm font-body-sm text-body-sm text-on-surface-variant"
          data-testid="basis-weak"
        >
          <MaterialIcon name="psychology" :size="18" class="shrink-0 text-secondary" />
          {{
            basis.weakQuestionCount
              ? `${basis.weakQuestionCount} câu hỏi bạn từng trả lời sai được dùng để đề xuất bài tập bổ sung.`
              : 'Chưa có câu trả lời sai nào được ghi nhận trong khóa học này.'
          }}
        </p>
      </template>
      <p v-else class="mt-1 font-body-sm text-body-sm text-on-surface-variant">
        Môn tự chọn – AI tham khảo tóm tắt {{ basis.coursesConsidered }} khóa học bạn đã ghi danh
        (tên khóa học, % học liệu, điểm cao nhất). Hãy chọn một khóa học cụ thể để lộ trình gắn với
        học liệu và quiz thật.
      </p>
    </section>

    <section
      v-if="plan.tips.length"
      class="rounded-xl bg-surface-container-lowest p-space-md shadow-sm md:p-space-lg"
      aria-labelledby="plan-tips-heading"
      data-testid="plan-tips"
    >
      <h2 id="plan-tips-heading" class="font-headline-sm text-headline-sm text-on-surface">
        Lời khuyên từ AI
      </h2>
      <ul class="mt-space-sm flex flex-col gap-space-sm">
        <li
          v-for="(tip, index) in plan.tips"
          :key="index"
          class="flex items-start gap-space-xs font-body-sm text-body-sm break-words text-on-surface-variant"
        >
          <MaterialIcon name="tips_and_updates" :size="18" class="mt-0.5 shrink-0 text-secondary" />
          {{ tip }}
        </li>
      </ul>
      <p class="mt-space-md font-label-sm text-label-sm text-outline">
        Nội dung do AI tạo, có thể chưa chính xác – hãy đối chiếu với học liệu của khóa học.
      </p>
    </section>
  </div>
</template>
