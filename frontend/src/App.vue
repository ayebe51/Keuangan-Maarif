<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import AppShell from '@/components/layout/AppShell.vue';
import ToastContainer from '@/components/ui/ToastContainer.vue';
import { useAuthStore } from '@/stores/authStore';

const route = useRoute();
const auth = useAuthStore();
const useShell = computed(() => !route.meta.guestOnly && (!route.meta.publicPwa || auth.isAuthenticated));
</script>

<template>
  <AppShell v-if="useShell">
    <RouterView />
  </AppShell>
  <main v-else-if="route.meta.publicPwa" class="min-h-dvh bg-[var(--bg)] px-4 py-5 text-[var(--ink)]">
    <RouterView />
    <ToastContainer />
  </main>
  <template v-else>
    <RouterView />
    <ToastContainer />
  </template>
</template>
