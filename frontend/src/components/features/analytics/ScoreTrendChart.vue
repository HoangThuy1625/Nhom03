<script setup>
import { computed, ref } from 'vue'

import { formatDateTime, formatScore } from './analyticsFormat'
import { useChartWidth } from './useChartWidth'

/**
 * Biểu đồ đường điểm quiz theo thứ tự nộp bài (một chuỗi; tối đa 20 bài gần nhất, cũ → mới). Trục y cố định 0–100.
 * Bài chính thức: điểm tròn đặc; bài ôn tập: điểm tròn rỗng (mã hóa phụ ngoài màu – có chú giải). Rê chuột / focus vào
 * một điểm để xem chi tiết; bảng dữ liệu ẩn cho trình đọc màn hình.
 */
const props = defineProps({
  items: { type: Array, required: true },
})

const { container, width: WIDTH_REF } = useChartWidth()
const HEIGHT = 240
const PAD = { top: 16, right: 24, bottom: 28, left: 40 }
const GRID = [0, 25, 50, 75, 100]

const active = ref(null)

const plotWidth = computed(() => WIDTH_REF.value - PAD.left - PAD.right)
const plotHeight = HEIGHT - PAD.top - PAD.bottom
const y = (score) => PAD.top + plotHeight * (1 - score / 100)

const points = computed(() => {
  const count = props.items.length
  const step = count > 1 ? plotWidth.value / (count - 1) : 0
  return props.items.map((item, index) => ({
    ...item,
    index,
    x: count > 1 ? PAD.left + step * index : PAD.left + plotWidth.value / 2,
    y: y(item.score),
  }))
})

