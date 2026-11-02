<script setup>
import SidebarNav from './SidebarNav.vue'
</script>

<template>
  <!-- Sidebar Layout A, cố định bên trái từ breakpoint lg; dưới lg dùng MobileNavDrawer -->
  <aside
    class="fixed top-16 bottom-0 left-0 z-40 hidden w-64 flex-col bg-surface-container-lowest py-space-md shadow-header lg:flex"
  >
    <SidebarNav />
  </aside>
</template>
