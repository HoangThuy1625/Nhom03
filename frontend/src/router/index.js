import { createRouter, createWebHistory } from 'vue-router'

import { installAuthGuard } from './guards'
import routes from './routes'

const APP_NAME = 'EduAI LMS'
const ANCHOR_HASH_PATTERN = /^#[A-Za-z][\w-]*$/

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes,
  scrollBehavior(to, from, savedPosition) {
    if (savedPosition) return savedPosition
    // Chỉ cuộn tới hash có dạng id phần tử (#tinh-nang). Fragment mang dữ liệu (#token=... của trang đặt
    // lại mật khẩu) bị bỏ qua, để Vue Router không đưa nó vào cảnh báo "Couldn't find element" trên console.
    if (!to.meta.hashCarriesData && ANCHOR_HASH_PATTERN.test(to.hash)) {
      return { el: to.hash, top: 96 }
    }
    return { top: 0 }
  },
})

installAuthGuard(router)

router.afterEach((to) => {
  document.title = to.meta.title ? `${to.meta.title} · ${APP_NAME}` : APP_NAME
})

export default router
