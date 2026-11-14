/**
 * meta.layout: 'public' (Layout B) | 'app' (Layout A – sidebar)
 * meta.requiresAuth: chỉ sinh viên đã đăng nhập (xem router/guards.js).
 * meta.guestOnly: chỉ dành cho khách; sinh viên đã đăng nhập được chuyển về /dashboard.
 * meta.title: tiêu đề tab trình duyệt và breadcrumb trên header.
 */
const publicRoutes = [
  {
    path: '/',
    name: 'landing',
    component: () => import('@/pages/LandingPage.vue'),
    meta: { layout: 'public', guestOnly: true, title: 'Trang chủ' },
  },
  {
    path: '/login',
    name: 'login',
    component: () => import('@/pages/auth/LoginPage.vue'),
    meta: { layout: 'public', guestOnly: true, title: 'Đăng nhập' },
  },
  {
    path: '/register',
    name: 'register',
    component: () => import('@/pages/auth/RegisterPage.vue'),
    meta: { layout: 'public', guestOnly: true, title: 'Đăng ký' },
  },
]

const appRoutes = [
  {
    path: '/dashboard',
    name: 'dashboard',
    component: () => import('@/pages/dashboard/DashboardPage.vue'),
    meta: { layout: 'app', requiresAuth: true, title: 'Tổng quan' },
  },
  {
    path: '/subjects',
    name: 'subjects',
    component: () => import('@/pages/subjects/SubjectsPage.vue'),
    meta: { layout: 'app', requiresAuth: true, title: 'Môn học của tôi' },
  },
  {
    path: '/documents',
    name: 'documents',
    component: () => import('@/pages/documents/DocumentsPage.vue'),
    meta: { layout: 'app', requiresAuth: true, title: 'Tài liệu & Tóm tắt AI' },
  },
  {
    path: '/documents/:id(\\d+)',
    name: 'document-detail',
    component: () => import('@/pages/documents/DocumentDetailPage.vue'),
    meta: { layout: 'app', requiresAuth: true, title: 'Chi tiết tài liệu' },
  },
  {
    path: '/quizzes',
    name: 'quizzes',
    component: () => import('@/pages/quizzes/QuizzesPage.vue'),
    meta: { layout: 'app', requiresAuth: true, title: 'Luyện tập Quiz AI' },
  },
  {
    path: '/roadmap',
    name: 'roadmap',
    component: () => import('@/pages/roadmap/RoadmapPage.vue'),
    meta: { layout: 'app', requiresAuth: true, title: 'Lộ trình cá nhân hóa' },
  },
  {
    path: '/analytics',
    name: 'analytics',
    component: () => import('@/pages/analytics/AnalyticsPage.vue'),
    meta: { layout: 'app', requiresAuth: true, title: 'Thống kê & Mục tiêu' },
  },
  {
    path: '/chat',
    name: 'chat',
    component: () => import('@/pages/chat/ChatPage.vue'),
    meta: { layout: 'app', requiresAuth: true, title: 'Trợ lý AI' },
  },
]

// Trang xem component dùng chung, chỉ có ở môi trường phát triển
const devRoutes = import.meta.env.DEV
  ? [
      {
        path: '/dev/ui-kit',
        name: 'ui-kit',
        component: () => import('@/pages/dev/UiKitPage.vue'),
        meta: { layout: 'app', title: 'UI Kit (dev)' },
      },
    ]
  : []

export default [
  ...publicRoutes,
  ...appRoutes,
  ...devRoutes,
  {
    path: '/:pathMatch(.*)*',
    name: 'not-found',
    component: () => import('@/pages/NotFoundPage.vue'),
    meta: { layout: 'public', title: 'Không tìm thấy trang' },
  },
]
