<script setup lang="ts">
import { AlertTriangle, CheckCircle2, Info, X, XCircle } from 'lucide-vue-next';
import { useAutoAnimate } from '@formkit/auto-animate/vue';
import { useNotificationStore } from '@/stores/notificationStore';

const store = useNotificationStore();
const [listRef] = useAutoAnimate({ duration: 220 });
</script>

<template>
  <div
    ref="listRef"
    aria-live="polite"
    class="fixed bottom-5 max-[760px]:bottom-24 left-1/2 -translate-x-1/2 z-[90] flex flex-col gap-2 w-[min(460px,calc(100vw-24px))] pointer-events-none"
  >
    <div
      v-for="toast in store.toasts"
      :key="toast.id"
      role="status"
      class="pointer-events-auto flex items-center gap-3 px-4 py-3 rounded-[14px] bg-[var(--tip)] text-[var(--tip-ink)] shadow-[var(--shadow-lg)] ring-1 ring-inset ring-[var(--line-2)] text-[length:var(--fs-md)] font-semibold"
    >
      <CheckCircle2
        v-if="toast.tone === 'good'"
        class="w-[18px] h-[18px] text-[var(--live)] shrink-0"
        aria-hidden="true"
      />
      <AlertTriangle
        v-else-if="toast.tone === 'warn'"
        class="w-[18px] h-[18px] text-[var(--warn)] shrink-0"
        aria-hidden="true"
      />
      <XCircle
        v-else-if="toast.tone === 'bad'"
        class="w-[18px] h-[18px] text-[var(--bad)] shrink-0"
        aria-hidden="true"
      />
      <Info v-else class="w-[18px] h-[18px] text-[var(--info)] shrink-0" aria-hidden="true" />

      <span class="flex-1 min-w-0">{{ toast.message }}</span>

      <button
        type="button"
        aria-label="Tutup notifikasi"
        class="w-7 h-7 rounded-lg grid place-items-center bg-[color-mix(in_srgb,var(--tip-ink)_12%,transparent)] hover:bg-[color-mix(in_srgb,var(--tip-ink)_22%,transparent)] text-[var(--tip-ink)] shrink-0 cursor-pointer transition-colors"
        @click="store.dismiss(toast.id)"
      >
        <X class="w-3.5 h-3.5" aria-hidden="true" />
      </button>
    </div>
  </div>
</template>
