import { computed, ref } from 'vue'
import { defineStore } from 'pinia'

/**
 * Trạng thái phiên đăng nhập của sinh viên.
 * Sprint 0 mới chỉ có khung state; đăng nhập/đăng ký thật qua Laravel API được làm ở Sprint 1.
 */
export const useAuthStore = defineStore('auth', () => {
  const user = ref(null)

  const isAuthenticated = computed(() => user.value !== null)

  function clearSession() {
    user.value = null
  }

  return { user, isAuthenticated, clearSession }
})
