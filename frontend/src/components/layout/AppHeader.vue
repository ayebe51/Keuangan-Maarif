<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import gsap from 'gsap';
import {
  ArrowLeft,
  ArrowRight,
  Building2,
  ChevronRight,
  Menu,
  Moon,
  Palette,
  Sun,
} from 'lucide-vue-next';
import { NAV_ITEMS } from '@/router/navigation';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';
import { useUiStore } from '@/stores/uiStore';
import { useNotificationStore } from '@/stores/notificationStore';
import { usePermission } from '@/composables/usePermission';
import { useTheme } from '@/composables/useTheme';
import { prefersReducedMotion } from '@/plugins/motion';
import { formatRoleLabel } from '@/types/admin';

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const tenant = useTenantStore();
const ui = useUiStore();
const notifications = useNotificationStore();
const { isSuperAdmin } = usePermission();
const { isDark, toggleTheme } = useTheme();

const themeBtnRef = ref<HTMLButtonElement | null>(null);
const sunIconRef = ref<HTMLElement | null>(null);
const moonIconRef = ref<HTMLElement | null>(null);

const currentNavItem = computed(() => NAV_ITEMS.find((item) => route.path.startsWith(item.to)));

const userInitials = computed(() => {
  const name = auth.user?.name ?? 'LM';
  return name
    .split(/\s+/)
    .slice(0, 2)
    .map((part) => part[0]?.toUpperCase() ?? '')
    .join('');
});

function syncThemeIcons(dark: boolean, animate: boolean) {
  const sun = sunIconRef.value;
  const moon = moonIconRef.value;
  if (!sun || !moon) return;
  if (!animate || prefersReducedMotion()) {
    gsap.set(sun, { opacity: dark ? 0 : 1, rotation: dark ? 90 : 0, scale: dark ? 0.4 : 1 });
    gsap.set(moon, { opacity: dark ? 1 : 0, rotation: dark ? 0 : -90, scale: dark ? 1 : 0.4 });
    return;
  }
  gsap.to(sun, {
    opacity: dark ? 0 : 1,
    rotation: dark ? 90 : 0,
    scale: dark ? 0.4 : 1,
    duration: 0.9,
    ease: 'expo.out',
  });
  gsap.to(moon, {
    opacity: dark ? 1 : 0,
    rotation: dark ? 0 : -90,
    scale: dark ? 1 : 0.4,
    duration: 0.9,
    ease: 'expo.out',
  });
}

onMounted(() => syncThemeIcons(isDark.value, false));
watch(isDark, (dark) => syncThemeIcons(dark, true));

async function handleSwitchOrganization(event: Event) {
  const select = event.target as HTMLSelectElement;
  const orgId = Number(select.value);
  if (!orgId) return;
  try {
    await tenant.switchOrganization(orgId);
    notifications.push('Konteks organisasi berhasil diperbarui.', 'good');
  } catch {
    notifications.push('Gagal mengganti konteks organisasi.', 'bad');
  }
}
</script>

