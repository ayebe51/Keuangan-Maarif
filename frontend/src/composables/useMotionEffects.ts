import { nextTick, onMounted, onUnmounted, watch, type Ref, type WatchSource } from 'vue';
import gsap from 'gsap';
import {
  animateDirectionalSwap,
  animateFadeList,
  animateMeterBar,
  animateSpatialEntrance,
  isFinePointer,
  motionDuration,
  prefersReducedMotion,
} from '@/plugins/motion';
import { formatRupiah } from '@/composables/useMoney';

/**
 * Split-character heading reveal (0.85s power4.out, stagger 0.022s; preserves aria-label).
 */
export function useSplitHeading(elRef: Ref<HTMLElement | null>, textSource?: Ref<string>) {
  const runSplit = () => {
    const el = elRef.value;
    if (!el) return;
    const rawText = (textSource?.value ?? el.dataset.text ?? el.textContent ?? '').trim();
    if (!rawText) return;

    el.setAttribute('aria-label', rawText);

    if (prefersReducedMotion()) {
      el.textContent = rawText;
      return;
    }

    el.innerHTML = rawText
      .split(/\s+/)
      .map(
        (word) =>
          `<span class="split-word" aria-hidden="true">${[...word]
            .map((ch) => `<span class="split-ch">${escapeHtml(ch)}</span>`)
            .join('')}</span>`
      )
      .join(' ');

    const chars = el.querySelectorAll('.split-ch');
    gsap.fromTo(
      chars,
      { yPercent: 115, rotation: 6 },
      {
        yPercent: 0,
        rotation: 0,
        duration: 0.85,
        ease: 'power4.out',
        stagger: 0.022,
        clearProps: 'transform',
      }
    );
  };

  onMounted(runSplit);
  if (textSource) {
    watch(textSource, runSplit);
  }
}

function escapeHtml(text: string): string {
  return text.replace(/[&<>"']/g, (ch) => {
    const map: Record<string, string> = {
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;',
    };
    return map[ch] ?? ch;
  });
}

/**
 * Embrix Ambient 26x26px grid square shimmer inside the featured Hero card.
 */
export function useHeroGridShimmer(gridRef: Ref<HTMLElement | null>, enabled: Ref<boolean>) {
  let active = false;
  let timerCall: gsap.core.Tween | null = null;

  const spawnSquare = () => {
    if (!active || !gridRef.value || prefersReducedMotion()) return;
    const sq = document.createElement('i');
    sq.className = 'hero-sq';
    sq.style.left = `${Math.floor(Math.random() * 7) * 26 + 1}px`;
    sq.style.top = `${Math.floor(Math.random() * 3) * 26 + 1}px`;
    gridRef.value.append(sq);

    gsap.fromTo(
      sq,
      { opacity: 0 },
      {
        opacity: 1,
        duration: 1.4,
        ease: 'sine.inOut',
        yoyo: true,
        repeat: 1,
        onComplete: () => sq.remove(),
      }
    );

    timerCall = gsap.delayedCall(1.2 + Math.random() * 1.6, spawnSquare);
  };

  onMounted(() => {
    if (!enabled.value || prefersReducedMotion()) return;
    active = true;
    timerCall = gsap.delayedCall(2, spawnSquare);
  });

  onUnmounted(() => {
    active = false;
    timerCall?.kill();
    gridRef.value?.querySelectorAll('.hero-sq').forEach((n) => n.remove());
  });
}

/**
 * Embrix Fine-pointer magnetic cursor attraction (quickTo 0.5s, *0.2 / *0.28).
 */
export function useMagnetic(elRef: Ref<HTMLElement | null>, enabled = true) {
  let cleanup: (() => void) | null = null;

  onMounted(() => {
    const el = elRef.value;
    if (!enabled || !el || !isFinePointer() || prefersReducedMotion()) return;

    const xTo = gsap.quickTo(el, 'x', { duration: 0.5, ease: 'power3.out' });
    const yTo = gsap.quickTo(el, 'y', { duration: 0.5, ease: 'power3.out' });

    const onMove = (e: PointerEvent) => {
      if (prefersReducedMotion()) return;
      const r = el.getBoundingClientRect();
      xTo((e.clientX - r.left - r.width / 2) * 0.2);
      yTo((e.clientY - r.top - r.height / 2) * 0.28);
    };

    const onLeave = () => {
      xTo(0);
      yTo(0);
    };

    el.addEventListener('pointermove', onMove);
    el.addEventListener('pointerleave', onLeave);

    cleanup = () => {
      el.removeEventListener('pointermove', onMove);
      el.removeEventListener('pointerleave', onLeave);
    };
  });

  onUnmounted(() => {
    cleanup?.();
  });
}

/**
 * Embrix Fine-pointer subtle hover lift (y: -4, 0.45s power3.out; leave: 0.5s).
 */