const linePath = computed(() =>
  points.value.map((p, i) => `${i === 0 ? 'M' : 'L'}${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' '),
)

const hitWidth = computed(() =>
  points.value.length > 1 ? plotWidth.value / (points.value.length - 1) : plotWidth.value,
)
const last = computed(() => points.value.at(-1) ?? null)
const activePoint = computed(() => (active.value === null ? null : points.value[active.value]))
const hasPractice = computed(() => props.items.some((item) => item.attemptType === 'practice'))
const tooltipStyle = computed(() => {
  const point = activePoint.value
  if (!point) return {}
  const leftPercent = (point.x / WIDTH_REF.value) * 100
  return {
    left: `${Math.min(Math.max(leftPercent, 18), 82)}%`,
    top: `${(point.y / HEIGHT) * 100}%`,
  }
})
const typeLabel = (type) => (type === 'practice' ? 'Ôn tập' : 'Chính thức')
</script>

<template>
  <figure class="flex flex-col gap-space-sm" data-testid="score-trend-chart">
    <div
      class="flex flex-wrap items-center gap-x-space-md gap-y-1 font-body-sm text-body-sm text-on-surface-variant"
    >
      <span class="flex items-center gap-1.5">
        <svg width="12" height="12" aria-hidden="true">
          <circle cx="6" cy="6" r="4.5" class="fill-secondary" />
        </svg>
        Chính thức
      </span>
      <span v-if="hasPractice" class="flex items-center gap-1.5">
        <svg width="12" height="12" aria-hidden="true">
          <circle
            cx="6"
            cy="6"
            r="4"
            class="fill-surface-container-lowest stroke-secondary"
            stroke-width="2"
          />
        </svg>
        Ôn tập
      </span>
    </div>

    <div ref="container" class="relative">
      <svg
        :viewBox="`0 0 ${WIDTH_REF} ${HEIGHT}`"
        class="block h-auto w-full overflow-visible"
        role="img"
        :aria-label="`Điểm ${items.length} bài quiz gần nhất, thang 0 đến 100`"
        @mouseleave="active = null"
      >
        <g aria-hidden="true">
          <g v-for="value in GRID" :key="value">
            <line
              :x1="PAD.left"
              :x2="WIDTH_REF - PAD.right"
              :y1="y(value)"
              :y2="y(value)"
              class="stroke-outline-variant"
              :stroke-opacity="value === 0 ? 0.9 : 0.45"
              stroke-width="1"
            />
            <text
              :x="PAD.left - 8"
              :y="y(value) + 4"
              text-anchor="end"
              class="fill-on-surface-variant text-[11px]"
            >
              {{ value }}
            </text>
          </g>
          <path
            v-if="points.length > 1"
            :d="linePath"
            fill="none"
            class="stroke-secondary"
            stroke-width="2"
            stroke-linejoin="round"
            stroke-linecap="round"
          />
          <line
            v-if="activePoint"
            :x1="activePoint.x"
            :x2="activePoint.x"
            :y1="PAD.top"
            :y2="HEIGHT - PAD.bottom"
            class="stroke-on-surface-variant"
            stroke-opacity="0.35"
            stroke-dasharray="3 3"
          />
          <circle
            v-for="point in points"
            :key="point.id"
            :cx="point.x"
            :cy="point.y"
            :r="active === point.index ? 6 : 4.5"
            stroke-width="2"
            :class="
              point.attemptType === 'practice'
                ? 'fill-surface-container-lowest stroke-secondary'
                : 'fill-secondary stroke-surface-container-lowest'
            "
          />
          <text
            v-if="last"
            :x="last.x"
            :y="last.y - 12"
            text-anchor="middle"
            class="fill-on-surface text-[12px] font-semibold"
          >
            {{ formatScore(last.score) }}
          </text>
        </g>
        <!-- Vùng bắt rê chuột/focus rộng hơn điểm vẽ -->
        <rect
          v-for="point in points"
          :key="`hit-${point.id}`"
          :x="point.x - hitWidth / 2"
          :y="PAD.top"
          :width="hitWidth"
          :height="plotHeight"
          fill="transparent"
          tabindex="0"
          class="cursor-pointer focus:outline-none"
          :aria-label="`${typeLabel(point.attemptType)}: ${formatScore(point.score)} điểm, ${point.quiz?.title ?? 'quiz'}, ${formatDateTime(point.submittedAt)}`"
          @mouseenter="active = point.index"
          @focus="active = point.index"
          @blur="active = null"
        />
      </svg>

      <div
        v-if="activePoint"
        class="pointer-events-none absolute z-10 w-56 -translate-x-1/2 -translate-y-[calc(100%+12px)] rounded-lg border border-outline-variant/40 bg-surface-container-lowest p-space-sm shadow-tier-2"
        :style="tooltipStyle"
        role="status"
      >
        <p class="font-label-lg text-label-lg text-on-surface">
          {{ formatScore(activePoint.score) }} điểm
        </p>
        <p class="font-body-sm text-body-sm break-words text-on-surface">
          {{ activePoint.quiz?.title }}
        </p>
        <p
          v-if="activePoint.course"
          class="font-body-sm text-body-sm break-words text-on-surface-variant"
        >
          {{ activePoint.course.title }}
        </p>
        <p class="font-body-sm text-body-sm text-on-surface-variant">
          {{ typeLabel(activePoint.attemptType) }} · {{ formatDateTime(activePoint.submittedAt) }}
        </p>
      </div>
    </div>

    <!-- sr-only đặt trên div bọc ngoài: bảng không co về 1px nên sr-only trên <table> gây tràn ngang -->
    <div class="sr-only">
      <table>
        <caption>
          Điểm các bài quiz gần nhất
        </caption>
        <thead>
          <tr>
            <th scope="col">Thời điểm</th>
            <th scope="col">Quiz</th>
            <th scope="col">Loại</th>
            <th scope="col">Điểm</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in items" :key="`row-${item.id}`">
            <td>{{ formatDateTime(item.submittedAt) }}</td>
            <td>{{ item.quiz?.title }}</td>
            <td>{{ typeLabel(item.attemptType) }}</td>
            <td>{{ formatScore(item.score) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </figure>
</template>