<template>
  <header
    class="side-scope sticky top-0 z-30 h-[var(--top-h)] bg-[var(--side)] text-[var(--side-ink)] flex items-center gap-3 px-4 min-[1280px]:pl-1 min-[1280px]:pr-4"
  >
    <!-- Mobile Sidebar Toggle (<=760px) -->
    <button
      type="button"
      aria-label="Buka menu navigasi"
      class="min-[761px]:hidden w-9 h-9 rounded-[10px] grid place-items-center bg-[var(--side-2)] hover:bg-[var(--side-3)] text-[var(--side-ink)] shadow-[inset_0_0_0_1px_var(--side-line)] cursor-pointer transition-colors"
      @click="ui.toggleMobileSidebar(true)"
    >
      <Menu class="w-4 h-4" aria-hidden="true" />
    </button>

    <!-- Back / Forward History -->
    <div class="hidden sm:flex items-center gap-1.5">
      <button
        type="button"
        aria-label="Halaman sebelumnya"
        class="w-[34px] h-[34px] rounded-[10px] grid place-items-center bg-[var(--side-2)] hover:bg-[var(--side-3)] text-[var(--side-ink)] shadow-[inset_0_0_0_1px_var(--side-line)] cursor-pointer transition-colors active:scale-[0.94]"
        @click="router.back()"
      >
        <ArrowLeft class="w-4 h-4" aria-hidden="true" />
      </button>
      <button
        type="button"
        aria-label="Halaman berikutnya"
        class="w-[34px] h-[34px] rounded-[10px] grid place-items-center bg-[var(--side-2)] hover:bg-[var(--side-3)] text-[var(--side-ink)] shadow-[inset_0_0_0_1px_var(--side-line)] cursor-pointer transition-colors active:scale-[0.94]"
        @click="router.forward()"
      >
        <ArrowRight class="w-4 h-4" aria-hidden="true" />
      </button>
    </div>

    <!-- Breadcrumb -->
    <nav aria-label="Breadcrumb" class="flex items-center gap-1.5 text-[length:var(--fs-md)] text-[var(--side-muted)] min-w-0">
      <RouterLink to="/dashboard" class="hover:text-[var(--side-ink)] truncate hidden lg:inline transition-colors">
        Keuangan Ma'arif
      </RouterLink>
      <ChevronRight class="w-3.5 h-3.5 shrink-0 hidden lg:inline" aria-hidden="true" />
      <span class="font-semibold text-[var(--side-ink)] truncate">
        {{ currentNavItem?.label ?? (route.meta.title as string) ?? 'Beranda' }}
      </span>
    </nav>

    <!-- Right Tools -->
    <div class="ml-auto flex items-center gap-2.5">
      <!-- Tenant Indicator / Super Admin Switcher -->
      <div
        class="hidden md:flex items-center gap-2 h-9 px-3 rounded-[10px] bg-[var(--side-2)] shadow-[inset_0_0_0_1px_var(--side-line)] text-[length:var(--fs-xs)]"
      >
        <Building2 class="w-3.5 h-3.5 text-[var(--accent-on-side)] shrink-0" aria-hidden="true" />
        <select
          v-if="isSuperAdmin && tenant.organizations.length > 1"
          aria-label="Pilih organisasi aktif"
          :value="tenant.activeOrganizationId ?? ''"
          class="bg-transparent text-[var(--side-ink)] font-semibold cursor-pointer pr-2 rounded-md focus-visible:outline-2 focus-visible:outline-[var(--accent-on-side)] focus-visible:outline-offset-2"
          @change="handleSwitchOrganization"
        >
          <option
            v-for="org in tenant.organizations"
            :key="org.id"
            :value="org.id"
            class="bg-[var(--side)] text-[var(--side-ink)]"
          >
            {{ org.name }}
          </option>
        </select>
        <span v-else class="font-semibold text-[var(--side-ink)] truncate max-w-[190px]">
          {{ tenant.activeOrganization?.name ?? auth.user?.organization?.name ?? 'Organisasi Aktif' }}
        </span>
      </div>

      <!-- Appearance Modal Trigger -->
      <button
        type="button"
        title="Preferensi Tampilan"
        aria-label="Preferensi tampilan dan kepadatan"
        class="w-[38px] h-[38px] rounded-full grid place-items-center bg-[var(--side-2)] hover:bg-[var(--side-3)] text-[var(--side-ink)] shadow-[inset_0_0_0_1px_var(--side-line)] cursor-pointer transition-colors"
        @click="ui.toggleAppearanceModal(true)"
      >
        <Palette class="w-[18px] h-[18px]" aria-hidden="true" />
      </button>

      <!-- Radial Theme Switcher (Embrix Dual Cross-Rotating Sun/Moon) -->
      <button
        ref="themeBtnRef"
        type="button"
        role="switch"
        :aria-checked="isDark"
        :title="isDark ? 'Beralih ke tema terang' : 'Beralih ke tema gelap'"
        :aria-label="isDark ? 'Beralih ke tema terang' : 'Beralih ke tema gelap'"
        class="relative w-[38px] h-[38px] rounded-full grid place-items-center overflow-hidden bg-[var(--side-2)] hover:bg-[var(--side-3)] text-[var(--side-ink)] shadow-[inset_0_0_0_1px_var(--side-line)] cursor-pointer transition-colors"
        @click="toggleTheme(themeBtnRef)"
      >
        <span ref="sunIconRef" class="absolute inset-0 grid place-items-center" aria-hidden="true">
          <Sun class="w-[18px] h-[18px]" />
        </span>
        <span ref="moonIconRef" class="absolute inset-0 grid place-items-center" aria-hidden="true">
          <Moon class="w-[18px] h-[18px] text-[var(--accent-on-side)]" />
        </span>
      </button>

      <!-- User Chip (links to /settings?tab=profile) -->
      <RouterLink
        to="/settings?tab=profile"
        title="Buka Pengaturan Profil & Akun"
        class="flex items-center gap-2.5 p-1 sm:pr-3 rounded-full bg-[var(--side-2)] hover:bg-[var(--side-3)] shadow-[inset_0_0_0_1px_var(--side-line)] transition-colors"
      >
        <span
          class="w-7 h-7 rounded-full grid place-items-center bg-[var(--accent)] text-[var(--accent-ink)] text-[length:var(--fs-xs)] font-bold"
          aria-hidden="true"
        >
          {{ userInitials }}
        </span>
        <span class="hidden sm:block text-left leading-tight">
          <span class="block text-[length:var(--fs-xs)] font-semibold text-[var(--side-ink)] max-w-[130px] truncate">
            {{ auth.user?.name ?? 'Pengguna' }}
          </span>
          <span class="block text-[length:var(--fs-xs)] text-[var(--side-muted)] truncate">
            {{ formatRoleLabel(auth.roles[0]) }}
          </span>
        </span>
      </RouterLink>
    </div>
  </header>
</template>
