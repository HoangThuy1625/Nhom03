<script setup>
import { nextTick, ref, watch } from 'vue'
import { useRoute } from 'vue-router'

import MaterialIcon from '@/components/base/MaterialIcon.vue'
import { useOverlay } from '@/composables/useOverlay'
import { useAuthStore } from '@/stores/auth'

import BrandLogo from './BrandLogo.vue'
import SidebarNav from './SidebarNav.vue'

const isOpen = defineModel('open', { type: Boolean, default: false })

const route = useRoute()
const authStore = useAuthStore()
const closeButtonRef = ref(null)

function close() {
  isOpen.value = false
}

useOverlay(isOpen, close)

watch(() => route.fullPath, close)

watch(isOpen, async (open) => {
  if (!open) return
  await nextTick()
  closeButtonRef.value?.focus()
})
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition-opacity duration-200"
      enter-from-class="opacity-0"
      leave-active-class="transition-opacity duration-150"
      leave-to-class="opacity-0"
    >
      <div
        v-if="isOpen"
        class="fixed inset-0 z-[60] bg-primary/40 backdrop-blur-sm lg:hidden"
        aria-hidden="true"
        @click="close"
      />
    </Transition>
    <Transition
      enter-active-class="transition-transform duration-200 ease-out"
      enter-from-class="-translate-x-full"
      leave-active-class="transition-transform duration-150 ease-in"
      leave-to-class="-translate-x-full"
    >
      <aside
        v-if="isOpen"
        id="app-mobile-nav"
        class="fixed inset-y-0 left-0 z-[70] flex w-72 max-w-[85vw] flex-col bg-surface-container-lowest pb-space-md shadow-tier-3 lg:hidden"
        role="dialog"
        aria-modal="true"
        aria-label="Menu điều hướng"
      >
        <div class="flex h-16 items-center justify-between px-space-md">
          <BrandLogo :to="authStore.homeRoute" size="sm" />
          <button
            ref="closeButtonRef"
            type="button"
            class="flex size-10 items-center justify-center rounded-lg text-on-surface-variant hover:bg-surface-container-high hover:text-on-surface"
            aria-label="Đóng menu"
            @click="close"
          >
            <MaterialIcon name="close" :size="22" />
          </button>
        </div>
        <SidebarNav />
      </aside>
    </Transition>
  </Teleport>
</template>
