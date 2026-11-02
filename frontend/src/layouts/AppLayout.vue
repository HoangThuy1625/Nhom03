<script setup>
import { ref } from 'vue'

import AppHeader from '@/components/layout/AppHeader.vue'
import AppSidebar from '@/components/layout/AppSidebar.vue'
import MobileNavDrawer from '@/components/layout/MobileNavDrawer.vue'

const isNavOpen = ref(false)
</script>

<template>
  <!-- Layout A: khu vực sau đăng nhập – header cố định 64px, sidebar 256px từ breakpoint lg -->
  <div class="min-h-screen bg-surface">
    <a
      href="#main-content"
      class="sr-only z-[100] rounded-lg bg-secondary px-space-md py-space-sm text-on-secondary focus:not-sr-only focus:fixed focus:top-2 focus:left-2"
    >
      Bỏ qua đến nội dung chính
    </a>
    <AppHeader :is-nav-open="isNavOpen" @open-nav="isNavOpen = true" />
    <AppSidebar />
    <MobileNavDrawer v-model:open="isNavOpen" />

    <main id="main-content" class="min-h-screen pt-16 lg:pl-64">
      <div
        class="mx-auto w-full max-w-[1600px] px-margin-mobile py-space-lg md:px-margin-tablet lg:px-margin"
      >
        <slot />
      </div>
    </main>
  </div>
</template>
