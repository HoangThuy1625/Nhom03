<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import { useAuthStore } from '@/stores/auth'

const route = useRoute()
const authStore = useAuthStore()

// Thông báo vì sao sinh viên được đưa tới trang đăng nhập
const notice = computed(() => {
  if (route.query.reason === 'password_reset') {
    return {
      tone: 'success',
      text: 'Mật khẩu đã được đặt lại. Vui lòng đăng nhập bằng mật khẩu mới.',
    }
  }
  if (route.query.reason === 'session_expired') {
    return { tone: 'warning', text: 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.' }
  }
  if (authStore.sessionCheckFailed) {
    return {
      tone: 'warning',
      text: 'Chưa kiểm tra được phiên đăng nhập vì không kết nối được máy chủ.',
    }
  }
  if (route.query.redirect) {
    return { tone: 'info', text: 'Vui lòng đăng nhập để truy cập trang bạn yêu cầu.' }
  }
  return null
})
</script>

<template>
  <BaseAlert v-if="notice" :tone="notice.tone">{{ notice.text }}</BaseAlert>
</template>