export function useCardLift(elRef: Ref<HTMLElement | null>, enabled: Ref<boolean>) {
  let cleanup: (() => void) | null = null;

  onMounted(() => {
    const el = elRef.value;
    if (!enabled.value || !el || !isFinePointer() || prefersReducedMotion()) return;

    const onEnter = () => {
      if (prefersReducedMotion()) return;
      gsap.to(el, { y: -4, duration: 0.45, ease: 'power3.out', overwrite: 'auto' });
    };

    const onLeave = () => {
      gsap.to(el, { y: 0, duration: 0.5, ease: 'power3.out', overwrite: 'auto', clearProps: 'transform' });
    };

    el.addEventListener('pointerenter', onEnter);
    el.addEventListener('pointerleave', onLeave);

    cleanup = () => {
      el.removeEventListener('pointerenter', onEnter);
      el.removeEventListener('pointerleave', onLeave);
    };
  });

  onUnmounted(() => {
    cleanup?.();
  });
}

/**
 * Visual count-up for KPI / Stat numbers that ALWAYS settles on exact canonical backend value.
 */
export function useCountUp(
  elRef: Ref<HTMLElement | null>,
  canonicalValue: Ref<string>,
  options: {
    withPrefix?: boolean;
    showPlus?: boolean;
    delay?: number;
    mode?: 'rupiah' | 'integer';
  } = {}
) {
  const { withPrefix = true, showPlus = false, delay = 0, mode = 'rupiah' } = options;

  const formatCanonical = (raw: string): string => {
    if (mode === 'integer') {
      const n = Math.round(Number(raw));
      return Number.isFinite(n) ? n.toLocaleString('id-ID') : raw;
    }
    return formatRupiah(raw, { withPrefix, showPlus });
  };

  const animateValue = () => {
    const el = elRef.value;
    if (!el) return;
    const exactFormatted = formatCanonical(canonicalValue.value);

    if (prefersReducedMotion()) {
      el.textContent = exactFormatted;
      return;
    }

    const numericPreview = Number(canonicalValue.value);
    if (!Number.isFinite(numericPreview) || numericPreview === 0) {
      el.textContent = exactFormatted;
      return;
    }

    const state = { v: 0 };
    gsap.to(state, {
      v: numericPreview,
      duration: motionDuration(mode === 'integer' ? 0.9 : 1.2),
      delay: motionDuration(delay),
      ease: 'power3.out',
      onUpdate: () => {
        if (elRef.value) {
          elRef.value.textContent =
            mode === 'integer'
              ? Math.round(state.v).toLocaleString('id-ID')
              : formatRupiah(state.v.toFixed(2), { withPrefix, showPlus });
        }
      },
      onComplete: () => {
        if (elRef.value) {
          elRef.value.textContent = exactFormatted;
        }
      },
    });
  };

  onMounted(animateValue);
  watch([canonicalValue, elRef], animateValue);
}

/**
 * Reusable Embrix Page & Sub-Tab Choreographer
 * Runs spatial card entrance, tile entrance, list/row fade stagger, and meter reveal
 * on mount AND on tab/data updates — never leaving elements stuck at opacity: 0.
 */
export function usePageMotion(
  rootRef: Ref<HTMLElement | null>,
  triggers: WatchSource<unknown>[] = [],
  options: {
    directionalTargetRef?: Ref<HTMLElement | null>;
    tabOrder?: () => number;
  } = {}
) {
  let prevOrder = options.tabOrder ? options.tabOrder() : 0;

  const play = async (withDirectionalSwap = false) => {
    await nextTick();
    const root = rootRef.value;
    if (!root) return;

    if (withDirectionalSwap && options.directionalTargetRef?.value) {
      const nextOrder = options.tabOrder ? options.tabOrder() : prevOrder + 1;
      const dir: 1 | -1 = nextOrder >= prevOrder ? 1 : -1;
      prevOrder = nextOrder;
      animateDirectionalSwap(options.directionalTargetRef.value, dir);
    }

    const cards = Array.from(root.querySelectorAll<HTMLElement>('.maarif-card, [data-animate="card"]'));
    if (cards.length) {
      animateSpatialEntrance(cards, 'card');
    }

    const tiles = Array.from(root.querySelectorAll<HTMLElement>('[data-animate="tile"]'));
    if (tiles.length) {
      animateSpatialEntrance(tiles, 'tile', 0.05);
    }

    const rows = Array.from(root.querySelectorAll<HTMLElement>('.row-set, .aset, .maarif-table tbody tr, [data-animate="row"]'));
    if (rows.length) {
      animateFadeList(rows, { delay: 0.08 });
    }

    const meters = Array.from(root.querySelectorAll<HTMLElement>('.meter > i[data-ratio]'));
    meters.forEach((fill) => {
      const ratio = Number(fill.dataset.ratio ?? '0');
      if (Number.isFinite(ratio)) {
        animateMeterBar(fill, ratio);
      }
    });
  };

  onMounted(() => {
    play(false);
  });

  if (triggers.length > 0) {
    watch(triggers, () => {
      play(true);
    });
  }

  return { replayMotion: play };
}
