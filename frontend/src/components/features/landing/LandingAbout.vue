<script setup>
import MaterialIcon from '@/components/base/MaterialIcon.vue'

// Khối "Hồ sơ đồ án" của Stitch chứa tên người, điểm hội đồng 9.6/10 không có thật;
// thay bằng thông tin đề tài, công nghệ và nguyên tắc dữ liệu có trong PROJECT_SCOPE.md.
const techCards = [
  {
    icon: 'stacks',
    label: 'Công nghệ xây dựng',
    title: 'Vue 3 · Laravel · MySQL',
    description: 'Giao diện Vue 3, REST API Laravel, cơ sở dữ liệu MySQL',
  },
  {
    icon: 'dns',
    label: 'Xử lý trí tuệ nhân tạo',
    title: 'OpenAI API qua máy chủ',
    description: 'Khóa API chỉ nằm ở backend, không lộ trên trình duyệt',
  },
]

const principles = [
  'Dữ liệu học tập thuộc về đúng tài khoản sinh viên',
  'Điểm quiz tính từ câu trả lời thực tế',
  'Nội dung AI có thể kiểm chứng với tài liệu gốc',
]
</script>

<template>
  <section id="ve-de-tai" class="w-full scroll-mt-24 bg-background py-space-2xl">
    <div class="mx-auto max-w-7xl px-margin-mobile md:px-margin">
      <div
        class="relative overflow-hidden rounded-3xl bg-primary p-space-lg text-on-primary shadow-2xl sm:p-space-xl md:p-space-2xl"
      >
        <div
          class="pointer-events-none absolute -right-20 -bottom-20 size-96 rounded-full bg-secondary/30 blur-3xl"
        />
        <div class="relative z-10 grid grid-cols-1 items-center gap-gutter-lg lg:grid-cols-12">
          <div class="flex flex-col gap-space-md lg:col-span-8">
            <div
              class="inline-flex w-max max-w-full items-center gap-2 rounded-full bg-surface-container-highest/20 px-3 py-1 font-label-sm text-label-sm tracking-wider text-secondary-fixed uppercase"
            >
              <MaterialIcon name="verified" :size="18" />
              Đồ án tốt nghiệp
            </div>
            <h2
              class="font-headline-xl-mobile text-headline-xl-mobile text-on-primary md:font-headline-xl md:text-headline-xl"
            >
              Xây Dựng Hệ Thống Hỗ Trợ Học Tập Cá Nhân Hóa Ứng Dụng Trí Tuệ Nhân Tạo
            </h2>
            <p class="font-body-md text-body-md leading-relaxed text-primary-fixed-dim">
              Đề tài hướng tới việc giúp sinh viên tự học hiệu quả hơn: tài liệu được tóm tắt, câu
              hỏi luyện tập được tạo từ chính nội dung học, và kết quả học tập được dùng để gợi ý lộ
              trình phù hợp với từng người.
            </p>
            <div class="grid grid-cols-1 gap-space-md pt-space-sm sm:grid-cols-2">
              <div
                v-for="card in techCards"
                :key="card.title"
                class="flex items-start gap-3 rounded-2xl bg-surface-container-lowest/10 p-space-md backdrop-blur-sm"
              >
                <MaterialIcon :name="card.icon" :size="24" class="text-secondary-fixed" />
                <div>
                  <span class="block font-label-sm text-label-sm text-primary-fixed-dim">
                    {{ card.label }}
                  </span>
                  <span class="block font-headline-sm text-headline-sm text-on-primary">
                    {{ card.title }}
                  </span>
                  <span class="font-body-sm text-body-sm text-primary-fixed-dim">
                    {{ card.description }}
                  </span>
                </div>
              </div>
            </div>
          </div>

          <div class="flex flex-col items-center justify-center lg:col-span-4">
            <div
              class="flex w-full flex-col gap-space-sm rounded-2xl bg-surface-container-lowest/10 p-space-lg backdrop-blur-md sm:p-space-xl"
            >
              <span
                class="font-label-md text-label-md tracking-wider text-secondary-fixed uppercase"
              >
                Nguyên tắc dữ liệu
              </span>
              <ul class="flex flex-col gap-space-sm">
                <li
                  v-for="principle in principles"
                  :key="principle"
                  class="flex items-start gap-2 font-body-sm text-body-sm text-on-primary"
                >
                  <MaterialIcon name="check_circle" :size="18" class="mt-px text-secondary-fixed" />
                  <span>{{ principle }}</span>
                </li>
              </ul>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
