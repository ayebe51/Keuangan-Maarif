<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import {
  AlertTriangle,
  Landmark,
  Monitor,
  Moon,
  RotateCcw,
  Sparkles,
  Sun,
} from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import { useNotificationStore } from '@/stores/notificationStore';
import { formatRupiah } from '@/composables/useMoney';
import {
  BACKGROUND_PRESETS,
  HEX_COLOR_RE,
  PALETTE_PRESETS,
  deriveSurfaceColors,
  useTheme,
  type CanonicalDensityMode,
  type HeadingFont,
  type MotionMode,
  type SurfaceMode,
  type TextSizeCode,
  type ThemePreference,
} from '@/composables/useTheme';
import { triggerIconBounce } from '@/plugins/motion';

const notifications = useNotificationStore();

const {
  appearance,
  theme,
  backgroundPresetId,
  isPrimaryLowContrast,
  patchAppearance,
  resetAppearance,
} = useTheme();

const primaryHex = ref(appearance.value.primary);
const secondaryHex = ref(appearance.value.secondary);
const tintHex = ref(appearance.value.tint);
const primaryError = ref('');
const secondaryError = ref('');
const tintError = ref('');
const resetOpen = ref(false);
const previewSwitch = ref(true);

watch(
  () => appearance.value.primary,
  (v) => {
    if (primaryHex.value.toLowerCase() !== v) primaryHex.value = v;
    primaryError.value = '';
  }
);
watch(
  () => appearance.value.secondary,
  (v) => {
    if (secondaryHex.value.toLowerCase() !== v) secondaryHex.value = v;
    secondaryError.value = '';
  }
);
watch(
  () => appearance.value.tint,
  (v) => {
    if (tintHex.value.toLowerCase() !== v) tintHex.value = v;
    tintError.value = '';
  }
);

function handleHexInput(field: 'primary' | 'secondary' | 'tint', raw: string) {
  const val = raw.trim();
  if (field === 'primary') {
    primaryHex.value = val;
    if (HEX_COLOR_RE.test(val)) {
      primaryError.value = '';
      patchAppearance({ primary: val.toLowerCase() }, { immediate: true });
    } else {
      primaryError.value = 'Gunakan format hex 6 digit seperti #ff5b1f.';
    }
  } else if (field === 'secondary') {
    secondaryHex.value = val;
    if (HEX_COLOR_RE.test(val)) {
      secondaryError.value = '';
      patchAppearance({ secondary: val.toLowerCase() }, { immediate: true });
    } else {
      secondaryError.value = 'Gunakan format hex 6 digit seperti #c9bfb3.';
    }
  } else {
    tintHex.value = val;
    if (HEX_COLOR_RE.test(val)) {
      tintError.value = '';
      patchAppearance({ tint: val.toLowerCase() }, { immediate: true });
    } else {
      tintError.value = 'Gunakan format hex 6 digit seperti #f3f1ee.';
    }
  }
}

function handleRadioKeydown<T extends string>(
  e: KeyboardEvent,
  options: readonly T[],
  current: T,
  onSelect: (val: T, container: HTMLElement) => void
) {
  const delta =
    e.key === 'ArrowRight' || e.key === 'ArrowDown'
      ? 1
      : e.key === 'ArrowLeft' || e.key === 'ArrowUp'
        ? -1
        : 0;
  if (!delta) return;
  e.preventDefault();
  const group = e.currentTarget as HTMLElement;
  const idx = Math.max(0, options.indexOf(current));
  const nextVal = options[(idx + delta + options.length) % options.length];
  onSelect(nextVal, group);
  nextTick(() => {
    group.querySelector<HTMLElement>('[aria-checked="true"]')?.focus();
  });
}

function handleGroundKeydown(e: KeyboardEvent) {
  const delta =
    e.key === 'ArrowRight' || e.key === 'ArrowDown'
      ? 1
      : e.key === 'ArrowLeft' || e.key === 'ArrowUp'
        ? -1
        : 0;
  if (!delta) return;
  e.preventDefault();
  const group = e.currentTarget as HTMLElement;
  const idx = Math.max(
    0,
    BACKGROUND_PRESETS.findIndex((b) => b.id === backgroundPresetId.value)
  );
  const nextPreset = BACKGROUND_PRESETS[(idx + delta + BACKGROUND_PRESETS.length) % BACKGROUND_PRESETS.length];
  patchAppearance({ tint: nextPreset.tint }, { immediate: true });
  nextTick(() => {
    group.querySelector<HTMLElement>('[aria-checked="true"]')?.focus();
  });
}

