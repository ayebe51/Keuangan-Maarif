<script setup lang="ts">
import { useRouter } from 'vue-router';
import { ShieldAlert } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';

const router = useRouter();
</script>

<template>
  <div class="max-w-lg mx-auto py-12">
    <AppCard class="text-center">
      <div class="flex flex-col items-center py-4 space-y-3">
        <span class="w-14 h-14 rounded-2xl grid place-items-center bg-[var(--bad-soft)] text-[var(--bad)]">
          <ShieldAlert class="w-7 h-7" aria-hidden="true" />
        </span>
        <h1 class="text-xl font-bold text-[var(--ink)]">Akses Dibatasi (403)</h1>
        <p class="text-sm text-[var(--muted)]">
          Peran akun Anda tidak memiliki izin untuk membuka halaman ini. Silakan kembali atau hubungi Administrator Akuntansi.
        </p>
        <div class="pt-2 flex gap-2">
          <AppButton variant="secondary" @click="router.back()">Kembali</AppButton>
          <AppButton variant="primary" @click="router.push('/dashboard')">Ke Dashboard</AppButton>
        </div>
      </div>
    </AppCard>
  </div>
</template>
