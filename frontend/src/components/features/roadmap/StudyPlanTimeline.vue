<script setup>
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import MaterialIcon from '@/components/base/MaterialIcon.vue'
import ProgressRing from '@/components/base/ProgressRing.vue'
import StatusChip from '@/components/base/StatusChip.vue'

import {
  TASK_TYPE_CONFIG,
  currentPlanWeek,
  formatMinutes,
  stageState,
  taskRoute,
  weekRange,
} from './roadmapFormat'

/**
 * Các giai đoạn và nhiệm vụ của một lộ trình (Stitch: l_tr_nh_h_c_t_p_c_nh_n_h_a_ai – khối Timeline). Trạng thái giai
 * đoạn tính từ tuần hiện tại (ngày tạo lộ trình = tuần 1) và số nhiệm vụ đã đánh dấu; không có số liệu minh họa.
 * Phát 'toggle' (task, done) – trang gọi API rồi cập nhật lại lộ trình.
 */
const props = defineProps({
  plan: { type: Object, required: true },
  busyTaskId: { type: String, default: null },
})
const emit = defineEmits(['toggle'])

const STATE_CONFIG = Object.freeze({
  done: { label: 'Đã hoàn thành', tone: 'success', icon: 'task_alt' },
  current: { label: 'Đang diễn ra', tone: 'info', icon: 'play_circle' },
  past: { label: 'Còn nhiệm vụ chưa xong', tone: 'warning', icon: 'schedule' },
  upcoming: { label: 'Sắp tới', tone: 'neutral', icon: 'event' },
})

const week = computed(() => currentPlanWeek(props.plan.createdAt))

const stages = computed(() =>
  props.plan.stages.map((stage, index) => {
    const done = stage.tasks.filter((task) => task.done).length
    const total = stage.tasks.length
    const minutes = stage.tasks.reduce((sum, task) => sum + task.minutes, 0)
    return {
      ...stage,
      number: index + 1,
      done,
      total,
      minutes,
      percent: total ? Math.round((done / total) * 100) : 0,
      state: stageState(stage, week.value),
    }
  }),
)

const totalMinutes = computed(() =>
  props.plan.stages.reduce(
    (sum, stage) => sum + stage.tasks.reduce((inner, task) => inner + task.minutes, 0),
    0,
  ),
)
</script>

