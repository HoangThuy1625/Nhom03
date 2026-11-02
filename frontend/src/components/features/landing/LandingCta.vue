<script setup>
import BaseButton from '@/components/base/BaseButton.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'

const highlights = ['Dành riêng cho sinh viên tự học', 'Nội dung AI được ghi nhãn rõ ràng']
</script>

<template>
  <section class="w-full bg-background py-space-xl pb-space-2xl">
    <div class="mx-auto max-w-7xl px-margin-mobile md:px-margin">
      <div
        class="relative flex flex-col items-center gap-space-lg overflow-hidden rounded-3xl bg-gradient-to-r from-primary via-primary-container to-primary p-space-lg text-center shadow-xl sm:p-space-xl md:p-space-2xl"
      >
        <div
          class="flex size-16 items-center justify-center rounded-2xl bg-secondary text-on-secondary shadow-lg"
        >
          <MaterialIcon name="rocket_launch" :size="32" />
        </div>
        <div class="flex max-w-2xl flex-col gap-space-xs">
          <h2
            class="font-headline-xl-mobile text-headline-xl-mobile tracking-tight text-on-primary md:font-headline-xl md:text-headline-xl"
          >
            Sẵn Sàng Nâng Tầm Phương Pháp Học Tập Cùng AI?
          </h2>
          <p class="font-body-lg text-body-lg leading-relaxed text-primary-fixed-dim">
            Tạo tài khoản để bắt đầu tải tài liệu, luyện quiz và theo dõi tiến độ học tập của bạn.
          </p>
        </div>
        <div class="flex flex-wrap items-center justify-center gap-space-md pt-space-xs">
          <BaseButton :to="{ name: 'register' }" size="lg" icon-right="arrow_forward">
            Tạo tài khoản sinh viên
          </BaseButton>
          <RouterLink
            :to="{ name: 'login' }"
            class="flex h-12 items-center gap-space-xs rounded-lg bg-surface-container-lowest/10 px-space-lg font-label-lg text-label-lg text-on-primary transition-all hover:bg-surface-container-lowest/20"
          >
            <MaterialIcon name="login" :size="20" />
            Đăng nhập
          </RouterLink>
        </div>
        <ul
          class="flex flex-wrap items-center justify-center gap-x-space-lg gap-y-space-xs pt-space-sm font-label-sm text-label-sm text-primary-fixed-dim"
        >
          <li v-for="highlight in highlights" :key="highlight" class="flex items-center gap-1">
            <MaterialIcon name="check_circle" :size="16" class="text-secondary" />
            {{ highlight }}
          </li>
        </ul>
      </div>
    </div>
  </section>
</template>
