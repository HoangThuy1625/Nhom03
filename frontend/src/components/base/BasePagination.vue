<script setup>
import BaseButton from './BaseButton.vue'

/** Thanh phân trang (theo thanh phân trang của Stitch "Danh mục khóa học" và DocumentList). */
defineProps({
  currentPage: { type: Number, required: true },
  lastPage: { type: Number, required: true },
  total: { type: Number, required: true },
  unit: { type: String, default: 'mục' },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['change'])
</script>

<template>
  <nav
    class="flex flex-col items-center justify-between gap-space-sm rounded-xl bg-surface-container-lowest px-space-md py-space-sm shadow-sm sm:flex-row"
    aria-label="Phân trang"
  >
    <span class="font-body-sm text-body-sm text-on-surface-variant">
      Trang {{ currentPage }} / {{ lastPage }} · {{ total }} {{ unit }}
    </span>
    <div class="flex items-center gap-space-xs">
      <BaseButton
        variant="secondary"
        size="sm"
        icon-left="chevron_left"
        :disabled="disabled || currentPage <= 1"
        @click="emit('change', currentPage - 1)"
      >
        Trước
      </BaseButton>
      <BaseButton
        variant="secondary"
        size="sm"
        icon-right="chevron_right"
        :disabled="disabled || currentPage >= lastPage"
        @click="emit('change', currentPage + 1)"
      >
        Sau
      </BaseButton>
    </div>
  </nav>
</template>
