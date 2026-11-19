<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'

import AppLayout from '@/layouts/AppLayout.vue'
import PublicLayout from '@/layouts/PublicLayout.vue'
import { useAuthStore } from '@/stores/auth'

const route = useRoute()
const authStore = useAuthStore()

// Layout B (thanh menu ngang) cho trang công khai, Layout A (sidebar) cho khu vực sau đăng nhập.
// 'auto' (vd: trang 403): Layout A khi đã đăng nhập để vẫn có menu theo vai trò và nút đăng xuất.
const layoutComponent = computed(() => {
  const layout =
    route.meta.layout === 'auto'
      ? authStore.isAuthenticated
        ? 'app'
        : 'public'
      : route.meta.layout
  return layout === 'app' ? AppLayout : PublicLayout
})
</script>

<template>
  <component :is="layoutComponent">
    <RouterView />
  </component>
</template>
