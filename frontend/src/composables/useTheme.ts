import { computed, ref } from 'vue';
import { prefersReducedMotion } from '@/plugins/motion';

export type ThemePreference = 'dark' | 'light' | 'system';
export type ResolvedThemeMode = 'dark' | 'light';
export type SurfaceMode = 'solid' | 'glass';
export type DensityMode = 'comfortable' | 'compact' | 'normal';
export type CanonicalDensityMode = 'comfortable' | 'compact';
export type TextSizeCode = 'S' | 'M' | 'L' | 'XL';
export type TextScale = 0.9 | 1 | 1.12 | 1.25 | 0.92 | 1.08 | 1.16;
export type HeadingFont = 'urbanist' | 'oswald';
export type MotionMode = 'full' | 'calm';

export interface PalettePreset {
  id: string;
  name: string;
  primary: string;
  secondary: string;
}

export interface BackgroundPreset {
  id: string;
  name: string;
  tint: string;
}

export interface AppearancePreferences {
  v: 1;
  theme: ThemePreference;
  preset: string;
  primary: string;
  secondary: string;
  tint: string;
  text: TextSizeCode;
  glow: number;
  head: HeadingFont;
  surface: SurfaceMode;
  radius: number;
  density: CanonicalDensityMode;
  ring: number;
  motion: MotionMode;
}

export const PALETTE_PRESETS: PalettePreset[] = [
  { id: 'ember', name: 'Ember', primary: '#ff5b1f', secondary: '#c9bfb3' },
  { id: 'lagoon', name: 'Lagoon', primary: '#14b8a6', secondary: '#8fb8e8' },
  { id: 'cobalt', name: 'Cobalt', primary: '#4d8dff', secondary: '#e6b45a' },
  { id: 'lime', name: 'Lime', primary: '#a3d63a', secondary: '#5fbf9a' },
  { id: 'marigold', name: 'Marigold', primary: '#f2a922', secondary: '#d9775b' },
  { id: 'maarif', name: "Ma'arif", primary: '#15803d', secondary: '#d97706' },
];

export const BACKGROUND_PRESETS: BackgroundPreset[] = [
  { id: 'paper', name: 'Paper', tint: '#f3f1ee' },
  { id: 'stone', name: 'Stone', tint: '#e4e6e3' },
  { id: 'sand', name: 'Sand', tint: '#f1dfc0' },
  { id: 'sage', name: 'Sage', tint: '#d3ead3' },
  { id: 'mist', name: 'Mist', tint: '#d2e3f3' },
  { id: 'clay', name: 'Clay', tint: '#f1d6ca' },
];

export const TEXT_SCALE_MAP: Record<TextSizeCode, number> = {
  S: 0.9,
  M: 1,
  L: 1.12,
  XL: 1.25,
};

export const DEFAULT_APPEARANCE: AppearancePreferences = {
  v: 1,
  theme: 'dark',
  preset: 'ember',
  primary: '#ff5b1f',
  secondary: '#c9bfb3',
  tint: '#f3f1ee',
  text: 'M',
  glow: 0,
  head: 'urbanist',
  surface: 'solid',
  radius: 14,
  density: 'comfortable',
  ring: 2,
  motion: 'full',
};

const APPEARANCE_STORAGE_KEY = 'maarif_appearance';
const LEGACY_THEME_KEY = 'maarif_theme_mode';
const LANDING_ROUTE_KEY = 'maarif_landing_route';

export const HEX_COLOR_RE = /^#[0-9a-f]{6}$/i;

/* ============================================================================
   Embrix Measured Color Math & WCAG Contrast Solver
   ============================================================================ */

function hexToRgb(hex: string): [number, number, number] {
  return [
    parseInt(hex.slice(1, 3), 16),
    parseInt(hex.slice(3, 5), 16),
    parseInt(hex.slice(5, 7), 16),
  ];
}

function rgbToHex(rgb: [number, number, number]): string {
  return `#${rgb.map((v) => Math.round(Math.max(0, Math.min(255, v))).toString(16).padStart(2, '0')).join('')}`;
}

