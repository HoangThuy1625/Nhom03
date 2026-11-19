<script setup>
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import { useAuthStore } from '@/stores/auth'

const authStore = useAuthStore()
</script>

<template>
  <div class="mx-auto max-w-7xl px-4 py-space-2xl sm:px-6 lg:px-8">
    <EmptyState
      icon="block"
      title="Bạn không có quyền truy cập trang này"
      description="Trang bạn mở dành cho vai trò khác trong hệ thống. Hãy quay về trang chính của tài khoản."
    >
      <BaseButton
        v-if="authStore.isAuthenticated"
        :to="authStore.homeRoute"
        icon-right="arrow_forward"
      >
        Về trang chính của tôi
      </BaseButton>
      <template v-else>
        <BaseButton :to="{ name: 'landing' }" variant="secondary" icon-left="home">
          Về trang chủ
        </BaseButton>
        <BaseButton :to="{ name: 'login' }" icon-right="login">Đăng nhập</BaseButton>
      </template>
    </EmptyState>
  </div>
</template>
