<script setup>
import BrandLogo from './BrandLogo.vue'

const currentYear = new Date().getFullYear()

// Chỉ liệt kê chức năng có trong PROJECT_SCOPE.md
const features = [
  'Tải lên & tóm tắt tài liệu bằng AI',
  'Quiz trắc nghiệm tự chấm điểm',
  'Lộ trình & kế hoạch học cá nhân hóa',
  'Mục tiêu & thống kê tiến độ',
  'Chatbot hỏi đáp học tập',
]
</script>

<template>
  <!-- Footer Layout B, đã lược bỏ thông tin người/tổ chức không có thật -->
  <footer class="mt-auto w-full bg-surface-container-low">
    <div class="mx-auto max-w-7xl px-4 py-space-2xl sm:px-6 lg:px-8">
      <div class="grid grid-cols-1 gap-space-xl md:grid-cols-2 lg:grid-cols-3">
        <div class="flex flex-col gap-space-sm">
          <BrandLogo size="sm" />
          <p class="mt-space-xs font-body-sm text-body-sm text-on-surface-variant">
            Hệ thống hỗ trợ học tập cá nhân hóa ứng dụng trí tuệ nhân tạo dành cho sinh viên – sản
            phẩm đồ án tốt nghiệp.
          </p>
        </div>

        <div class="flex flex-col gap-space-sm">
          <h2 class="font-headline-sm text-headline-sm text-on-surface">Chức năng chính</h2>
          <ul class="flex flex-col gap-space-xs font-body-sm text-body-sm text-on-surface-variant">
            <li v-for="feature in features" :key="feature">{{ feature }}</li>
          </ul>
        </div>

        <div class="flex flex-col gap-space-sm">
          <h2 class="font-headline-sm text-headline-sm text-on-surface">Lưu ý về nội dung AI</h2>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            Bản tóm tắt, câu hỏi quiz và câu trả lời của chatbot do AI tạo có thể chưa chính xác.
            Hãy đối chiếu với tài liệu gốc trước khi sử dụng.
          </p>
        </div>
      </div>

      <div
        class="mt-space-2xl border-t border-outline-variant/30 pt-space-lg text-center font-body-sm text-body-sm text-on-surface-variant md:text-left"
      >
        © {{ currentYear }} EduAI LMS – Hệ thống hỗ trợ học tập cá nhân hóa ứng dụng trí tuệ nhân
        tạo.
      </div>
    </div>
  </footer>
</template>
