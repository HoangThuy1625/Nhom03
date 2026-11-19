<script setup>
import { computed } from 'vue'

import MaterialIcon from '@/components/base/MaterialIcon.vue'
import { adminNavItems, appNavItems } from '@/config/navigation'
import { useAuthStore } from '@/stores/auth'

const authStore = useAuthStore()

// Menu theo vai trò – chỉ để điều hướng; quyền thật sự do router guard và backend kiểm tra
const navItems = computed(() => (authStore.isAdmin ? adminNavItems : appNavItems))
</script>

<template>
  <!-- Danh sách menu Layout A – dùng chung cho sidebar desktop và drawer mobile -->
  <nav class="flex flex-1 flex-col overflow-y-auto px-space-sm" aria-label="Điều hướng ứng dụng">
    <p
      class="mb-space-xs px-space-md font-label-sm text-label-sm tracking-wider text-outline uppercase"
    >
      Trình điều khiển
    </p>
    <ul class="flex flex-col gap-1">
      <li v-for="item in navItems" :key="item.name">
        <RouterLink
          :to="{ name: item.name }"
          class="flex items-center gap-space-sm rounded-xl px-space-md py-space-sm font-label-lg text-label-lg text-on-surface-variant transition-all hover:bg-surface-container hover:text-on-surface"
          active-class="bg-primary-container! text-on-primary-container! font-bold"
        >
          <MaterialIcon :name="item.icon" :size="20" />
          <span>{{ item.label }}</span>
        </RouterLink>
      </li>
    </ul>
  </nav>

  <!-- Thẻ "Trợ lý AI 24/7" cuối sidebar → trang chatbot (chỉ dành cho sinh viên) -->
  <div v-if="!authStore.isAdmin" class="mt-auto px-space-md pt-space-sm">
    <div class="rounded-xl bg-surface-container-low p-space-md">
      <div
        class="mb-1 flex items-center gap-space-xs font-headline-sm text-headline-sm text-secondary"
      >
        <MaterialIcon name="smart_toy" :size="18" />
        <span>Trợ lý AI</span>
      </div>
      <p class="mb-space-sm font-body-sm text-body-sm text-on-surface-variant">
        Hỏi đáp kiến thức dựa trên tài liệu học tập của bạn.
      </p>
      <RouterLink
        :to="{ name: 'chat' }"
        class="block w-full rounded-lg bg-surface-container-highest px-space-sm py-1.5 text-center font-label-md text-label-md font-semibold text-on-surface transition-all hover:bg-secondary hover:text-on-secondary"
      >
        Mở Chat AI
      </RouterLink>
    </div>
  </div>
</template>
