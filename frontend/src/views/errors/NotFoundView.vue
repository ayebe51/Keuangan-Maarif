<script setup lang="ts">
import { useRouter } from 'vue-router';
import { FileQuestion } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';

const router = useRouter();
</script>

<template>
  <div class="max-w-lg mx-auto py-12">
    <AppCard class="text-center">
      <div class="flex flex-col items-center py-4 space-y-3">
        <span class="w-14 h-14 rounded-2xl grid place-items-center bg-[var(--warn-soft)] text-[var(--warn)]">
          <FileQuestion class="w-7 h-7" aria-hidden="true" />
        </span>
        <h1 class="text-xl font-bold text-[var(--ink)]">Halaman Tidak Ditemukan (404)</h1>
        <p class="text-sm text-[var(--muted)]">
          Alamat yang Anda tuju tidak tersedia di Sistem Keuangan LP Ma'arif NU.
        </p>
        <div class="pt-2">
          <AppButton variant="primary" @click="router.push('/dashboard')">Kembali ke Dashboard</AppButton>
        </div>
      </div>
    </AppCard>
  </div>
</template>