<template>
  <section class="flex flex-col gap-space-lg" aria-labelledby="timeline-heading">
    <div class="flex flex-wrap items-center justify-between gap-space-sm">
      <div class="flex flex-wrap items-center gap-space-xs">
        <h2 id="timeline-heading" class="font-headline-sm text-headline-sm text-on-surface">
          Cấu trúc {{ stages.length }} giai đoạn
        </h2>
        <span
          class="rounded-full bg-surface-container-high px-2.5 py-0.5 font-label-sm text-label-sm font-bold text-on-surface"
          data-testid="plan-task-total"
        >
          {{ plan.progress.total }} nhiệm vụ · {{ formatMinutes(totalMinutes) }}
        </span>
      </div>
      <span
        v-if="week !== null"
        class="font-label-md text-label-md text-on-surface-variant"
        data-testid="plan-current-week"
      >
        {{
          week > plan.durationWeeks
            ? `Đã qua thời lượng ${plan.durationWeeks} tuần`
            : `Đang ở tuần ${week}/${plan.durationWeeks}`
        }}
      </span>
    </div>

    <ol class="flex flex-col gap-space-lg">
      <li
        v-for="stage in stages"
        :key="stage.id"
        class="relative overflow-hidden rounded-xl bg-surface-container-lowest p-space-md shadow-sm md:p-space-lg"
        :data-stage-id="stage.id"
        :data-stage-state="stage.state"
      >
        <div
          class="absolute inset-y-0 left-0 w-2"
          :class="
            stage.state === 'current'
              ? 'bg-secondary'
              : stage.state === 'done'
                ? 'bg-status-success'
                : 'bg-surface-container-high'
          "
          aria-hidden="true"
        />
        <div
          class="mb-space-md flex flex-col justify-between gap-space-sm pl-space-xs md:flex-row md:items-center"
        >
          <div class="min-w-0 space-y-1">
            <div class="flex flex-wrap items-center gap-space-xs">
              <span
                class="rounded-md px-2.5 py-1 font-label-md text-label-md font-bold uppercase"
                :class="
                  stage.state === 'current'
                    ? 'bg-secondary text-on-secondary'
                    : 'bg-surface-container-high text-on-surface'
                "
              >
                Giai đoạn {{ stage.number }}
              </span>
              <span class="font-label-md text-label-md font-semibold text-secondary">
                {{ weekRange(stage) }}
              </span>
              <StatusChip
                :tone="STATE_CONFIG[stage.state].tone"
                :icon="STATE_CONFIG[stage.state].icon"
                data-testid="stage-state"
              >
                {{ STATE_CONFIG[stage.state].label }}
              </StatusChip>
            </div>
            <h3 class="font-headline-md text-headline-md break-words text-on-surface">
              {{ stage.title }}
            </h3>
            <p
              v-if="stage.objective"
              class="font-body-sm text-body-sm break-words text-on-surface-variant"
            >
              {{ stage.objective }}
            </p>
          </div>
          <div
            class="flex shrink-0 items-center gap-space-md self-start rounded-xl bg-surface-container-low px-space-md py-space-sm"
          >
            <ProgressRing
              :value="stage.percent"
              :size="48"
              :stroke-width="5"
              :label="`Tiến độ giai đoạn ${stage.number}`"
            >
              <span class="font-label-md text-label-md font-bold text-on-surface">
                {{ stage.percent }}%
              </span>
            </ProgressRing>
            <div class="text-right">
              <div
                class="font-label-md text-label-md font-bold text-on-surface"
                data-testid="stage-count"
              >
                {{ stage.done }}/{{ stage.total }} nhiệm vụ
              </div>
              <div class="font-label-sm text-label-sm text-outline">
                {{ formatMinutes(stage.minutes) }}
              </div>
            </div>
          </div>
        </div>

        <ul class="flex flex-col gap-space-sm pl-space-xs">
          <li
            v-for="task in stage.tasks"
            :key="task.id"
            class="flex items-start gap-space-md rounded-xl p-space-md transition-colors"
            :class="task.done ? 'bg-surface-container-low/60' : 'bg-surface-container-low'"
            :data-task-id="task.id"
            :data-task-done="task.done ? 'true' : 'false'"
          >
            <button
              type="button"
              class="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-full shadow-sm transition-colors focus-visible:ring-2 focus-visible:ring-secondary focus-visible:ring-offset-2 focus-visible:outline-none disabled:cursor-wait disabled:opacity-60"
              :class="
                task.done
                  ? 'bg-status-success text-white'
                  : 'bg-surface-container-lowest text-secondary hover:bg-secondary-fixed'
              "
              role="checkbox"
              :aria-checked="task.done ? 'true' : 'false'"
              :aria-label="`${task.done ? 'Bỏ đánh dấu' : 'Đánh dấu hoàn thành'}: ${task.title}`"
              :disabled="busyTaskId !== null"
              data-testid="task-toggle"
              @click="emit('toggle', task, !task.done)"
            >
              <MaterialIcon
                :name="
                  busyTaskId === task.id
                    ? 'progress_activity'
                    : task.done
                      ? 'check'
                      : TASK_TYPE_CONFIG[task.type].icon
                "
                :size="18"
                :class="busyTaskId === task.id ? 'animate-spin' : ''"
              />
            </button>
            <div class="min-w-0 flex-1">
              <div class="flex flex-col justify-between gap-1 sm:flex-row sm:items-start">
                <span
                  class="font-headline-sm text-headline-sm break-words"
                  :class="task.done ? 'text-on-surface-variant line-through' : 'text-on-surface'"
                >
                  {{ task.title }}
                </span>
                <span
                  class="shrink-0 font-label-sm text-label-sm text-outline"
                  data-testid="task-minutes"
                >
                  {{ formatMinutes(task.minutes) }}
                </span>
              </div>
              <p
                v-if="task.description"
                class="mt-1 font-body-sm text-body-sm break-words text-on-surface-variant"
              >
                {{ task.description }}
              </p>
              <div
                class="mt-2 flex flex-wrap items-center gap-space-sm font-label-sm text-label-sm text-on-surface-variant"
              >
                <span class="flex items-center gap-1">
                  <MaterialIcon
                    :name="TASK_TYPE_CONFIG[task.type].icon"
                    :size="15"
                    class="text-secondary"
                  />
                  {{ TASK_TYPE_CONFIG[task.type].label }}
                </span>
                <RouterLink
                  v-if="task.ref"
                  :to="taskRoute(task.ref)"
                  class="inline-flex max-w-full items-center gap-1 rounded bg-secondary-fixed px-2 py-0.5 font-semibold text-secondary hover:underline focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                  data-testid="task-ref"
                >
                  <MaterialIcon
                    :name="task.ref.kind === 'quiz' ? 'quiz' : 'description'"
                    :size="15"
                  />
                  <span class="truncate">
                    {{ task.ref.kind === 'quiz' ? 'Làm quiz' : 'Mở học liệu' }}:
                    {{ task.ref.title }}
                  </span>
                </RouterLink>
              </div>
            </div>
          </li>
        </ul>
      </li>
    </ol>
  </section>
</template>
