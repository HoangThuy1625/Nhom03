<script setup>
import { nextTick, ref, useId, watch } from 'vue'

import { useOverlay } from '@/composables/useOverlay'

import MaterialIcon from './MaterialIcon.vue'

const isOpen = defineModel('open', { type: Boolean, default: false })

defineProps({
  title: { type: String, required: true },
})

const titleId = useId()
const panelRef = ref(null)
let previouslyFocused = null

function close() {
  isOpen.value = false
}

useOverlay(isOpen, close)

watch(isOpen, async (open) => {
  if (open) {
    previouslyFocused = document.activeElement
    await nextTick()
    panelRef.value?.focus()
  } else {
    previouslyFocused?.focus?.()
  }
})
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200 ease-out"
      enter-from-class="opacity-0"
      leave-active-class="transition duration-150 ease-in"
      leave-to-class="opacity-0"
    >
      <div
        v-if="isOpen"
        class="fixed inset-0 z-[60] flex items-end justify-center bg-primary/40 p-0 backdrop-blur-sm sm:items-center sm:p-space-md"
        @click.self="close"
      >
        <!-- Tầng 3 (DESIGN.md): nền kính mờ, viền tím nhạt, bo góc lớn -->
        <div
          ref="panelRef"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          tabindex="-1"
          class="max-h-[90vh] w-full overflow-y-auto rounded-t-3xl border border-ai-accent/20 bg-white/95 p-space-lg shadow-tier-3 backdrop-blur-md focus:outline-none sm:max-w-lg sm:rounded-3xl"
        >
          <div class="mb-space-md flex items-start justify-between gap-space-md">
            <h2 :id="titleId" class="font-headline-md text-headline-md text-on-surface">
              {{ title }}
            </h2>
            <button
              type="button"
              class="rounded-lg p-1 text-on-surface-variant transition-colors hover:bg-surface-container-high hover:text-on-surface"
              aria-label="Đóng hộp thoại"
              @click="close"
            >
              <MaterialIcon name="close" :size="22" />
            </button>
          </div>
          <slot />
          <div
            v-if="$slots.footer"
            class="mt-space-lg flex flex-col-reverse gap-space-sm sm:flex-row sm:justify-end"
          >
            <slot name="footer" />
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
