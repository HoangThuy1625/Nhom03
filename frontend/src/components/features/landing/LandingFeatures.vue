<script setup>
import MaterialIcon from '@/components/base/MaterialIcon.vue'

// 4 thẻ tính năng theo Stitch, nội dung bám PROJECT_SCOPE.md
const features = [
  {
    icon: 'summarize',
    iconClass: 'bg-secondary-fixed text-secondary',
    tagClass: 'text-secondary',
    title: 'Tóm Tắt Tài Liệu Học Tập',
    description:
      'Tải lên giáo trình, slide bài giảng; AI trích xuất ý chính và thuật ngữ quan trọng để bạn ôn tập nhanh hơn.',
    tag: 'Nội dung AI có ghi nhãn',
  },
  {
    icon: 'quiz',
    iconClass: 'bg-surface-container-high text-primary',
    tagClass: 'text-primary',
    title: 'Quiz Trắc Nghiệm Tự Chấm',
    description:
      'Tạo câu hỏi trắc nghiệm từ chính tài liệu của bạn, chấm điểm theo câu trả lời thực tế và giải thích đáp án.',
    tag: 'Chấm điểm tự động',
  },
  {
    icon: 'route',
    iconClass: 'bg-tertiary-fixed text-tertiary-container',
    tagClass: 'text-on-tertiary-container',
    title: 'Lộ Trình & Kế Hoạch Học',
    description:
      'Gợi ý lộ trình và bài tập bổ sung dựa trên kết quả quiz; lập kế hoạch học theo môn và khoảng thời gian.',
    tag: 'Dựa trên kết quả quiz',
  },
  {
    icon: 'support_agent',
    iconClass: 'bg-primary-fixed text-primary',
    tagClass: 'text-secondary',
    title: 'Trợ Lý Hỏi Đáp Học Tập',
    description:
      'Đặt câu hỏi về nội dung môn học và nhận gợi ý hướng tiếp cận thay vì chỉ chép lời giải có sẵn.',
    tag: 'Hỏi đáp theo tài liệu',
  },
]
</script>

<template>
  <section id="tinh-nang" class="w-full scroll-mt-24 bg-surface-container-low py-space-2xl">
    <div class="mx-auto flex max-w-7xl flex-col gap-space-xl px-margin-mobile md:px-margin">
      <div class="flex max-w-2xl flex-col gap-space-xs">
        <span
          class="font-label-md text-label-md font-bold tracking-widest text-secondary uppercase"
        >
          Tính năng AI
        </span>
        <h2
          class="font-headline-xl-mobile text-headline-xl-mobile tracking-tight text-primary md:font-headline-xl md:text-headline-xl"
        >
          4 Trụ Cột Hỗ Trợ Tự Học Bằng AI
        </h2>
        <p class="font-body-md text-body-md text-on-surface-variant">
          Thiết kế cho sinh viên tự học: biến tài liệu thô thành bản tóm tắt, câu hỏi luyện tập và
          kế hoạch ôn tập phù hợp với năng lực hiện tại.
        </p>
      </div>

      <ul class="grid grid-cols-1 gap-gutter md:grid-cols-2 lg:grid-cols-4">
        <li
          v-for="feature in features"
          :key="feature.title"
          class="group flex flex-col justify-between rounded-2xl bg-surface-container-lowest p-space-lg shadow-sm transition-all duration-300 hover:shadow-xl"
        >
          <div class="flex flex-col gap-space-md">
            <div
              class="flex size-12 items-center justify-center rounded-xl transition-transform group-hover:scale-110"
              :class="feature.iconClass"
            >
              <MaterialIcon :name="feature.icon" :size="28" />
            </div>
            <div class="flex flex-col gap-1">
              <h3
                class="font-headline-sm text-headline-sm text-primary transition-colors group-hover:text-secondary"
              >
                {{ feature.title }}
              </h3>
              <p class="font-body-sm text-body-sm leading-relaxed text-on-surface-variant">
                {{ feature.description }}
              </p>
            </div>
          </div>
          <p class="pt-space-md font-label-md text-label-md" :class="feature.tagClass">
            {{ feature.tag }}
          </p>
        </li>
      </ul>
    </div>
  </section>
</template>
