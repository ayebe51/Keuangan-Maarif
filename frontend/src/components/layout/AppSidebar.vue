<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Calendar, LogOut, Search, Shield, X } from 'lucide-vue-next';
import { NAV_ITEMS, BRAND_ICON, type NavItem } from '@/router/navigation';
import { usePermission } from '@/composables/usePermission';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';
import { useUiStore } from '@/stores/uiStore';
import { moveElasticPill, triggerIconBounce } from '@/plugins/motion';
import { formatRoleLabel } from '@/types/admin';

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const tenant = useTenantStore();
const ui = useUiStore();
const { hasAnyPermission } = usePermission();

const navContainerRef = ref<HTMLElement | null>(null);
const navPillRef = ref<HTMLElement | null>(null);
const railTooltip = ref<{ label: string; top: number; left: number } | null>(null);
let observer: ResizeObserver | null = null;

const visibleGroups = computed(() => {
  const groups: NavItem['group'][] = ['Utama', 'Subledger & Kontrol', 'Pelaporan', 'Administrasi'];
  return groups
    .map((group) => ({
      name: group,
      items: NAV_ITEMS.filter((item) => item.group === group && hasAnyPermission(item.permissions)),
    }))
    .filter((g) => g.items.length > 0);
});

const activeNavId = computed(() => {
  const match = NAV_ITEMS.find((item) => route.path.startsWith(item.to));
  return match?.id ?? '';
});

function syncNavPill(animate = true) {
  const container = navContainerRef.value;
  if (!container || !activeNavId.value) {
    moveElasticPill(navPillRef.value, null, { animate: false });
    return;
  }
  const activeEl = container.querySelector<HTMLElement>(`[data-nav-id="${activeNavId.value}"]`);
  moveElasticPill(navPillRef.value, activeEl, { animate, radius: 12 });
}

function showRailTooltip(e: Event, label: string) {
  if (typeof window === 'undefined' || window.innerWidth < 761 || window.innerWidth >= 1280) {
    return;
  }
  const rect = (e.currentTarget as HTMLElement).getBoundingClientRect();
  railTooltip.value = {
    label,
    top: rect.top + rect.height / 2,
    left: rect.right + 10,
  };
}

function hideRailTooltip() {
  railTooltip.value = null;
}

watch(activeNavId, async () => {
  await nextTick();
  syncNavPill(true);
});

onMounted(() => {
  syncNavPill(false);
  if (typeof ResizeObserver !== 'undefined' && navContainerRef.value) {
    observer = new ResizeObserver(() => syncNavPill(false));
    observer.observe(navContainerRef.value);
  }
  document.fonts?.ready?.then(() => syncNavPill(false));
});

onUnmounted(() => {
  observer?.disconnect();
});

async function handleLogout() {
  await auth.logout();
  tenant.reset();
  router.push('/login');
}
</script>

