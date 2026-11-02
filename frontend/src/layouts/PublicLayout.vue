<script setup>
import AppFooter from '@/components/layout/AppFooter.vue'
import PublicHeader from '@/components/layout/PublicHeader.vue'
</script>

<template>
  <!-- Layout B: trang chủ công khai, đăng nhập, đăng ký -->
  <div class="flex min-h-screen flex-col bg-surface">
    <a
      href="#main-content"
      class="sr-only z-[100] rounded-lg bg-secondary px-space-md py-space-sm text-on-secondary focus:not-sr-only focus:fixed focus:top-2 focus:left-2"
    >
      Bỏ qua đến nội dung chính
    </a>
    <PublicHeader />
    <main id="main-content" class="flex-1 pt-20">
      <slot />
    </main>
    <AppFooter />
  </div>
</template>
