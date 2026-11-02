<script setup>
import MaterialIcon from '@/components/base/MaterialIcon.vue'

// Stitch dùng ảnh minh họa từ máy chủ Google (không ổn định, không có bản quyền rõ ràng);
// thay bằng khối icon cùng kích thước và nền.
const steps = [
  {
    icon: 'upload_file',
    title: 'Tải Lên Tài Liệu Môn Học',
    description:
      'Tải giáo trình, slide hoặc tài liệu bài giảng và sắp xếp theo từng môn học của bạn.',
  },
  {
    icon: 'auto_awesome',
    title: 'AI Tóm Tắt & Tạo Quiz',
    description:
      'Hệ thống tạo bản tóm tắt và câu hỏi trắc nghiệm từ nội dung tài liệu; bạn luôn kiểm chứng được với bản gốc.',
  },
  {
    icon: 'alt_route',
    title: 'Học Theo Lộ Trình Riêng',
    description:
      'Làm quiz, xem kết quả và nhận lộ trình, bài tập bổ sung cho phần kiến thức còn yếu.',
  },
]
</script>

<template>
  <section id="quy-trinh" class="w-full scroll-mt-24 bg-background py-space-2xl">
    <div class="mx-auto flex max-w-7xl flex-col gap-space-xl px-margin-mobile md:px-margin">
      <div class="mx-auto flex max-w-2xl flex-col gap-space-xs text-center">
        <span
          class="font-label-md text-label-md font-bold tracking-widest text-secondary uppercase"
        >
          Quy trình học tập
        </span>
        <h2
          class="font-headline-xl-mobile text-headline-xl-mobile tracking-tight text-primary md:font-headline-xl md:text-headline-xl"
        >
          3 Bước Học Tập Hiệu Quả Hơn
        </h2>
        <p class="font-body-md text-body-md text-on-surface-variant">
          Từ tài liệu thô tới khi nắm vững kiến thức, mọi bước đều diễn ra trong một không gian học
          tập của riêng bạn.
        </p>
      </div>

      <ol class="relative grid grid-cols-1 gap-gutter-lg md:grid-cols-3">
        <li
          v-for="(step, index) in steps"
          :key="step.title"
          class="relative z-10 flex flex-col gap-space-md rounded-2xl bg-surface-container-lowest p-space-lg shadow-sm"
        >
          <div
            class="flex size-10 items-center justify-center rounded-full bg-secondary font-headline-sm text-headline-sm text-on-secondary"
            aria-hidden="true"
          >
            {{ index + 1 }}
          </div>
          <div
            class="relative flex h-44 items-center justify-center overflow-hidden rounded-xl bg-surface-container-high"
            aria-hidden="true"
          >
            <div
              class="absolute inset-0 bg-gradient-to-br from-secondary-fixed/70 via-surface-container-high to-surface-container-highest"
            />
            <div
              class="relative flex size-20 items-center justify-center rounded-2xl bg-surface-container-lowest text-secondary shadow-tier-2"
            >
              <MaterialIcon :name="step.icon" :size="40" />
            </div>
          </div>
          <div class="flex flex-col gap-1">
            <h3 class="font-headline-sm text-headline-sm text-primary">
              <span class="sr-only">Bước {{ index + 1 }}: </span>{{ step.title }}
            </h3>
            <p class="font-body-sm text-body-sm leading-relaxed text-on-surface-variant">
              {{ step.description }}
            </p>
          </div>
        </li>
      </ol>
    </div>
  </section>
</template>
