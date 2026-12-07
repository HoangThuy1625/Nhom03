<script setup>
import { computed, ref } from 'vue'

import { dayLabel, formatDate, formatDuration } from './analyticsFormat'
import { useChartWidth } from './useChartWidth'

/**
 * Cột thời gian học ghi nhận theo ngày (7 ngày gần nhất, giờ Việt Nam; một chuỗi). Thời gian = thời gian làm quiz +
 * thời gian xem video được máy chủ ghi nhận. Rê chuột / focus một cột để xem chi tiết (kèm số bài quiz, học liệu hoàn
 * thành); bảng dữ liệu ẩn cho trình đọc màn hình.
 */
const props = defineProps({
  days: { type: Array, required: true },
})

const { container, width: WIDTH_REF } = useChartWidth()
const HEIGHT = 220
const PAD = { top: 20, right: 12, bottom: 40, left: 12 }
const BAR_RATIO = 0.5
const RADIUS = 4

const active = ref(null)
const plotWidth = computed(() => WIDTH_REF.value - PAD.left - PAD.right)
const plotHeight = HEIGHT - PAD.top - PAD.bottom
const baseline = PAD.top + plotHeight

const maxMinutes = computed(() => Math.max(1, ...props.days.map((day) => day.studySeconds / 60)))

const bars = computed(() => {
  const slot = plotWidth.value / Math.max(props.days.length, 1)
  const barWidth = slot * BAR_RATIO
  return props.days.map((day, index) => {
    const minutes = day.studySeconds / 60
    const height = minutes > 0 ? Math.max(3, (minutes / maxMinutes.value) * plotHeight) : 0
    const x = PAD.left + slot * index + (slot - barWidth) / 2
    return {
      ...day,
      index,
      slotX: PAD.left + slot * index,
      slot,
      x,
      width: barWidth,
      height,
      label: dayLabel(day.date),
    }
  })
})

/** Cột bo góc 4px ở đầu dữ liệu (đỉnh), đáy vuông nằm trên đường gốc */
function barPath(bar) {
  const r = Math.min(RADIUS, bar.height, bar.width / 2)
  const top = baseline - bar.height
  return [
    `M${bar.x},${baseline}`,
    `V${top + r}`,
    `Q${bar.x},${top} ${bar.x + r},${top}`,
    `H${bar.x + bar.width - r}`,
    `Q${bar.x + bar.width},${top} ${bar.x + bar.width},${top + r}`,
    `V${baseline}`,
    'Z',
  ].join(' ')
}

const total = computed(() => props.days.reduce((sum, day) => sum + day.studySeconds, 0))
const peak = computed(() =>
  bars.value.reduce(
    (best, bar) => (bar.studySeconds > (best?.studySeconds ?? 0) ? bar : best),
    null,
  ),
)
const activeBar = computed(() => (active.value === null ? null : bars.value[active.value]))
const tooltipStyle = computed(() => {
  const bar = activeBar.value
  if (!bar) return {}
  const center = ((bar.x + bar.width / 2) / WIDTH_REF.value) * 100
  return {
    left: `${Math.min(Math.max(center, 18), 82)}%`,
    top: `${((baseline - bar.height) / HEIGHT) * 100}%`,
  }
})
</script>

<template>
  <figure class="flex flex-col gap-space-sm" data-testid="study-activity-chart">
    <p class="font-body-sm text-body-sm text-on-surface-variant">
      Tổng 7 ngày: <span class="font-semibold text-on-surface">{{ formatDuration(total) }}</span>
    </p>
    <div ref="container" class="relative">
      <svg
        :viewBox="`0 0 ${WIDTH_REF} ${HEIGHT}`"
        class="block h-auto w-full overflow-visible"
        role="img"
        :aria-label="`Thời gian học 7 ngày gần nhất, tổng ${formatDuration(total)}`"
        @mouseleave="active = null"
      >
        <g aria-hidden="true">
          <line
            :x1="PAD.left"
            :x2="WIDTH_REF - PAD.right"
            :y1="baseline"
            :y2="baseline"
            class="stroke-outline-variant"
            stroke-width="1"
          />
          <rect
            v-if="activeBar"
            :x="activeBar.slotX + 2"
            :y="PAD.top"
            :width="activeBar.slot - 4"
            :height="plotHeight"
            rx="6"
            class="fill-surface-container-high"
            fill-opacity="0.6"
          />
          <path
            v-for="bar in bars"
            v-show="bar.height > 0"
            :key="bar.date"
            :d="barPath(bar)"
            class="fill-secondary"
          />
          <text
            v-if="peak && peak.studySeconds > 0"
            :x="peak.x + peak.width / 2"
            :y="baseline - peak.height - 6"
            text-anchor="middle"
            class="fill-on-surface text-[12px] font-semibold"
          >
            {{ formatDuration(peak.studySeconds) }}
          </text>
          <g v-for="bar in bars" :key="`label-${bar.date}`">
            <text
              :x="bar.x + bar.width / 2"
              :y="baseline + 16"
              text-anchor="middle"
              class="fill-on-surface-variant text-[11px] font-semibold"
            >
              {{ bar.label.weekday }}
            </text>
            <text
              :x="bar.x + bar.width / 2"
              :y="baseline + 30"
              text-anchor="middle"
              class="fill-on-surface-variant text-[11px]"
            >
              {{ bar.label.short }}
            </text>
          </g>
        </g>
        <rect
          v-for="bar in bars"
          :key="`hit-${bar.date}`"
          :x="bar.slotX"
          :y="PAD.top"
          :width="bar.slot"
          :height="plotHeight"
          fill="transparent"
          tabindex="0"
          class="cursor-pointer focus:outline-none"
          :aria-label="`${formatDate(bar.date)}: ${formatDuration(bar.studySeconds)}, ${bar.quizAttempts} bài quiz, ${bar.materialsCompleted} học liệu hoàn thành`"
          @mouseenter="active = bar.index"
          @focus="active = bar.index"
          @blur="active = null"
        />
      </svg>

      <div
        v-if="activeBar"
        class="pointer-events-none absolute z-10 w-52 -translate-x-1/2 -translate-y-[calc(100%+10px)] rounded-lg border border-outline-variant/40 bg-surface-container-lowest p-space-sm shadow-tier-2"
        :style="tooltipStyle"
        role="status"
      >
        <p class="font-label-lg text-label-lg text-on-surface">
          {{ activeBar.label.weekday }}, {{ formatDate(activeBar.date) }}
        </p>
        <p class="font-body-sm text-body-sm text-on-surface">
          {{ formatDuration(activeBar.studySeconds) }}
        </p>
        <p class="font-body-sm text-body-sm text-on-surface-variant">
          {{ activeBar.quizAttempts }} bài quiz · {{ activeBar.materialsCompleted }} học liệu hoàn
          thành
        </p>
      </div>
    </div>

    <!-- sr-only đặt trên div bọc ngoài: bảng không co về 1px nên sr-only trên <table> gây tràn ngang -->
    <div class="sr-only">
      <table>
        <caption>
          Hoạt động học tập 7 ngày gần nhất
        </caption>
        <thead>
          <tr>
            <th scope="col">Ngày</th>
            <th scope="col">Thời gian học</th>
            <th scope="col">Bài quiz</th>
            <th scope="col">Học liệu hoàn thành</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="day in days" :key="`row-${day.date}`">
            <td>{{ formatDate(day.date) }}</td>
            <td>{{ formatDuration(day.studySeconds) }}</td>
            <td>{{ day.quizAttempts }}</td>
            <td>{{ day.materialsCompleted }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </figure>
</template>
