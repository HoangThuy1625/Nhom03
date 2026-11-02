<script setup>
import { ref } from 'vue'

import MaterialIcon from './MaterialIcon.vue'

const model = defineModel({ type: [String, Number], required: true })

const props = defineProps({
  /** [{ value, label, icon? }] */
  tabs: { type: Array, required: true },
  ariaLabel: { type: String, default: '' },
})

const tabRefs = ref([])

// Điều hướng bằng phím mũi tên theo mẫu WAI-ARIA Tabs
function focusTab(index) {
  const nextIndex = (index + props.tabs.length) % props.tabs.length
  model.value = props.tabs[nextIndex].value
  tabRefs.value[nextIndex]?.focus()
}

function onKeydown(event, index) {
  if (event.key === 'ArrowRight') focusTab(index + 1)
  else if (event.key === 'ArrowLeft') focusTab(index - 1)
  else return
  event.preventDefault()
}
</script>

<template>
  <!-- Segmented control theo tab Đăng nhập / Đăng ký trong Stitch -->
  <div
    class="flex gap-1 rounded-xl border border-outline-variant/20 bg-surface-container-low p-1"
    role="tablist"
    :aria-label="ariaLabel || undefined"
  >
    <button
      v-for="(tab, index) in tabs"
      :key="tab.value"
      ref="tabRefs"
      type="button"
      role="tab"
      :aria-selected="model === tab.value"
      :tabindex="model === tab.value ? 0 : -1"
      class="flex flex-1 items-center justify-center gap-1.5 rounded-lg px-3 py-2 font-label-lg text-label-lg transition-all"
      :class="
        model === tab.value
          ? 'bg-surface-container-lowest text-on-surface shadow-sm'
          : 'text-on-surface-variant hover:text-on-surface'
      "
      @click="model = tab.value"
      @keydown="onKeydown($event, index)"
    >
      <MaterialIcon
        v-if="tab.icon"
        :name="tab.icon"
        :size="18"
        :class="model === tab.value ? 'text-secondary' : ''"
      />
      {{ tab.label }}
    </button>
  </div>
</template>
