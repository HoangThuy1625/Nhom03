import './assets/styles/main.css'

import { createApp } from 'vue'
import { createPinia } from 'pinia'

import App from './App.vue'
import router from './router'
import { onUnauthorized } from './services/http'
import { useAuthStore } from './stores/auth'

const app = createApp(App)

app.use(createPinia())

// Server báo phiên hết hạn ở một request bất kỳ → xóa phiên phía trình duyệt và yêu cầu đăng nhập lại
onUnauthorized(() => {
  const currentRoute = router.currentRoute.value
  useAuthStore().clearSession()
  if (currentRoute.meta.requiresAuth) {
    router.push({
      name: 'login',
      query: { redirect: currentRoute.fullPath, reason: 'session_expired' },
    })
  }
})

app.use(router)

app.mount('#app')
