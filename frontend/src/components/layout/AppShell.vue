<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { LayoutGrid } from 'lucide-vue-next';
import AppSidebar from '@/components/layout/AppSidebar.vue';
import AppHeader from '@/components/layout/AppHeader.vue';
import CommandFinder from '@/components/ui/CommandFinder.vue';
import AppearanceModal from '@/components/ui/AppearanceModal.vue';
import ToastContainer from '@/components/ui/ToastContainer.vue';
import { NAV_ITEMS } from '@/router/navigation';
import { usePermission } from '@/composables/usePermission';
import { useUiStore } from '@/stores/uiStore';
import { animateDirectionalSwap, animateShellMount, moveElasticPill } from '@/plugins/motion';

const route = useRoute();
const ui = useUiStore();
const { hasAnyPermission } = usePermission();

const shellRef = ref<HTMLElement | null>(null);
const routeStageRef = ref<HTMLElement | null>(null);
const tabbarRef = ref<HTMLElement | null>(null);
const tabPillRef = ref<HTMLElement | null>(null);
let tabObserver: ResizeObserver | null = null;
let prevNavOrder = Math.max(
  0,
  NAV_ITEMS.findIndex((item) => route.path.startsWith(item.to))
);

const mobilePrimaryItems = computed(() =>
  NAV_ITEMS.filter((item) => hasAnyPermission(item.permissions))
    .slice(0, 4)
    .map((item) => ({
      ...item,
      shortLabel:
        item.id === 'dashboard'
          ? 'Beranda'
          : item.id === 'transactions'
            ? 'Transaksi'
            : item.id === 'journals'
              ? 'Jurnal'
              : item.id === 'reports'
                ? 'Laporan'
                : item.label.split(' ')[0],
    }))
);

const activeNavId = computed(() => {
  const match = NAV_ITEMS.find((item) => route.path.startsWith(item.to));
  return match?.id ?? '';
});

function syncTabPill(animate = true) {
  const container = tabbarRef.value;
  if (!container) return;
  const activeEl = container.querySelector<HTMLElement>('[aria-current="page"]');
  moveElasticPill(tabPillRef.value, activeEl, { animate, radius: 18 });
}

watch(activeNavId, async () => {
  const nextOrder = Math.max(
    0,
    NAV_ITEMS.findIndex((item) => item.id === activeNavId.value)
  );
  const dir: 1 | -1 = nextOrder >= prevNavOrder ? 1 : -1;
  prevNavOrder = nextOrder;
  await nextTick();
  syncTabPill(true);
  animateDirectionalSwap(routeStageRef.value, dir);
});

onMounted(() => {
  if (shellRef.value) {
    animateShellMount(shellRef.value);
  }
  syncTabPill(false);
  if (typeof ResizeObserver !== 'undefined' && tabbarRef.value) {
    tabObserver = new ResizeObserver(() => syncTabPill(false));
    tabObserver.observe(tabbarRef.value);
  }
});

onUnmounted(() => {
  tabObserver?.disconnect();
});
</script>

<template>
  <div ref="shellRef" class="app-shell">
    <a
      href="#main-content"
      class="fixed -top-16 left-3 z-[100] px-3.5 py-2 rounded-xl bg-[var(--accent)] text-[var(--accent-ink)] text-[length:var(--fs-xs)] font-bold focus:top-3 transition-[top] duration-150"
    >
      Lewati ke konten utama
    </a>

    <!-- Mobile backdrop when sidebar drawer open -->
    <button
      v-if="ui.sidebarOpenMobile"
      type="button"
      aria-label="Tutup menu navigasi"
      class="fixed inset-0 z-40 bg-black/55 border-0 p-0 cursor-pointer min-[761px]:hidden"
      @click="ui.toggleMobileSidebar(false)"
    />

    <AppSidebar />

    <div class="flex flex-col min-w-0">
      <AppHeader />

      <main id="main-content" tabindex="-1" class="app-stage">
        <div ref="routeStageRef" class="app-content">
          <slot />
        </div>
      </main>
    </div>

    <!-- Mobile Bottom Tabbar (Embrix <=760px floating pill nav) -->
    <nav
      ref="tabbarRef"
      aria-label="Navigasi Cepat Seluler"
      class="mobile-tabbar side-scope"
    >
      <span ref="tabPillRef" class="tabbar__pill" aria-hidden="true" />
      <RouterLink
        v-for="item in mobilePrimaryItems"
        :key="item.id"
        :to="item.to"
        :aria-current="activeNavId === item.id ? 'page' : undefined"
        :class="[
          'relative z-[1] flex flex-col items-center justify-center gap-0.5 min-h-[50px] px-1 rounded-[18px] text-[length:var(--fs-xs)] font-semibold transition-colors duration-200',
          activeNavId === item.id
            ? 'text-[var(--accent-ink)]'
            : 'text-[var(--side-muted)] hover:text-[var(--side-ink)]',
        ]"
      >
        <component :is="item.icon" class="w-[18px] h-[18px] shrink-0" aria-hidden="true" />
        <span class="truncate max-w-full leading-none">{{ item.shortLabel }}</span>
      </RouterLink>

      <button
        type="button"
        aria-label="Semua modul navigasi"
        class="relative z-[1] flex flex-col items-center justify-center gap-0.5 min-h-[50px] px-1 rounded-[18px] text-[length:var(--fs-xs)] font-semibold text-[var(--side-muted)] hover:text-[var(--side-ink)] cursor-pointer transition-colors"
        @click="ui.toggleMobileSidebar(true)"
      >
        <LayoutGrid class="w-[18px] h-[18px] shrink-0" aria-hidden="true" />
        <span class="leading-none">Menu</span>
      </button>
    </nav>

    <CommandFinder v-model:open="ui.commandFinderOpen" />
    <AppearanceModal v-model:open="ui.appearanceOpen" />
    <ToastContainer />
  </div>
</template>