export function luminance(hex: string): number {
  const [r, g, b] = hexToRgb(hex).map((c) => {
    const s = c / 255;
    return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

export function contrastRatio(a: string, b: string): number {
  const la = luminance(a);
  const lb = luminance(b);
  return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

export function mixHex(a: string, b: string, t: number): string {
  const ra = hexToRgb(a);
  const rb = hexToRgb(b);
  return rgbToHex([
    ra[0] + (rb[0] - ra[0]) * t,
    ra[1] + (rb[1] - ra[1]) * t,
    ra[2] + (rb[2] - ra[2]) * t,
  ]);
}

function hexToHsl(hex: string): [number, number, number] {
  const [r, g, b] = hexToRgb(hex).map((v) => v / 255);
  const max = Math.max(r, g, b);
  const min = Math.min(r, g, b);
  const l = (max + min) / 2;
  if (max === min) return [0, 0, l * 100];
  const d = max - min;
  const s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
  const h =
    (max === r ? (g - b) / d + (g < b ? 6 : 0) : max === g ? (b - r) / d + 2 : (r - g) / d + 4) *
    60;
  return [h, s * 100, l * 100];
}

function hslToHex(h: number, s: number, l: number): string {
  const sn = s / 100;
  const ln = l / 100;
  const k = (n: number) => (n + h / 30) % 12;
  const a = sn * Math.min(ln, 1 - ln);
  const f = (n: number) => ln - a * Math.max(-1, Math.min(k(n) - 3, Math.min(9 - k(n), 1)));
  return rgbToHex([f(0) * 255, f(8) * 255, f(4) * 255]);
}

function ensureContrast(fg: string, bg: string, minRatio = 4.5): string {
  const target = luminance(bg) < 0.2 ? '#ffffff' : '#000000';
  let cur = fg;
  for (let i = 0; i < 40 && contrastRatio(cur, bg) < minRatio; i++) {
    cur = mixHex(cur, target, 0.06);
  }
  return cur;
}

function pickInk(bg: string, darkInk = '#141a24', lightInk = '#f7f8fa'): string {
  return contrastRatio(darkInk, bg) >= contrastRatio(lightInk, bg) ? darkInk : lightInk;
}

function solveFilledPair(hex: string): { fill: string; ink: string } {
  const ink = pickInk(hex);
  const dir = ink === '#141a24' ? '#ffffff' : '#000000';
  let fill = hex;
  for (let i = 0; i < 30 && contrastRatio(ink, fill) < 4.5; i++) {
    fill = mixHex(fill, dir, 0.05);
  }
  return { fill, ink };
}

function solveHeroPair(hex: string): { fill: string; ink: string } {
  if (contrastRatio('#1a0d06', hex) >= 4.5) return { fill: hex, ink: '#1a0d06' };
  if (contrastRatio('#ffffff', hex) >= 4.5) return { fill: hex, ink: '#ffffff' };
  return solveFilledPair(hex);
}

export function clampBgTint(hex: string): string {
  if (!HEX_COLOR_RE.test(hex)) return DEFAULT_APPEARANCE.tint;
  const [h, s] = hexToHsl(hex);
  return hslToHex(Math.round(h), Math.min(28, Math.round(s)), 94);
}

export function deriveSurfaceColors(tintHex: string, mode: ResolvedThemeMode) {
  const [h, rawS] = hexToHsl(clampBgTint(tintHex));
  const sat = Math.min(28, rawS);
  const cardSat = Math.min(14, Math.max(Math.min(sat, 9), sat * 0.55));
  if (mode === 'light') {
    return {
      bg: hslToHex(h, sat, 94),
      card: hslToHex(h, cardSat, 98.6),
      card2: hslToHex(h, cardSat, 95.6),
      well: hslToHex(h, cardSat, 91.5),
      ink: hslToHex(h, 18, 9),
      ink2: hslToHex(h, 10, 24),
      muted: hslToHex(h, 8, 38),
    };
  }
  return {
    bg: hslToHex(h, sat * 0.25, 7.4),
    card: hslToHex(h, sat * 0.2, 11.6),
    card2: hslToHex(h, sat * 0.2, 15.4),
    well: hslToHex(h, sat * 0.2, 19),
    ink: hslToHex(h, 14, 94),
    ink2: hslToHex(h, 8, 81),
    muted: hslToHex(h, 6, 64),
  };
}

function deriveSideColors(tintHex: string, secondaryHex: string, mode: ResolvedThemeMode) {
  const [th, ts] = hexToHsl(clampBgTint(tintHex));
  const [sh, ss] = hexToHsl(secondaryHex);
  const useSecondaryHue = ss >= 18;
  const hue = useSecondaryHue ? sh : th;
  const sat = useSecondaryHue ? Math.min(42, ss * 0.6) : Math.min(8, ts * 0.4);
  const light = mode === 'light' ? (useSecondaryHue ? 10.5 : 7) : useSecondaryHue ? 8 : 4.6;
  return {
    side: hslToHex(hue, sat, light),
    side2: hslToHex(hue, sat * 0.9, light + 8.5),
    side3: hslToHex(hue, sat * 0.85, light + 5),
    ink: hslToHex(hue, Math.min(sat, 12), 95),
    muted: hslToHex(hue, Math.min(sat, 10), 70),
    line: hslToHex(hue, sat * 0.8, light + 13),
  };
}

function hexAlpha(hex: string, alpha: number): string {
  return `${hex}${Math.round(alpha * 255).toString(16).padStart(2, '0')}`;
}

export function computeThemeVariables(
  prefs: AppearancePreferences,
  mode: ResolvedThemeMode
): Record<string, string> {
  const surf = deriveSurfaceColors(prefs.tint, mode);
  const side = deriveSideColors(prefs.tint, prefs.secondary, mode);
  const hero = solveHeroPair(prefs.primary);
  const accent = hero.fill;
  const accentBright = ensureContrast(prefs.primary, surf.card, 3);
  const secBase =
    mode === 'light'
      ? ensureContrast(prefs.secondary, surf.card, 3)
      : luminance(prefs.secondary) < 0.25
        ? mixHex(prefs.secondary, '#ffffff', 0.45)
        : prefs.secondary;
  const secPair = solveFilledPair(secBase);
  const muted = ensureContrast(surf.muted, surf.card2, 4.6);
  const [cr, cg, cb] = hexToRgb(surf.card);

  return {
    '--bg': surf.bg,
    '--card': surf.card,
    '--card-2': surf.card2,
    '--well': surf.well,
    '--ink': surf.ink,
    '--ink-2': surf.ink2,
    '--muted': muted,
    '--card-glass': `rgba(${cr}, ${cg}, ${cb}, ${mode === 'light' ? 0.62 : 0.58})`,
    '--side': side.side,
    '--side-2': side.side2,
    '--side-3': side.side3,
    '--side-ink': side.ink,
    '--side-muted': ensureContrast(side.muted, side.side2, 4.6),
    '--side-line': side.line,
    '--accent': accent,
    '--accent-hi': mixHex(accent, hero.ink === '#ffffff' ? '#ffffff' : '#000000', 0.08),
    '--accent-ink': hero.ink,
    '--accent-bright': accentBright,
    '--accent-soft': mixHex(surf.card, prefs.primary, mode === 'light' ? 0.12 : 0.18),
    '--accent-text': ensureContrast(prefs.primary, surf.card, 4.6),
    '--accent-on-side': ensureContrast(prefs.primary, side.side2, 4.5),
    '--accent-2': secPair.fill,
    '--accent-2-ink': secPair.ink,
    '--accent-2-soft': mixHex(surf.card, secBase, mode === 'light' ? 0.22 : 0.2),
    '--text-scale': String(TEXT_SCALE_MAP[prefs.text]),
    '--glow': prefs.glow
      ? `0 8px ${Math.round(12 + prefs.glow)}px ${hexAlpha(accent, (prefs.glow / 30) * 0.8)}`
      : '0 0 0 transparent',
    '--font-head': prefs.head === 'oswald' ? "'Oswald', var(--font)" : 'var(--font)',
    '--radius': `${prefs.radius}px`,
    '--radius-sm': `${prefs.radius / 2}px`,
    '--ring-w': `${prefs.ring}px`,
  };
}

export function isLowContrastAccent(
  primaryHex: string,
  tintHex: string,
  mode: ResolvedThemeMode
): boolean {
  if (!HEX_COLOR_RE.test(primaryHex)) return false;
  const vars = computeThemeVariables({ ...DEFAULT_APPEARANCE, primary: primaryHex, tint: tintHex }, mode);
  return (
    contrastRatio(vars['--accent'], vars['--card']) < 3 &&
    contrastRatio(vars['--accent'], vars['--bg']) < 3
  );
}

export function resolvePalettePresetId(primary: string, secondary: string): string {
  return (
    PALETTE_PRESETS.find(
      (p) => p.primary.toLowerCase() === primary.toLowerCase() && p.secondary.toLowerCase() === secondary.toLowerCase()
    )?.id ?? 'custom'
  );
}

export function resolveBackgroundPresetId(tint: string): string {
  const clamped = clampBgTint(tint);
  return BACKGROUND_PRESETS.find((b) => clampBgTint(b.tint) === clamped)?.id ?? 'custom';
}

/* ============================================================================
   Sanitization & Persistence
   ============================================================================ */

function clampStep(val: unknown, min: number, max: number, fallback: number, step = 1): number {
  if (typeof val !== 'number' || !Number.isFinite(val)) return fallback;
  return Math.max(min, Math.min(max, Math.round(val / step) * step));
}

function sanitizeHex(val: unknown, fallback: string): string {
  return typeof val === 'string' && HEX_COLOR_RE.test(val) ? val.toLowerCase() : fallback;
}

function sanitizeAppearance(raw: unknown): AppearancePreferences {
  if (!raw || typeof raw !== 'object') {
    return { ...DEFAULT_APPEARANCE };
  }
  const obj = raw as Record<string, unknown>;
  const pick = <T extends string>(val: unknown, allowed: readonly T[], fb: T): T =>
    typeof val === 'string' && (allowed as readonly string[]).includes(val) ? (val as T) : fb;

  const primary = sanitizeHex(obj.primary, DEFAULT_APPEARANCE.primary);
  const secondary = sanitizeHex(obj.secondary, DEFAULT_APPEARANCE.secondary);
  const normalizedDensity: CanonicalDensityMode =
    obj.density === 'compact' ? 'compact' : 'comfortable';

  return {
    v: 1,
    theme: pick(obj.theme, ['light', 'dark', 'system'] as const, DEFAULT_APPEARANCE.theme),
    preset: resolvePalettePresetId(primary, secondary),
    primary,
    secondary,
    tint: clampBgTint(sanitizeHex(obj.tint, DEFAULT_APPEARANCE.tint)),
    text: pick(obj.text, ['S', 'M', 'L', 'XL'] as const, DEFAULT_APPEARANCE.text),
    glow: clampStep(obj.glow, 0, 30, DEFAULT_APPEARANCE.glow, 5),
    head: pick(obj.head, ['urbanist', 'oswald'] as const, DEFAULT_APPEARANCE.head),
    surface: pick(obj.surface, ['solid', 'glass'] as const, DEFAULT_APPEARANCE.surface),
    radius: clampStep(obj.radius, 0, 20, DEFAULT_APPEARANCE.radius, 2),
    density: normalizedDensity,
    ring: clampStep(obj.ring, 2, 4, DEFAULT_APPEARANCE.ring, 1),
    motion: pick(obj.motion, ['full', 'calm'] as const, DEFAULT_APPEARANCE.motion),
  };
}

function readStoredAppearance(): AppearancePreferences {
  if (typeof localStorage === 'undefined') return { ...DEFAULT_APPEARANCE };
  try {
    const raw = localStorage.getItem(APPEARANCE_STORAGE_KEY);
    if (raw) {
      return sanitizeAppearance(JSON.parse(raw));
    }
    const legacyTheme = localStorage.getItem(LEGACY_THEME_KEY);
    if (legacyTheme === 'light' || legacyTheme === 'dark' || legacyTheme === 'system') {
      return { ...DEFAULT_APPEARANCE, theme: legacyTheme };
    }
  } catch {
    // Fallback cleanly
  }
  return { ...DEFAULT_APPEARANCE };
}

function readStoredLandingRoute(): string {
  if (typeof localStorage === 'undefined') return '/dashboard';
  const stored = localStorage.getItem(LANDING_ROUTE_KEY);
  if (
    stored === '/dashboard' ||
    stored === '/transactions' ||
    stored === '/journals' ||
    stored === '/reports'
  ) {
    return stored;
  }
  return '/dashboard';
}

const currentAppearance = ref<AppearancePreferences>(readStoredAppearance());
const currentLandingRoute = ref<string>(readStoredLandingRoute());

export function resolveThemeMode(
  pref: ThemePreference = currentAppearance.value.theme
): ResolvedThemeMode {
  if (pref === 'light') return 'light';
  if (pref === 'dark') return 'dark';
  if (typeof window !== 'undefined' && window.matchMedia) {
    return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  }
  return 'dark';
}

export function applyVisualPreferences(prefs: AppearancePreferences = currentAppearance.value): void {
  if (typeof document === 'undefined') return;
  const root = document.documentElement;
  const resolved = resolveThemeMode(prefs.theme);
  const vars = computeThemeVariables(prefs, resolved);

  Object.entries(vars).forEach(([k, v]) => root.style.setProperty(k, v));
  root.dataset.theme = resolved;
  root.dataset.surface = prefs.surface;
  root.dataset.density = prefs.density;
  root.dataset.motion = prefs.motion;
  root.dataset.head = prefs.head;

  const tcMeta = document.querySelector('meta[name="theme-color"]');
  if (tcMeta) tcMeta.setAttribute('content', vars['--side']);
}

let persistTimer: ReturnType<typeof setTimeout> | null = null;
function persistAppearance(prefs: AppearancePreferences, immediate = false): void {
  const write = () => {
    try {
      if (typeof localStorage === 'undefined') return;
      const resolved = resolveThemeMode(prefs.theme);
      localStorage.setItem(
        APPEARANCE_STORAGE_KEY,
        JSON.stringify({ ...prefs, vars: computeThemeVariables(prefs, resolved) })
      );
      localStorage.setItem(LEGACY_THEME_KEY, prefs.theme);
    } catch {
      // Ignore storage denial
    }
  };
  if (persistTimer) {
    clearTimeout(persistTimer);
    persistTimer = null;
  }
  if (immediate) {
    write();
  } else {
    persistTimer = setTimeout(write, 180);
  }
}

let listenersAttached = false;
function ensureSystemAndStorageListeners(): void {
  if (listenersAttached || typeof window === 'undefined') return;
  listenersAttached = true;

  const mq = window.matchMedia?.('(prefers-color-scheme: dark)');
  mq?.addEventListener?.('change', () => {
    if (currentAppearance.value.theme === 'system') {
      applyVisualPreferences();
    }
  });

  window.addEventListener('storage', (e: StorageEvent) => {
    if (e.key === APPEARANCE_STORAGE_KEY) {
      currentAppearance.value = readStoredAppearance();
      applyVisualPreferences();
    } else if (e.key === LANDING_ROUTE_KEY) {
      currentLandingRoute.value = readStoredLandingRoute();
    }
  });
}

function scaleNumberToCode(scale: TextScale): TextSizeCode {
  if (scale <= 0.94) return 'S';
  if (scale <= 1.04) return 'M';
  if (scale <= 1.14) return 'L';
  return 'XL';
}

export function useTheme() {
  ensureSystemAndStorageListeners();

  const resolvedTheme = computed<ResolvedThemeMode>(() =>
    resolveThemeMode(currentAppearance.value.theme)
  );
  const isDark = computed(() => resolvedTheme.value === 'dark');
  const backgroundPresetId = computed(() => resolveBackgroundPresetId(currentAppearance.value.tint));
  const isPrimaryLowContrast = computed(() =>
    isLowContrastAccent(
      currentAppearance.value.primary,
      currentAppearance.value.tint,
      resolvedTheme.value
    )
  );

  const runThemeRipple = (
    triggerEl: HTMLElement | null | undefined,
    prevResolved: ResolvedThemeMode,
    nextResolved: ResolvedThemeMode,
    applyFn: () => void
  ) => {
    const doc = document as Document & {
      startViewTransition?: (cb: () => void) => { ready: Promise<void> };
    };

    if (
      prevResolved === nextResolved ||
      !triggerEl ||
      typeof doc.startViewTransition !== 'function' ||
      prefersReducedMotion()
    ) {
      applyFn();
      return;
    }

    const rect = triggerEl.getBoundingClientRect();
    const cx = rect.left + rect.width / 2;
    const cy = rect.top + rect.height / 2;
    const maxR = Math.hypot(Math.max(cx, window.innerWidth - cx), Math.max(cy, window.innerHeight - cy));

    try {
      const transition = doc.startViewTransition(applyFn);
      transition.ready
        .then(() => {
          document.documentElement.animate(
            {
              clipPath: [`circle(0px at ${cx}px ${cy}px)`, `circle(${maxR}px at ${cx}px ${cy}px)`],
            },
            {
              duration: 1200,
              easing: 'cubic-bezier(0.65, 0, 0.35, 1)',
              pseudoElement: '::view-transition-new(root)',
            }
          );
        })
        .catch(() => {
          // Graceful fallback if aborted
        });
    } catch {
      applyFn();
    }
  };

  const patchAppearance = (
    patch: Partial<AppearancePreferences>,
    options: { triggerEl?: HTMLElement | null; immediate?: boolean } = {}
  ) => {
    const prevResolved = resolveThemeMode(currentAppearance.value.theme);
    const merged = sanitizeAppearance({ ...currentAppearance.value, ...patch });
    const nextResolved = resolveThemeMode(merged.theme);

    const applyFn = () => {
      currentAppearance.value = merged;
      applyVisualPreferences(merged);
      persistAppearance(merged, options.immediate ?? true);
    };

    runThemeRipple(options.triggerEl, prevResolved, nextResolved, applyFn);
  };

  const resetAppearance = (triggerEl?: HTMLElement | null) => {
    patchAppearance({ ...DEFAULT_APPEARANCE }, { triggerEl, immediate: true });
  };

  const setTheme = (nextTheme: ThemePreference, triggerEl?: HTMLElement | null) => {
    const prevResolved = resolveThemeMode(currentAppearance.value.theme);
    const nextResolved = resolveThemeMode(nextTheme);
    if (currentAppearance.value.theme === nextTheme && prevResolved === nextResolved) return;
    patchAppearance({ theme: nextTheme }, { triggerEl, immediate: true });
  };

  const toggleTheme = (triggerEl?: HTMLElement | null) => {
    setTheme(isDark.value ? 'light' : 'dark', triggerEl);
  };

  const setSurface = (surface: SurfaceMode) => {
    patchAppearance({ surface }, { immediate: true });
  };

  const setDensity = (density: DensityMode) => {
    const canonical: CanonicalDensityMode = density === 'compact' ? 'compact' : 'comfortable';
    patchAppearance({ density: canonical }, { immediate: true });
  };

  const setScale = (scale: TextScale) => {
    patchAppearance({ text: scaleNumberToCode(scale) }, { immediate: true });
  };

  const setTextSize = (size: TextSizeCode) => {
    patchAppearance({ text: size }, { immediate: true });
  };

  const setDefaultLandingRoute = (routePath: string) => {
    currentLandingRoute.value = routePath;
    try {
      if (typeof localStorage !== 'undefined') {
        localStorage.setItem(LANDING_ROUTE_KEY, routePath);
      }
    } catch {
      // Ignore storage denial
    }
  };

  return {
    appearance: currentAppearance,
    theme: resolvedTheme,
    themePreference: computed(() => currentAppearance.value.theme),
    surface: computed(() => currentAppearance.value.surface),
    density: computed(() => currentAppearance.value.density),
    textSize: computed(() => currentAppearance.value.text),
    textScale: computed(() => TEXT_SCALE_MAP[currentAppearance.value.text]),
    defaultLandingRoute: currentLandingRoute,
    backgroundPresetId,
    isPrimaryLowContrast,
    isDark,
    patchAppearance,
    resetAppearance,
    setTheme,
    toggleTheme,
    setSurface,
    setDensity,
    setScale,
    setTextSize,
    setDefaultLandingRoute,
  };
}
