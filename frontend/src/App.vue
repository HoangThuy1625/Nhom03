<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'

import AppLayout from '@/layouts/AppLayout.vue'
import PublicLayout from '@/layouts/PublicLayout.vue'

const route = useRoute()

// Layout B (thanh menu ngang) cho trang công khai, Layout A (sidebar) cho khu vực sau đăng nhập
const layoutComponent = computed(() => (route.meta.layout === 'app' ? AppLayout : PublicLayout))
</script>

<template>
  <component :is="layoutComponent">
    <RouterView />
  </component>
</template>
