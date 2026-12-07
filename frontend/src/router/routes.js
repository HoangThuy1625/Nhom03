/**
 * meta.layout: 'public' (Layout B) | 'app' (Layout A – sidebar) | 'auto' (A khi đã đăng nhập, B khi chưa)
 * meta.requiresAuth: cần đăng nhập (xem router/guards.js).
 * meta.role: 'student' | 'admin' – chỉ vai trò này được vào; vai trò khác → trang 403.
 *   Chỉ là lớp điều hướng giao diện: mọi API đều được backend kiểm tra quyền.
 * meta.guestOnly: chỉ dành cho khách; người đã đăng nhập được chuyển về trang chính theo vai trò.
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
  {
    path: '/forgot-password',
    name: 'forgot-password',
    component: () => import('@/pages/auth/ForgotPasswordPage.vue'),
    meta: { layout: 'public', guestOnly: true, title: 'Quên mật khẩu' },
  },
  {
    path: '/reset-password',
    name: 'reset-password',
    component: () => import('@/pages/auth/ResetPasswordPage.vue'),
    // hashCarriesData: fragment mang token đặt lại mật khẩu, không phải id phần tử để cuộn tới
    meta: { layout: 'public', guestOnly: true, title: 'Đặt lại mật khẩu', hashCarriesData: true },
  },
  {
    path: '/403',
    name: 'forbidden',
    component: () => import('@/pages/ForbiddenPage.vue'),
    meta: { layout: 'auto', title: 'Không có quyền truy cập' },
  },
]

// Khu vực sinh viên
const appRoutes = [
  {
    path: '/dashboard',
    name: 'dashboard',
    component: () => import('@/pages/dashboard/DashboardPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Tổng quan' },
  },
  // P0.2 – khóa học của sinh viên (API /student/courses; backend kiểm tra role:student + CoursePolicy)
  {
    path: '/courses',
    name: 'courses',
    component: () => import('@/pages/courses/CourseCatalogPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Khóa học' },
  },
  {
    path: '/courses/:id(\\d+)',
    name: 'course-detail',
    component: () => import('@/pages/courses/CourseDetailPage.vue'),
    props: true,
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Chi tiết khóa học' },
  },
  // S3 – trình đọc nội dung đã trích xuất (backend: đăng ký của chính mình + CourseDocumentPolicy)
  {
    path: '/courses/:id(\\d+)/materials/:documentId(\\d+)',
    name: 'course-material',
    component: () => import('@/pages/courses/MaterialReaderPage.vue'),
    props: true,
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Đọc học liệu' },
  },
  // P0.3-1 – làm quiz của khóa học (backend: đăng ký của chính mình + quiz đã duyệt liên kết với khóa học)
  {
    path: '/courses/:id(\\d+)/quizzes/:quizId(\\d+)',
    name: 'course-quiz',
    component: () => import('@/pages/courses/QuizTakePage.vue'),
    props: true,
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Làm quiz' },
  },
  {
    path: '/my-courses',
    name: 'my-courses',
    component: () => import('@/pages/courses/MyCoursesPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Khóa học của tôi' },
  },
  // P0.3-3C – chứng chỉ của chính sinh viên (API /student/certificates; backend kiểm tra role:student + CertificatePolicy)
  {
    path: '/certificates',
    name: 'certificates',
    component: () => import('@/pages/certificates/MyCertificatesPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Chứng chỉ của tôi' },
  },
  {
    path: '/certificates/:id(\\d+)',
    name: 'certificate-view',
    component: () => import('@/pages/certificates/CertificateViewPage.vue'),
    props: true,
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Chứng chỉ' },
  },
  {
    path: '/subjects',
    name: 'subjects',
    component: () => import('@/pages/subjects/SubjectsPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Môn học của tôi' },
  },
  {
    path: '/documents',
    name: 'documents',
    component: () => import('@/pages/documents/DocumentsPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Tài liệu & Tóm tắt AI' },
  },
  {
    path: '/documents/:id(\\d+)',
    name: 'document-detail',
    component: () => import('@/pages/documents/DocumentDetailPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Chi tiết tài liệu' },
  },
  {
    path: '/quizzes',
    name: 'quizzes',
    component: () => import('@/pages/quizzes/QuizzesPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Luyện tập Quiz AI' },
  },
  // QUIZ-CÁ-NHÂN C3 – làm/xem lại quiz cá nhân (backend: role:student + chỉ người tạo quiz)
  {
    path: '/quizzes/:quizId(\\d+)',
    name: 'personal-quiz',
    component: () => import('@/pages/quizzes/PersonalQuizTakePage.vue'),
    props: true,
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Làm quiz cá nhân' },
  },
  {
    path: '/quizzes/:quizId(\\d+)/submissions/:submissionId(\\d+)',
    name: 'personal-quiz-review',
    component: () => import('@/pages/quizzes/PersonalQuizReviewPage.vue'),
    props: true,
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Xem lại bài làm' },
  },
  {
    path: '/roadmap',
    name: 'roadmap',
    component: () => import('@/pages/roadmap/RoadmapPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Lộ trình cá nhân hóa' },
  },
  {
    path: '/analytics',
    name: 'analytics',
    component: () => import('@/pages/analytics/AnalyticsPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Thống kê & Mục tiêu' },
  },
  {
    path: '/chat',
    name: 'chat',
    component: () => import('@/pages/chat/ChatPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'student', title: 'Trợ lý AI' },
  },
]

// Khu vực quản trị viên
const adminRoutes = [
  {
    path: '/admin',
    name: 'admin-home',
    component: () => import('@/pages/admin/AdminHomePage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'admin', title: 'Tổng quan quản trị' },
  },
  // P0.2 – quản lý khóa học (API P0.2b; backend vẫn kiểm tra role:admin + CoursePolicy ở mọi request)
  {
    path: '/admin/courses',
    name: 'admin-courses',
    component: () => import('@/pages/admin/courses/AdminCoursesPage.vue'),
    meta: { layout: 'app', requiresAuth: true, role: 'admin', title: 'Quản lý khóa học' },
  },
  {
    path: '/admin/courses/new',
    name: 'admin-course-create',
    component: () => import('@/pages/admin/courses/AdminCourseFormPage.vue'),
    props: { mode: 'create' },
    meta: { layout: 'app', requiresAuth: true, role: 'admin', title: 'Tạo khóa học' },
  },
  {
    path: '/admin/courses/:id(\\d+)',
    name: 'admin-course-detail',
    component: () => import('@/pages/admin/courses/AdminCourseDetailPage.vue'),
    props: true,
    meta: { layout: 'app', requiresAuth: true, role: 'admin', title: 'Chi tiết khóa học' },
  },
  {
    path: '/admin/courses/:id(\\d+)/edit',
    name: 'admin-course-edit',
    component: () => import('@/pages/admin/courses/AdminCourseFormPage.vue'),
    props: (route) => ({ mode: 'edit', id: route.params.id }),
    meta: { layout: 'app', requiresAuth: true, role: 'admin', title: 'Chỉnh sửa khóa học' },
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
  ...adminRoutes,
  ...devRoutes,
  {
    path: '/:pathMatch(.*)*',
    name: 'not-found',
    component: () => import('@/pages/NotFoundPage.vue'),
    meta: { layout: 'public', title: 'Không tìm thấy trang' },
  },
]
