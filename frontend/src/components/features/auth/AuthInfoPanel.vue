<script setup>
import MaterialIcon from '@/components/base/MaterialIcon.vue'

// Thiết kế Stitch có thêm 3 chỉ số kỹ thuật (~120ms, 98.4%, 5.000+); đã lược bỏ vì không có thật.
const features = [
  {
    icon: 'auto_stories',
    iconClass: 'bg-secondary/30 text-secondary-fixed',
    title: 'Tóm tắt tài liệu bằng AI',
    description: 'Trích xuất ý chính và thuật ngữ quan trọng từ tài liệu học tập bạn tải lên.',
  },
  {
    icon: 'quiz',
    iconClass: 'bg-on-tertiary-container/30 text-tertiary-fixed',
    title: 'Sinh đề trắc nghiệm & chấm điểm tự động',
    description:
      'Tạo câu hỏi từ nội dung tài liệu, chấm điểm theo câu trả lời của bạn và giải thích phương án đúng.',
  },
  {
    icon: 'smart_toy',
    iconClass: 'bg-secondary-fixed/20 text-secondary-fixed',
    title: 'Trợ lý hỏi đáp học tập',
    description: 'Đặt câu hỏi về nội dung môn học và nhận giải thích theo ngữ cảnh tài liệu.',
  },
]
</script>

<template>
  <aside
    class="relative flex flex-col overflow-hidden rounded-xl bg-primary p-space-lg text-on-primary shadow-xl sm:p-space-xl"
    aria-label="Giới thiệu trợ lý học tập AI"
  >
    <div
      class="pointer-events-none absolute -right-24 -bottom-24 size-72 rounded-full bg-secondary/30 blur-3xl"
    />
    <div class="pointer-events-none absolute top-0 right-0 p-6 opacity-10">
      <MaterialIcon name="psychology" :size="140" />
    </div>

    <div class="relative mb-space-md flex items-center gap-2">
      <span
        class="flex items-center gap-1 rounded-full bg-secondary-container/40 px-space-sm py-1 font-label-sm text-label-sm font-semibold text-secondary-fixed uppercase"
      >
        <MaterialIcon name="neurology" :size="14" />
        Trợ lý học tập AI
      </span>
    </div>
    <h2
      class="relative mb-space-xs font-headline-lg text-headline-lg tracking-tight text-on-primary"
    >
      Trợ lý học tập thông minh bám sát tài liệu của bạn
    </h2>
    <p
      class="relative mb-space-lg font-body-md text-body-md leading-relaxed text-surface-container-highest"
    >
      Tóm tắt bài giảng, tạo câu hỏi trắc nghiệm từ chính tài liệu bạn tải lên và gợi ý lộ trình ôn
      tập dựa trên kết quả học tập.
    </p>

    <ul class="relative mb-space-lg flex flex-col gap-space-md">
      <li
        v-for="feature in features"
        :key="feature.title"
        class="flex items-start gap-space-sm rounded-lg bg-primary-container/50 p-space-sm transition-colors hover:bg-primary-container"
      >
        <span
          class="flex size-10 shrink-0 items-center justify-center rounded-lg"
          :class="feature.iconClass"
        >
          <MaterialIcon :name="feature.icon" :size="22" />
        </span>
        <span class="flex min-w-0 flex-col">
          <span class="font-headline-sm text-[16px] text-on-primary">{{ feature.title }}</span>
          <span class="mt-0.5 font-body-sm text-body-sm text-surface-container-high">
            {{ feature.description }}
          </span>
        </span>
      </li>
    </ul>

    <p
      class="relative mt-auto flex items-center gap-1.5 border-t border-outline/30 pt-space-md font-label-sm text-label-sm text-on-primary-container"
    >
      <span class="size-2 shrink-0 rounded-full bg-secondary-container" aria-hidden="true" />
      Nội dung do AI tạo luôn được ghi nhãn để bạn kiểm chứng với tài liệu gốc.
    </p>
  </aside>
</template>