function confirmReset() {
  resetAppearance();
  resetOpen.value = false;
  notifications.push('Pengaturan tampilan dikembalikan ke default.', 'good');
}

const previewBars = [38, 56, 44, 72, 60, 92, 50];
const themeOptions: { id: ThemePreference; label: string; icon: typeof Sun }[] = [
  { id: 'light', label: 'Light', icon: Sun },
  { id: 'dark', label: 'Dark', icon: Moon },
  { id: 'system', label: 'System', icon: Monitor },
];
const textSizes: TextSizeCode[] = ['S', 'M', 'L', 'XL'];
const headingOptions: { id: HeadingFont; label: string }[] = [
  { id: 'urbanist', label: 'Urbanist' },
  { id: 'oswald', label: 'Oswald' },
];
const surfaceOptions: { id: SurfaceMode; label: string }[] = [
  { id: 'solid', label: 'Solid' },
  { id: 'glass', label: 'Glass' },
];
const densityOptions: { id: CanonicalDensityMode; label: string }[] = [
  { id: 'comfortable', label: 'Comfortable' },
  { id: 'compact', label: 'Compact' },
];
const motionOptions: { id: MotionMode; label: string }[] = [
  { id: 'full', label: 'Full' },
  { id: 'calm', label: 'Calm' },
];
</script>

