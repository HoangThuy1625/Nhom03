<script setup>
import LandingAbout from '@/components/features/landing/LandingAbout.vue'
import LandingCta from '@/components/features/landing/LandingCta.vue'
import LandingFeatures from '@/components/features/landing/LandingFeatures.vue'
import LandingHero from '@/components/features/landing/LandingHero.vue'
import LandingSteps from '@/components/features/landing/LandingSteps.vue'
</script>

<template>
  <!-- Trang chủ trước đăng nhập (Stitch: trang_ch_eduai_lms_tr_c_ng_nh_p). Khối "Học phần sẵn sàng
       trải nghiệm" của Stitch bị lược bỏ vì danh mục khóa học nằm ngoài phạm vi đồ án. -->
  <div class="flex w-full flex-col">
    <LandingHero />
    <LandingFeatures />
    <LandingSteps />
    <LandingAbout />
    <LandingCta />
  </div>
</template>
