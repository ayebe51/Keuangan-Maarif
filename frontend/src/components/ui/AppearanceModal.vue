<script setup lang="ts">
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { ArrowRight, Monitor, Moon, Sun } from 'lucide-vue-next';
import AppModal from '@/components/ui/AppModal.vue';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import {
  useTheme,
  type DensityMode,
  type SurfaceMode,
  type TextSizeCode,
} from '@/composables/useTheme';

defineProps<{
  open: boolean;
}>();

const emit = defineEmits<{
  'update:open': [value: boolean];
}>();

const router = useRouter();
const {
  themePreference,
  surface,
  density,
  textSize,
  setTheme,
  setSurface,
  setDensity,
  setTextSize,
} = useTheme();
const darkBtnRef = ref<HTMLButtonElement | null>(null);
const lightBtnRef = ref<HTMLButtonElement | null>(null);
const systemBtnRef = ref<HTMLButtonElement | null>(null);

const sizes: TextSizeCode[] = ['S', 'M', 'L', 'XL'];

function openFullSettings() {
  emit('update:open', false);
  router.push('/settings?tab=appearance');
}
</script>

<template>
  <AppModal
    :open="open"
    title="Tampilan & Preferensi"
    subtitle="Sesuaikan tema visual, permukaan kartu, kepadatan tabel, dan ukuran teks."
    wide
    @update:open="(v) => emit('update:open', v)"
  >
    <div class="grid md:grid-cols-2 gap-5">
      <div class="space-y-4">
        <div>
          <span class="block text-[length:var(--fs-xs)] font-semibold text-[var(--muted)] mb-2">
            Tema Kanvas
          </span>
          <div class="inline-flex flex-wrap gap-1.5 p-1 rounded-xl bg-[var(--card-2)] ring-1 ring-inset ring-[var(--line-ctl)]">
            <button
              ref="darkBtnRef"
              type="button"
              :aria-pressed="themePreference === 'dark'"
              :class="[
                'inline-flex items-center gap-1.5 h-8 px-3 rounded-lg text-[length:var(--fs-xs)] font-semibold cursor-pointer transition-colors',
                themePreference === 'dark'
                  ? 'bg-[var(--accent)] text-[var(--accent-ink)] shadow-[var(--glow)]'
                  : 'text-[var(--ink-2)] hover:text-[var(--ink)]',
              ]"
              @click="setTheme('dark', darkBtnRef)"
            >
              <Moon class="w-3.5 h-3.5" aria-hidden="true" />
              Dark (Default)
            </button>
            <button
              ref="lightBtnRef"
              type="button"
              :aria-pressed="themePreference === 'light'"
              :class="[
                'inline-flex items-center gap-1.5 h-8 px-3 rounded-lg text-[length:var(--fs-xs)] font-semibold cursor-pointer transition-colors',
                themePreference === 'light'
                  ? 'bg-[var(--accent)] text-[var(--accent-ink)] shadow-[var(--glow)]'
                  : 'text-[var(--ink-2)] hover:text-[var(--ink)]',
              ]"
              @click="setTheme('light', lightBtnRef)"
            >
              <Sun class="w-3.5 h-3.5" aria-hidden="true" />
              Light
            </button>
            <button
              ref="systemBtnRef"
              type="button"
              :aria-pressed="themePreference === 'system'"
              :class="[
                'inline-flex items-center gap-1.5 h-8 px-3 rounded-lg text-[length:var(--fs-xs)] font-semibold cursor-pointer transition-colors',
                themePreference === 'system'
                  ? 'bg-[var(--accent)] text-[var(--accent-ink)] shadow-[var(--glow)]'
                  : 'text-[var(--ink-2)] hover:text-[var(--ink)]',
              ]"
              @click="setTheme('system', systemBtnRef)"
            >
              <Monitor class="w-3.5 h-3.5" aria-hidden="true" />
              Sistem
            </button>
          </div>
        </div>

        <div>
          <span class="block text-[length:var(--fs-xs)] font-semibold text-[var(--muted)] mb-2">
            Permukaan Kartu
          </span>
          <div class="inline-flex gap-2">
            <AppButton
              v-for="s in (['solid', 'glass'] as SurfaceMode[])"
              :key="s"
              size="sm"
              :variant="surface === s ? 'primary' : 'secondary'"
              @click="setSurface(s)"
            >
              {{ s === 'solid' ? 'Solid Bersih' : 'Glass Halus' }}
            </AppButton>
          </div>
        </div>

        <div>
          <span class="block text-[length:var(--fs-xs)] font-semibold text-[var(--muted)] mb-2">
            Kepadatan Baris
          </span>
          <div class="inline-flex gap-2">
            <AppButton
              v-for="d in (['comfortable', 'compact'] as DensityMode[])"
              :key="d"
              size="sm"
              :variant="density === d ? 'primary' : 'secondary'"
              @click="setDensity(d)"
            >
              {{ d === 'comfortable' ? 'Comfortable' : 'Compact' }}
            </AppButton>
          </div>
        </div>

        <div>
          <span class="block text-[length:var(--fs-xs)] font-semibold text-[var(--muted)] mb-2">
            Ukuran Teks
          </span>
          <div class="inline-flex gap-1.5">
            <AppButton
              v-for="sz in sizes"
              :key="sz"
              size="sm"
              :variant="textSize === sz ? 'primary' : 'secondary'"
              @click="setTextSize(sz)"
            >
              {{ sz }}
            </AppButton>
          </div>
        </div>
      </div>

      <div class="maarif-card-sub p-4 space-y-3">
        <div class="text-[length:var(--fs-xs)] font-bold uppercase tracking-wider text-[var(--muted)]">
          Pratinjau Langsung
        </div>
        <div class="maarif-hero-card p-4">
          <div class="hero-grid-overlay" aria-hidden="true" />
          <div class="relative z-[1]">
            <div class="text-[length:var(--fs-xs)] font-semibold opacity-80">
              Total Kas & Bank Konsolidasi
            </div>
            <div class="text-[length:var(--fs-2xl)] font-bold tracking-tight mt-1 tabular-nums">
              Rp 1.234.243.037,00
            </div>
          </div>
        </div>
        <div class="grid grid-cols-4 items-end gap-2 h-12 px-1" aria-hidden="true">
          <span class="h-[44%] rounded-t-md bg-[var(--well)]" />
          <span class="h-[68%] rounded-t-md bg-[var(--well)]" />
          <span class="h-[92%] rounded-t-md bg-[var(--accent-bright)] shadow-[var(--glow)]" />
          <span class="h-[58%] rounded-t-md bg-[var(--well)]" />
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <StatusPill tone="good">Posted</StatusPill>
          <StatusPill tone="gold">Menunggu Approval</StatusPill>
          <StatusPill tone="info">Rekonsiliasi</StatusPill>
        </div>
      </div>
    </div>

    <template #footer>
      <AppButton size="sm" variant="secondary" @click="openFullSettings">
        Buka Pengaturan Lengkap (Palet, Warna, Radius &amp; Glow)
        <ArrowRight class="w-3.5 h-3.5" aria-hidden="true" />
      </AppButton>
    </template>
  </AppModal>
</template>
