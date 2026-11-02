<script setup>
import BaseButton from '@/components/base/BaseButton.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import MockDataBadge from '@/components/base/MockDataBadge.vue'
import { landingPreview } from '@/mocks/landingPreview'

// Thiết kế Stitch có hàng 4 chỉ số (5.000+ sinh viên, 98.4%...) – đã lược bỏ vì không có thật.
</script>

<template>
  <section class="relative w-full overflow-hidden bg-background py-space-2xl md:py-32">
    <div
      class="pointer-events-none absolute -top-24 left-1/2 h-[360px] w-[720px] -translate-x-1/2 rounded-full bg-secondary/10 opacity-70 blur-3xl"
    />
    <div
      class="pointer-events-none absolute top-1/3 -right-24 size-96 rounded-full bg-secondary-fixed/30 blur-3xl"
    />

    <div class="relative z-10 mx-auto max-w-7xl px-margin-mobile md:px-margin">
      <div class="grid grid-cols-1 items-center gap-gutter-lg lg:grid-cols-12">
        <div class="flex flex-col gap-space-lg lg:col-span-7">
          <div
            class="inline-flex w-max max-w-full items-center gap-space-xs rounded-full bg-secondary-fixed px-3.5 py-1.5 text-on-secondary-fixed shadow-sm"
          >
            <MaterialIcon name="auto_awesome" :size="18" class="text-secondary" />
            <span class="font-label-sm text-label-sm font-semibold tracking-wider uppercase">
              Học tập cá nhân hóa ứng dụng trí tuệ nhân tạo
            </span>
          </div>

          <h1
            class="font-display-lg-mobile text-display-lg-mobile tracking-tight text-primary md:font-display-lg md:text-display-lg"
          >
            Học Tập Thông Minh Hơn, <br class="hidden sm:inline" />
            <span class="text-secondary">Cá Nhân Hóa Từng Bài Học</span> Cùng AI
          </h1>

          <p class="max-w-2xl font-body-lg text-body-lg leading-relaxed text-on-surface-variant">
            Tải lên tài liệu học tập, nhận bản tóm tắt do AI tạo, luyện quiz trắc nghiệm được chấm
            điểm tự động và nhận lộ trình ôn tập dựa trên kết quả của chính bạn.
          </p>

          <div class="flex flex-wrap items-center gap-space-md pt-space-xs">
            <BaseButton :to="{ name: 'register' }" size="lg" icon-right="arrow_forward">
              Bắt đầu học ngay
            </BaseButton>
            <BaseButton
              :to="{ name: 'landing', hash: '#tinh-nang' }"
              variant="secondary"
              size="lg"
              icon-left="smart_toy"
            >
              Khám phá tính năng AI
            </BaseButton>
          </div>
        </div>

        <!-- Khung minh họa quy trình AI – nội dung là dữ liệu mẫu -->
        <div class="relative lg:col-span-5">
          <figure
            class="relative overflow-hidden rounded-2xl bg-surface-container-lowest p-space-md shadow-xl"
            aria-label="Ví dụ minh họa cách AI tóm tắt tài liệu và tạo quiz"
          >
            <div class="mb-space-sm flex items-center justify-between gap-2 pb-space-sm">
              <div class="flex min-w-0 items-center gap-2">
                <span class="size-3 shrink-0 rounded-full bg-error/70" aria-hidden="true" />
                <span
                  class="size-3 shrink-0 rounded-full bg-tertiary-fixed-dim"
                  aria-hidden="true"
                />
                <span
                  class="size-3 shrink-0 rounded-full bg-secondary-fixed-dim"
                  aria-hidden="true"
                />
                <span class="ml-2 truncate font-label-sm text-label-sm text-on-surface-variant">
                  Ví dụ minh họa
                </span>
              </div>
              <MockDataBadge />
            </div>

            <div class="flex flex-col gap-space-md">
              <div
                class="flex items-start gap-space-sm rounded-xl bg-surface-container-low p-space-sm"
              >
                <div
                  class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-surface-container-highest text-primary"
                >
                  <MaterialIcon name="picture_as_pdf" :size="22" />
                </div>
                <div class="min-w-0 flex-1">
                  <div class="flex items-center justify-between gap-2">
                    <span class="truncate font-label-md text-label-md text-primary">
                      {{ landingPreview.document.fileName }}
                    </span>
                    <span class="shrink-0 font-label-sm text-label-sm text-secondary">
                      {{ landingPreview.document.pageCount }} trang
                    </span>
                  </div>
                  <p class="line-clamp-1 font-body-sm text-body-sm text-on-surface-variant">
                    {{ landingPreview.document.excerpt }}
                  </p>
                </div>
              </div>

              <div class="flex items-center justify-center gap-2 py-1" aria-hidden="true">
                <div class="h-0.5 flex-1 bg-surface-container-high" />
                <span
                  class="flex items-center gap-1 rounded-full bg-secondary px-2.5 py-0.5 font-label-sm text-label-sm text-on-secondary shadow-sm"
                >
                  <MaterialIcon name="bolt" :size="14" />
                  Tóm tắt AI &amp; Tạo quiz
                </span>
                <div class="h-0.5 flex-1 bg-surface-container-high" />
              </div>

              <div class="flex flex-col gap-2 rounded-xl bg-surface-container-high/60 p-space-md">
                <div class="flex items-center gap-2">
                  <MaterialIcon name="psychology" :size="20" class="text-secondary" />
                  <span class="font-label-md text-label-md text-primary"
                    >Tóm tắt AI (3 ý cốt lõi)</span
                  >
                </div>
                <ul class="flex flex-col gap-1.5 font-body-sm text-body-sm text-on-surface">
                  <li
                    v-for="point in landingPreview.summaryPoints"
                    :key="point"
                    class="flex items-start gap-2"
                  >
                    <MaterialIcon name="check_circle" :size="16" class="mt-1 text-secondary" />
                    <span>{{ point }}</span>
                  </li>
                </ul>
              </div>

              <div
                class="flex flex-col gap-2 rounded-xl bg-surface-container-lowest p-space-md shadow-sm"
              >
                <span
                  class="font-label-sm text-label-sm tracking-wide text-on-tertiary-container uppercase"
                >
                  Quiz kiểm tra nhanh
                </span>
                <p class="font-label-md text-label-md text-primary">
                  {{ landingPreview.quiz.question }}
                </p>
                <div class="mt-1 grid grid-cols-2 gap-2">
                  <div
                    v-for="option in landingPreview.quiz.options"
                    :key="option.label"
                    class="flex items-center justify-between rounded-lg p-2 font-body-sm text-body-sm"
                    :class="
                      option.isCorrect
                        ? 'bg-secondary text-on-secondary'
                        : 'bg-surface-container-low text-on-surface-variant'
                    "
                  >
                    <span>{{ option.label }}</span>
                    <MaterialIcon v-if="option.isCorrect" name="verified" :size="16" />
                  </div>
                </div>
                <div
                  class="mt-1 flex items-center gap-1.5 rounded-lg bg-surface-container-high/40 p-2 font-body-sm text-body-sm text-on-surface-variant"
                >
                  <MaterialIcon name="info" :size="16" class="text-secondary" />
                  <span>{{ landingPreview.quiz.explanation }}</span>
                </div>
              </div>
            </div>
          </figure>
        </div>
      </div>
    </div>
  </section>
</template>