<template>
  <aside
    aria-label="Navigasi Utama"
    :class="[
      'side-nav side-scope select-none',
      ui.sidebarOpenMobile ? 'is-mobile-open' : '',
    ]"
  >
    <!-- Brand -->
    <div class="side__brand flex items-center justify-between gap-2 px-1 h-10">
      <RouterLink
        to="/dashboard"
        class="flex items-center gap-2.5 text-[var(--side-ink)] font-bold tracking-tight text-[length:var(--fs-lg)] leading-tight"
        @click="ui.toggleMobileSidebar(false)"
      >
        <span
          class="w-[34px] h-[34px] rounded-[10px] grid place-items-center bg-[var(--accent)] text-[var(--accent-ink)] shadow-[var(--glow)] shrink-0"
          aria-hidden="true"
        >
          <component :is="BRAND_ICON" class="w-[18px] h-[18px]" />
        </span>
        <span class="side__brand-text min-w-0">
          <span class="block text-[length:var(--fs-lg)] font-bold truncate">LP Ma'arif NU</span>
          <span class="block text-[length:var(--fs-xs)] font-semibold text-[var(--accent-on-side)] truncate">
            Sistem Keuangan PCNU
          </span>
        </span>
      </RouterLink>

      <button
        type="button"
        aria-label="Tutup menu"
        class="min-[761px]:hidden w-8 h-8 rounded-lg grid place-items-center text-[var(--side-muted)] hover:text-[var(--side-ink)] hover:bg-[var(--side-3)] cursor-pointer"
        @click="ui.toggleMobileSidebar(false)"
      >
        <X class="w-4 h-4" aria-hidden="true" />
      </button>
    </div>

    <!-- Command Finder Trigger (⌘K) -->
    <button
      type="button"
      class="side__search flex items-center gap-2.5 h-[40px] px-3 rounded-[12px] bg-[var(--side-3)] text-[var(--side-muted)] hover:text-[var(--side-ink)] hover:bg-[var(--side-2)] shadow-[inset_0_0_0_1px_var(--side-line)] text-[length:var(--fs-md)] font-medium cursor-pointer transition-colors"
      aria-label="Pencarian cepat navigasi (Ctrl+K)"
      @click="ui.openCommandFinder()"
      @mouseenter="(e) => showRailTooltip(e, 'Cari modul (Ctrl+K)')"
      @mouseleave="hideRailTooltip"
      @focus="(e) => showRailTooltip(e, 'Cari modul (Ctrl+K)')"
      @blur="hideRailTooltip"
    >
      <Search class="w-4 h-4 shrink-0" aria-hidden="true" />
      <span class="side__label flex-1 text-left">Cari modul...</span>
      <span class="side__keys inline-flex items-center gap-1" aria-hidden="true">
        <kbd class="px-1.5 h-5 grid place-items-center rounded bg-[var(--side-2)] text-[length:var(--fs-xs)] font-bold text-[var(--side-ink)]/80">
          Ctrl
        </kbd>
        <kbd class="px-1.5 h-5 grid place-items-center rounded bg-[var(--side-2)] text-[length:var(--fs-xs)] font-bold text-[var(--side-ink)]/80">
          K
        </kbd>
      </span>
    </button>

    <!-- Elastic Pill Navigation -->
    <nav ref="navContainerRef" aria-label="Menu Keuangan" class="relative flex flex-col gap-0.5 flex-1">
      <span
        ref="navPillRef"
        aria-hidden="true"
        class="absolute inset-0 pointer-events-none bg-[var(--side-2)] shadow-[inset_0_0_0_1px_var(--side-line),var(--glow)] opacity-0"
      />

      <template v-for="(group, gIdx) in visibleGroups" :key="group.name">
        <span v-if="gIdx > 0" class="side__group">
          {{ group.name }}
        </span>

        <RouterLink
          v-for="item in group.items"
          :key="item.id"
          :to="item.to"
          :data-nav-id="item.id"
          :title="item.label"
          :aria-current="activeNavId === item.id ? 'page' : undefined"
          class="side__item"
          @mouseenter="(e: MouseEvent) => showRailTooltip(e, item.label)"
          @mouseleave="hideRailTooltip"
          @focus="(e: FocusEvent) => showRailTooltip(e, item.label)"
          @blur="hideRailTooltip"
          @click="
            (e: MouseEvent) => {
              triggerIconBounce(e.currentTarget as HTMLElement);
              ui.toggleMobileSidebar(false);
            }
          "
        >
          <component
            :is="item.icon"
            class="side__ico w-[18px] h-[18px] shrink-0 transition-colors"
            aria-hidden="true"
          />
          <span class="side__label truncate">{{ item.label }}</span>
        </RouterLink>
      </template>

      <button
        type="button"
        title="Keluar"
        class="side__item mt-2 cursor-pointer"
        @mouseenter="(e) => showRailTooltip(e, 'Keluar')"
        @mouseleave="hideRailTooltip"
        @click="handleLogout"
      >
        <LogOut class="side__ico w-[18px] h-[18px] shrink-0" aria-hidden="true" />
        <span class="side__label">Keluar</span>
      </button>
    </nav>

    <!-- Fiscal Period & Tenant Context Widget -->
    <div
      class="promo mt-auto rounded-[16px] bg-[var(--side-2)] p-3.5 shadow-[inset_0_0_0_1px_var(--side-line)] space-y-2"
    >
      <div class="flex items-center justify-between gap-2 text-[length:var(--fs-xs)] font-semibold text-[var(--side-ink)]">
        <span class="inline-flex items-center gap-1.5">
          <Calendar class="w-3.5 h-3.5 text-[var(--accent-on-side)] shrink-0" aria-hidden="true" />
          <span class="promo__body">Periode Aktif</span>
        </span>
        <span
          class="promo__body px-2 py-0.5 rounded-full text-[length:var(--fs-xs)] font-bold uppercase tracking-wide bg-[color-mix(in_srgb,var(--live)_18%,transparent)] text-[var(--live)]"
        >
          {{ tenant.activePeriod?.status ?? 'OPEN' }}
        </span>
      </div>
      <p class="promo__body text-[length:var(--fs-xs)] text-[var(--side-muted)] leading-snug">
        {{ tenant.activePeriod?.name ?? 'Sesuai konteks organisasi' }}
      </p>
      <div class="promo__meta pt-1.5 border-t border-[var(--side-line)] flex items-center gap-1.5 text-[length:var(--fs-xs)] text-[var(--side-muted)]">
        <Shield class="w-3.5 h-3.5 text-[var(--accent-on-side)] shrink-0" aria-hidden="true" />
        <span class="truncate">{{ formatRoleLabel(auth.roles[0]) }}</span>
      </div>
    </div>

    <!-- Tablet Collapsed Rail Tooltip -->
    <div
      v-if="railTooltip"
      role="tooltip"
      class="embrix-tip -translate-y-1/2"
      :style="{ top: `${railTooltip.top}px`, left: `${railTooltip.left}px` }"
    >
      {{ railTooltip.label }}
    </div>
  </aside>
</template>
