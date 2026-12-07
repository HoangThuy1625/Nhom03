<script setup>
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import ProgressBar from '@/components/base/ProgressBar.vue'
import { formatDateTime } from '@/components/features/analytics/analyticsFormat'

/**
 * Danh sách lộ trình đã lưu của chính sinh viên (mới nhất trước). Chọn để xem; xóa qua hộp xác nhận của trang.
 */
defineProps({
  items: { type: Array, required: true },
  selectedId: { type: Number, default: null },
  maxPlans: { type: Number, default: null },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['select', 'delete'])
</script>

<template>
  <section
    class="rounded-xl bg-surface-container-lowest p-space-md shadow-sm md:p-space-lg"
    aria-labelledby="plan-list-heading"
    data-testid="plan-list"
  >
    <div class="mb-space-md flex items-center justify-between gap-space-sm">
      <h2 id="plan-list-heading" class="font-headline-sm text-headline-sm text-on-surface">
        Lộ trình đã lưu
      </h2>
      <span class="font-label-md text-label-md text-on-surface-variant">
        {{ items.length }}<template v-if="maxPlans">/{{ maxPlans }}</template>
      </span>
    </div>
    <ul class="flex flex-col gap-space-sm">
      <li
        v-for="item in items"
        :key="item.id"
        class="flex items-stretch gap-1 rounded-lg transition-colors"
        :class="
          item.id === selectedId
            ? 'bg-secondary-fixed'
            : 'bg-surface-container-low hover:bg-surface-container'
        "
        :data-plan-id="item.id"
      >
        <button
          type="button"
          class="min-w-0 flex-1 rounded-lg p-space-sm text-left focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none disabled:cursor-wait"
          :aria-current="item.id === selectedId ? 'true' : undefined"
          :disabled="disabled"
          data-testid="plan-select"
          @click="emit('select', item.id)"
        >
          <span class="block truncate font-label-lg text-label-lg font-semibold text-on-surface">
            {{ item.subject }}
          </span>
          <span class="block font-label-sm text-label-sm text-on-surface-variant">
            {{ item.durationWeeks }} tuần · {{ formatDateTime(item.createdAt) }} ·
            <span data-testid="plan-item-progress"
              >{{ item.progress.done }}/{{ item.progress.total }} nhiệm vụ</span
            >
          </span>
          <span class="mt-1.5 block">
            <ProgressBar :value="item.progress.percent" size="sm" aria-hidden="true" />
          </span>
        </button>
        <button
          type="button"
          class="flex w-10 shrink-0 items-center justify-center rounded-lg text-on-surface-variant hover:bg-error-container hover:text-on-error-container focus-visible:ring-2 focus-visible:ring-error focus-visible:outline-none disabled:opacity-50"
          :aria-label="`Xóa lộ trình ${item.subject}`"
          :disabled="disabled"
          data-testid="plan-delete"
          @click="emit('delete', item)"
        >
          <MaterialIcon name="delete" :size="20" />
        </button>
      </li>
    </ul>
  </section>
</template>