<template>
  <div class="appear">
    <!-- Left Column: Embrix Appearance Controls -->
    <AppCard>
      <h2 id="ap-heading" class="visually-hidden">Kontrol Tampilan</h2>
      <div class="appear__controls" aria-labelledby="ap-heading">
        <!-- Theme -->
        <div class="aset">
          <span class="aset__label"><b>Theme</b></span>
          <div
            class="radios"
            role="radiogroup"
            aria-label="Theme"
            @keydown="
              (e) =>
                handleRadioKeydown(
                  e,
                  ['light', 'dark', 'system'],
                  appearance.theme,
                  (val) => patchAppearance({ theme: val })
                )
            "
          >
            <button
              v-for="opt in themeOptions"
              :key="opt.id"
              type="button"
              role="radio"
              :aria-checked="appearance.theme === opt.id"
              :tabindex="appearance.theme === opt.id ? 0 : -1"
              @click="(e) => patchAppearance({ theme: opt.id }, { triggerEl: e.currentTarget as HTMLElement })"
            >
              <component :is="opt.icon" class="w-3.5 h-3.5" aria-hidden="true" />
              {{ opt.label }}
            </button>
          </div>
        </div>

        <!-- Palette Presets -->
        <div class="aset">
          <span class="aset__label"><b>Palette</b></span>
          <div class="presets">
            <button
              v-for="p in PALETTE_PRESETS"
              :key="p.id"
              type="button"
              class="preset"
              :aria-pressed="appearance.preset === p.id"
              @click="
                (e) => {
                  triggerIconBounce(e.currentTarget as HTMLElement);
                  patchAppearance({ primary: p.primary, secondary: p.secondary });
                }
              "
            >
              <span class="preset__dots" aria-hidden="true">
                <i :style="{ background: p.primary }" />
                <i :style="{ background: p.secondary }" />
              </span>
              {{ p.name }}
            </button>
          </div>
        </div>

        <!-- Primary Color -->
        <div class="aset">
          <label class="aset__label" for="ap-primary"><b>Primary</b></label>
          <div class="aset__ctl">
            <div class="colorrow">
              <input
                id="ap-primary"
                :value="primaryHex"
                maxlength="7"
                spellcheck="false"
                class="maarif-input"
                :aria-invalid="primaryError ? 'true' : undefined"
                :aria-describedby="
                  primaryError ? 'ap-primary-err' : isPrimaryLowContrast ? 'ap-primary-warn' : undefined
                "
                @focus="($event.target as HTMLInputElement).select()"
                @input="handleHexInput('primary', ($event.target as HTMLInputElement).value)"
              />
              <span class="colorrow__sw" :style="{ background: appearance.primary }">
                <input
                  type="color"
                  :value="appearance.primary"
                  aria-label="Pilih warna Primary"
                  @input="
                    patchAppearance(
                      { primary: ($event.target as HTMLInputElement).value },
                      { immediate: false }
                    )
                  "
                  @change="
                    patchAppearance(
                      { primary: ($event.target as HTMLInputElement).value },
                      { immediate: true }
                    )
                  "
                />
              </span>
            </div>
            <small v-if="primaryError" id="ap-primary-err" role="alert" class="text-[length:var(--fs-xs)] font-semibold text-[var(--bad)]">
              {{ primaryError }}
            </small>
            <small
              v-else-if="isPrimaryLowContrast"
              id="ap-primary-warn"
              role="status"
              class="inline-flex items-center gap-1.5 text-[length:var(--fs-xs)] font-semibold text-[var(--warn)]"
            >
              <AlertTriangle class="w-3.5 h-3.5 shrink-0" aria-hidden="true" />
              Kontras rendah pada mode {{ theme === 'dark' ? 'Gelap' : 'Terang' }} — tombol mungkin sulit dilihat.
            </small>
          </div>
        </div>

        <!-- Secondary & Frame Color -->
        <div class="aset">
          <label class="aset__label" for="ap-secondary"><b>Secondary &amp; frame</b></label>
          <div class="aset__ctl">
            <div class="colorrow">
              <input
                id="ap-secondary"
                :value="secondaryHex"
                maxlength="7"
                spellcheck="false"
                class="maarif-input"
                :aria-invalid="secondaryError ? 'true' : undefined"
                :aria-describedby="secondaryError ? 'ap-secondary-err' : undefined"
                @focus="($event.target as HTMLInputElement).select()"
                @input="handleHexInput('secondary', ($event.target as HTMLInputElement).value)"
              />
              <span class="colorrow__sw" :style="{ background: appearance.secondary }">
                <input
                  type="color"
                  :value="appearance.secondary"
                  aria-label="Pilih warna Secondary & frame"
                  @input="
                    patchAppearance(
                      { secondary: ($event.target as HTMLInputElement).value },
                      { immediate: false }
                    )
                  "
                  @change="
                    patchAppearance(
                      { secondary: ($event.target as HTMLInputElement).value },
                      { immediate: true }
                    )
                  "
                />
              </span>
            </div>
            <small v-if="secondaryError" id="ap-secondary-err" role="alert" class="text-[length:var(--fs-xs)] font-semibold text-[var(--bad)]">
              {{ secondaryError }}
            </small>
          </div>
        </div>

        <!-- Background Presets -->
        <div class="aset">
          <span class="aset__label"><b>Background</b></span>
          <div
            class="grounds"
            role="radiogroup"
            aria-label="Background"
            @keydown="handleGroundKeydown"
          >
            <button
              v-for="bg in BACKGROUND_PRESETS"
              :key="bg.id"
              type="button"
              role="radio"
              class="ground"
              :aria-checked="backgroundPresetId === bg.id"
              :tabindex="
                backgroundPresetId === bg.id || (backgroundPresetId === 'custom' && bg.id === 'paper')
                  ? 0
                  : -1
              "
              @click="
                (e) => {
                  triggerIconBounce(e.currentTarget as HTMLElement);
                  patchAppearance({ tint: bg.tint });
                }
              "
            >
              <i :style="{ background: deriveSurfaceColors(bg.tint, 'light').bg }" aria-hidden="true" />
              {{ bg.name }}
            </button>
          </div>
        </div>

        <!-- Own Background Color -->
        <div class="aset">
          <label class="aset__label" for="ap-tint"><b>Own background</b></label>
          <div class="aset__ctl">
            <div class="colorrow">
              <input
                id="ap-tint"
                :value="tintHex"
                maxlength="7"
                spellcheck="false"
                class="maarif-input"
                :aria-invalid="tintError ? 'true' : undefined"
                :aria-describedby="tintError ? 'ap-tint-err' : undefined"
                @focus="($event.target as HTMLInputElement).select()"
                @input="handleHexInput('tint', ($event.target as HTMLInputElement).value)"
              />
              <span class="colorrow__sw" :style="{ background: appearance.tint }">
                <input
                  type="color"
                  :value="appearance.tint"
                  aria-label="Pilih warna latar belakang kustom"
                  @input="
                    patchAppearance(
                      { tint: ($event.target as HTMLInputElement).value },
                      { immediate: false }
                    )
                  "
                  @change="
                    patchAppearance(
                      { tint: ($event.target as HTMLInputElement).value },
                      { immediate: true }
                    )
                  "
                />
              </span>
            </div>
            <small v-if="tintError" id="ap-tint-err" role="alert" class="text-[length:var(--fs-xs)] font-semibold text-[var(--bad)]">
              {{ tintError }}
            </small>
          </div>
        </div>

        <!-- Text Size -->
        <div class="aset">
          <span class="aset__label"><b>Text size</b></span>
          <div
            class="radios"
            role="radiogroup"
            aria-label="Text size"
            @keydown="
              (e) =>
                handleRadioKeydown(e, textSizes, appearance.text, (val) =>
                  patchAppearance({ text: val })
                )
            "
          >
            <button
              v-for="sz in textSizes"
              :key="sz"
              type="button"
              role="radio"
              :aria-checked="appearance.text === sz"
              :tabindex="appearance.text === sz ? 0 : -1"
              @click="patchAppearance({ text: sz })"
            >
              {{ sz }}
            </button>
          </div>
        </div>

        <!-- Glow Slider -->
        <div class="aset">
          <label class="aset__label" for="ap-glow"><b>Glow</b></label>
          <div class="range">
            <input
              id="ap-glow"
              type="range"
              min="0"
              max="30"
              step="5"
              :value="appearance.glow"
              :aria-valuetext="`${appearance.glow} persen`"
              @input="
                patchAppearance(
                  { glow: Number(($event.target as HTMLInputElement).value) },
                  { immediate: false }
                )
              "
              @change="
                patchAppearance(
                  { glow: Number(($event.target as HTMLInputElement).value) },
                  { immediate: true }
                )
              "
            />
            <output for="ap-glow">{{ appearance.glow }}%</output>
          </div>
        </div>

        <!-- Heading Font -->
        <div class="aset">
          <span class="aset__label"><b>Heading font</b></span>
          <div
            class="radios"
            role="radiogroup"
            aria-label="Heading font"
            @keydown="
              (e) =>
                handleRadioKeydown(
                  e,
                  ['urbanist', 'oswald'],
                  appearance.head,
                  (val) => patchAppearance({ head: val })
                )
            "
          >
            <button
              v-for="h in headingOptions"
              :key="h.id"
              type="button"
              role="radio"
              :aria-checked="appearance.head === h.id"
              :tabindex="appearance.head === h.id ? 0 : -1"
              @click="patchAppearance({ head: h.id })"
            >
              {{ h.label }}
            </button>
          </div>
        </div>

        <!-- Style (Solid | Glass) -->
        <div class="aset">
          <span class="aset__label"><b>Style</b></span>
          <div
            class="radios"
            role="radiogroup"
            aria-label="Style"
            @keydown="
              (e) =>
                handleRadioKeydown(e, ['solid', 'glass'], appearance.surface, (val) =>
                  patchAppearance({ surface: val })
                )
            "
          >
            <button
              v-for="s in surfaceOptions"
              :key="s.id"
              type="button"
              role="radio"
              :aria-checked="appearance.surface === s.id"
              :tabindex="appearance.surface === s.id ? 0 : -1"
              @click="patchAppearance({ surface: s.id })"
            >
              {{ s.label }}
            </button>
          </div>
        </div>

        <!-- Roundness Slider -->
        <div class="aset">
          <label class="aset__label" for="ap-roundness"><b>Roundness</b></label>
          <div class="range">
            <input
              id="ap-roundness"
              type="range"
              min="0"
              max="20"
              step="2"
              :value="appearance.radius"
              :aria-valuetext="`${appearance.radius} piksel`"
              @input="
                patchAppearance(
                  { radius: Number(($event.target as HTMLInputElement).value) },
                  { immediate: false }
                )
              "
              @change="
                patchAppearance(
                  { radius: Number(($event.target as HTMLInputElement).value) },
                  { immediate: true }
                )
              "
            />
            <output for="ap-roundness">{{ appearance.radius }}px</output>
          </div>
        </div>

        <!-- Density -->
        <div class="aset">
          <span class="aset__label"><b>Density</b></span>
          <div
            class="radios"
            role="radiogroup"
            aria-label="Density"
            @keydown="
              (e) =>
                handleRadioKeydown(
                  e,
                  ['comfortable', 'compact'],
                  appearance.density,
                  (val) => patchAppearance({ density: val })
                )
            "
          >
            <button
              v-for="d in densityOptions"
              :key="d.id"
              type="button"
              role="radio"
              :aria-checked="appearance.density === d.id"
              :tabindex="appearance.density === d.id ? 0 : -1"
              @click="patchAppearance({ density: d.id })"
            >
              {{ d.label }}
            </button>
          </div>
        </div>

        <!-- Focus Ring Slider -->
        <div class="aset">
          <label class="aset__label" for="ap-ring"><b>Focus ring</b></label>
          <div class="range">
            <input
              id="ap-ring"
              type="range"
              min="2"
              max="4"
              step="1"
              :value="appearance.ring"
              :aria-valuetext="`${appearance.ring} piksel`"
              @input="
                patchAppearance(
                  { ring: Number(($event.target as HTMLInputElement).value) },
                  { immediate: false }
                )
              "
              @change="
                patchAppearance(
                  { ring: Number(($event.target as HTMLInputElement).value) },
                  { immediate: true }
                )
              "
            />
            <output for="ap-ring">{{ appearance.ring }}px</output>
          </div>
        </div>

        <!-- Motion -->
        <div class="aset">
          <span class="aset__label"><b>Motion</b></span>
          <div
            class="radios"
            role="radiogroup"
            aria-label="Motion"
            @keydown="
              (e) =>
                handleRadioKeydown(e, ['full', 'calm'], appearance.motion, (val) =>
                  patchAppearance({ motion: val })
                )
            "
          >
            <button
              v-for="m in motionOptions"
              :key="m.id"
              type="button"
              role="radio"
              :aria-checked="appearance.motion === m.id"
              :tabindex="appearance.motion === m.id ? 0 : -1"
              @click="patchAppearance({ motion: m.id })"
            >
              {{ m.label }}
            </button>
          </div>
        </div>

        <!-- Bottom Hint & Reset -->
        <div class="appear__hint">
          <span class="inline-flex items-center gap-2">
            <Sparkles class="w-4 h-4 text-[var(--accent-text)] shrink-0" aria-hidden="true" />
            Ubah satu pengaturan, seluruh aplikasi ikut menyesuaikan.
          </span>
          <AppButton size="sm" variant="ghost" @click="resetOpen = true">
            <RotateCcw class="w-3.5 h-3.5" aria-hidden="true" />
            Reset
          </AppButton>
        </div>
      </div>
    </AppCard>

    <!-- Right Column: Sticky Live PREVIEW Card (Embrix .appear__preview) -->
    <aside class="maarif-card p-[var(--pad)] appear__preview" aria-label="Pratinjau Langsung">
      <span class="eyebrow">PREVIEW</span>

      <!-- Hero Balance Preview Card -->
      <div class="maarif-hero-card p-4 space-y-3">
        <div class="hero-grid-overlay" aria-hidden="true" />
        <div class="relative z-[1] flex items-center gap-2.5">
          <span class="acct-ico" aria-hidden="true">
            <Landmark class="w-[18px] h-[18px]" />
          </span>
          <div class="min-w-0">
            <div class="text-[length:var(--fs-md)] font-semibold leading-tight">
              Kas &amp; Bank Konsolidasi
            </div>
            <div class="text-[length:var(--fs-xs)] opacity-80">
              Ilustrasi tampilan saldo
            </div>
          </div>
        </div>
        <div class="relative z-[1] flex items-center justify-between gap-2 pt-1">
          <span class="text-[length:var(--fs-2xl)] font-bold tracking-tight font-mono-num">
            {{ formatRupiah('28520300.00') }}
          </span>
          <span class="hero-chip shrink-0">Tied GL</span>
        </div>
      </div>

      <!-- Status Pills & Selected Chip -->
      <div class="pv__row">
        <StatusPill tone="good">Posted</StatusPill>
        <StatusPill tone="warn">Menunggu</StatusPill>
        <button type="button" class="embrix-chip" aria-pressed="true" tabindex="-1">
          Terpilih
        </button>
      </div>

      <!-- Search Input Preview -->
      <input
        class="maarif-input"
        placeholder="Cari mutasi atau jurnal..."
        tabindex="-1"
        aria-hidden="true"
        readonly
      />

      <!-- Mini Bar Chart Preview (.pv__bars) -->
      <div class="pv__bars" aria-hidden="true">
        <i
          v-for="(h, idx) in previewBars"
          :key="idx"
          :class="idx === 5 ? 'is-hot' : ''"
          :style="{ height: `${h}%` }"
        >
          <em :style="{ bottom: `${h * 0.4}%` }" />
        </i>
      </div>

      <!-- Buttons & Switch Row -->
      <div class="pv__row">
        <AppButton size="sm" variant="primary" tabindex="-1">Primary</AppButton>
        <AppButton size="sm" variant="secondary" tabindex="-1">Secondary</AppButton>
        <button
          type="button"
          role="switch"
          class="embrix-switch"
          :aria-checked="previewSwitch"
          aria-label="Pratinjau tombol sakelar"
          @click="previewSwitch = !previewSwitch"
        >
          <i aria-hidden="true" />
        </button>
      </div>
    </aside>

    <ConfirmDialog
      :open="resetOpen"
      title="Reset pengaturan tampilan?"
      message="Warna, ukuran teks, kelengkungan, kepadatan, dan animasi akan dikembalikan ke standar default."
      confirm-label="Reset"
      cancel-label="Batal"
      @confirm="confirmReset"
      @cancel="resetOpen = false"
    />
  </div>
</template>
