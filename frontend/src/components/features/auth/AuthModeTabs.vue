<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'

import MaterialIcon from '@/components/base/MaterialIcon.vue'

const route = useRoute()

// Giữ tham số ?redirect khi chuyển giữa đăng nhập và đăng ký
const tabs = computed(() =>
  [
    { name: 'login', label: 'Đăng nhập', icon: 'lock_open' },
    { name: 'register', label: 'Đăng ký sinh viên', icon: 'person_add' },
  ].map((tab) => ({
    ...tab,
    to: { name: tab.name, query: route.query.redirect ? { redirect: route.query.redirect } : {} },
  })),
)
</script>

<template>
  <!-- Tab Đăng nhập / Đăng ký trong thiết kế Stitch, mỗi tab là một route riêng -->
  <nav
    class="flex rounded-lg border border-outline-variant/20 bg-surface-container-low p-1"
    aria-label="Chọn đăng nhập hoặc đăng ký"
  >
    <RouterLink
      v-for="tab in tabs"
      :key="tab.name"
      :to="tab.to"
      class="flex flex-1 items-center justify-center gap-1.5 rounded-lg px-3 py-2 font-label-lg text-label-lg transition-all"
      :class="
        route.name === tab.name
          ? 'bg-surface-container-lowest text-on-surface shadow-sm'
          : 'text-on-surface-variant hover:text-on-surface'
      "
      :aria-current="route.name === tab.name ? 'page' : undefined"
    >
      <MaterialIcon
        :name="tab.icon"
        :size="18"
        :class="route.name === tab.name ? 'text-secondary' : ''"
      />
      <span class="font-semibold">{{ tab.label }}</span>
    </RouterLink>
  </nav>
</template>
