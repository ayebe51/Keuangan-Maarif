<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import AppShell from '@/components/layout/AppShell.vue';
import ToastContainer from '@/components/ui/ToastContainer.vue';

const route = useRoute();
const useShell = computed(() => !route.meta.guestOnly);
</script>

<template>
  <AppShell v-if="useShell">
    <RouterView />
  </AppShell>
  <template v-else>
    <RouterView />
    <ToastContainer />
  </template>
</template>
