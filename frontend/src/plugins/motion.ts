import gsap from 'gsap';

/**
 * Embrix Motion Engine Choreography (Adapted cleanly for LP Ma'arif Accounting UI)
 */
export const EMBRIX_PACE = 1.5;

export const springPresets = {
  bounce: {
    type: 'spring' as const,
    stiffness: 300,
    damping: 20,
    mass: 0.8,
  },
  smooth: {
    type: 'spring' as const,
    stiffness: 200,
    damping: 25,
    mass: 1.0,
  },
  cardStagger: (index: number) => ({
    initial: { opacity: 0, y: 24, scale: 0.97 },
    enter: {
      opacity: 1,
      y: 0,
      scale: 1,
      transition: {
        delay: index * 55,
        type: 'spring' as const,
        stiffness: 220,
        damping: 22,
      },
    },
  }),
};

export function prefersReducedMotion(): boolean {
  if (typeof window === 'undefined') return true;
  if (typeof import.meta !== 'undefined' && import.meta.env?.MODE === 'test') return true;
  if (document.documentElement.dataset.motion === 'calm') return true;
  return window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
}

export function isFinePointer(): boolean {
  if (typeof window === 'undefined') return false;
  return window.matchMedia?.('(hover: hover) and (pointer: fine)').matches ?? false;
}

export function isMobileViewport(): boolean {
  if (typeof window === 'undefined') return false;
  return window.matchMedia?.('(max-width: 760px)').matches ?? false;
}

export function motionDuration(seconds: number): number {
  return prefersReducedMotion() ? 0 : seconds;
}

/**
 * Elastic Liquid Navigation Pill / Underline / Tabbar Slider
 * Asymmetric leading edge (0.36s power3.out) vs trailing edge (0.55s power3.inOut)
 */
export interface PillRect {
  l: number;
  r: number;
  t: number;
  b: number;
}

const pillStates = new WeakMap<HTMLElement, { last?: PillRect; current?: PillRect }>();

export function moveElasticPill(
  pillEl: HTMLElement | null,
  targetEl: HTMLElement | null,
  options: { animate?: boolean; radius?: number; lineOnly?: boolean } = {}
): void {
  if (!pillEl) return;
  const parent = pillEl.parentElement;
  if (!parent || !targetEl || !targetEl.offsetWidth) {
    gsap.set(pillEl, { opacity: 0 });
    return;
  }

  const { animate = true, radius = 12, lineOnly = false } = options;
  const parentW = parent.scrollWidth > parent.clientWidth ? parent.scrollWidth : parent.offsetWidth;
  const parentH = parent.scrollHeight > parent.clientHeight ? parent.scrollHeight : parent.offsetHeight;

  const targetRect: PillRect = lineOnly
    ? {
        l: targetEl.offsetLeft,
        r: Math.max(0, parentW - (targetEl.offsetLeft + targetEl.offsetWidth)),
        t: 0,
        b: 0,
      }
    : {
        l: targetEl.offsetLeft,
        r: Math.max(0, parentW - (targetEl.offsetLeft + targetEl.offsetWidth)),
        t: targetEl.offsetTop,
        b: Math.max(0, parentH - (targetEl.offsetTop + targetEl.offsetHeight)),
      };

  const toClip = (rect: PillRect) =>
    `inset(${rect.t}px ${rect.r}px ${rect.b}px ${rect.l}px round ${radius}px)`;

  const store = pillStates.get(pillEl) ?? {};
  const prev = store.last;
  store.last = targetRect;

  if (!animate || prefersReducedMotion() || !prev) {
    if (store.current) gsap.killTweensOf(store.current);
    store.current = { ...targetRect };
    pillStates.set(pillEl, store);
    gsap.set(pillEl, { clipPath: toClip(targetRect), opacity: 1 });
    return;
  }

  const state = store.current ?? { ...prev };
  store.current = state;
  pillStates.set(pillEl, store);
  gsap.killTweensOf(state);

  const vertical = Math.abs(targetRect.t - prev.t) > Math.abs(targetRect.l - prev.l);
  const forward = vertical ? targetRect.t > prev.t : targetRect.l > prev.l;
  const [leadEdge, trailEdge] = vertical
    ? forward
      ? (['b', 't'] as const)
      : (['t', 'b'] as const)
    : forward
      ? (['r', 'l'] as const)
      : (['l', 'r'] as const);
  const crossEdges = vertical ? (['l', 'r'] as const) : (['t', 'b'] as const);

  const applyClip = () => gsap.set(pillEl, { clipPath: toClip(state), opacity: 1 });

  gsap.to(state, { [leadEdge]: targetRect[leadEdge], duration: 0.36, ease: 'power3.out', onUpdate: applyClip });
  gsap.to(state, { [trailEdge]: targetRect[trailEdge], duration: 0.55, ease: 'power3.inOut', onUpdate: applyClip });
  gsap.to(state, {
    [crossEdges[0]]: targetRect[crossEdges[0]],
    [crossEdges[1]]: targetRect[crossEdges[1]],
    duration: 0.45,
    ease: 'power3.inOut',
    onUpdate: applyClip,
  });
}

let waitObserver: IntersectionObserver | null = null;

function revealSingleElement(
  el: HTMLElement,
  kind: 'card' | 'tile',
  delay: number,
  index: number,
  fromBelowFold: boolean
) {
  if (isMobileViewport()) {
    gsap.fromTo(
      el,
      { opacity: 0, y: fromBelowFold ? 14 : 0 },
      {
        opacity: 1,
        y: 0,
        duration: motionDuration((fromBelowFold ? 0.7 : 0.55) * EMBRIX_PACE),
        ease: fromBelowFold ? 'expo.out' : 'sine.out',
        delay: motionDuration(delay),
        clearProps: 'transform,opacity',
      }
    );
    return;
  }

  if (kind === 'tile') {
    gsap.fromTo(
      el,
      { opacity: 0, y: 30, rotation: index % 2 ? 1.6 : -1.6, scale: 0.97 },
      {
        opacity: 1,
        y: 0,
        rotation: 0,
        scale: 1,
        duration: motionDuration(0.85 * EMBRIX_PACE),
        ease: 'back.out(1.15)',
        delay: motionDuration(delay),
        clearProps: 'transform,opacity',
      }
    );
  } else {
    gsap.fromTo(
      el,
      { opacity: 0, y: fromBelowFold ? 34 : 24, scale: 0.97, transformOrigin: '50% 0%' },
      {
        opacity: 1,
        y: 0,
        scale: 1,
        duration: motionDuration(0.95 * EMBRIX_PACE),
        ease: 'expo.out',
        delay: motionDuration(delay),
        clearProps: 'transform,opacity',
      }
    );
  }
}

function getRowColDelays(els: HTMLElement[], rowStep = 0.075 * EMBRIX_PACE, colStep = 0.055 * EMBRIX_PACE, cap = 0.6 * EMBRIX_PACE) {
  const ordered = els
    .map((el) => ({ el, rect: el.getBoundingClientRect() }))
    .sort((a, b) => a.rect.top - b.rect.top || a.rect.left - b.rect.left);

  let row = -1;
  let lastTop = -Infinity;
  let col = 0;
  const map = new Map<HTMLElement, number>();
  for (const item of ordered) {
    if (item.rect.top - lastTop > 40) {
      row += 1;
      lastTop = item.rect.top;
      col = 0;
    } else {
      col += 1;
    }
    map.set(item.el, Math.min(cap, row * rowStep + col * colStep));
  }
  return map;
}

/**
 * Embrix Spatial Row-Column Stagger & Scroll Reveal
 */
export function animateSpatialEntrance(
  elements: HTMLElement[],
  kind: 'card' | 'tile' = 'card',
  baseDelay = 0
): void {
  if (!elements.length) return;
  gsap.killTweensOf(elements);
  if (prefersReducedMotion()) {
    gsap.set(elements, { opacity: 1, clearProps: 'transform' });
    return;
  }

  const belowFoldThreshold = typeof window !== 'undefined' ? window.innerHeight * 0.92 : 900;
  const above = elements.filter((el) => el.getBoundingClientRect().top <= belowFoldThreshold);
  const below = elements.filter((el) => el.getBoundingClientRect().top > belowFoldThreshold);

  const delays = getRowColDelays(above);
  above.forEach((el, index) => {
    const d = baseDelay + (isMobileViewport() ? Math.min(0.3 * EMBRIX_PACE, index * 0.035 * EMBRIX_PACE) : (delays.get(el) ?? 0));
    revealSingleElement(el, kind, d, index, false);
  });

  if (below.length > 0 && typeof IntersectionObserver !== 'undefined') {
    waitObserver ??= new IntersectionObserver(
      (entries) => {
        const visible = entries.filter((entry) => entry.isIntersecting).map((entry) => entry.target as HTMLElement);
        if (!visible.length) return;
        const batchDelays = getRowColDelays(visible, 0.07 * EMBRIX_PACE, 0.06 * EMBRIX_PACE, 0.35 * EMBRIX_PACE);
        visible.forEach((target, idx) => {
          waitObserver?.unobserve(target);
          const k = (target.dataset.wait as 'card' | 'tile') || 'card';
          delete target.dataset.wait;
          revealSingleElement(target, k, batchDelays.get(target) ?? 0, idx, true);
        });
      },
      { rootMargin: '0px 0px -8% 0px', threshold: 0.01 }
    );

    below.forEach((el, idx) => {
      el.dataset.wait = kind;
      gsap.set(el, { opacity: 0 });
      waitObserver?.observe(el);
      // Safety fallback ensures no element ever stays trapped at opacity: 0 without scroll
      gsap.delayedCall(motionDuration(0.85 + Math.min(0.4, idx * 0.06)), () => {
        if (el.dataset.wait) {
          waitObserver?.unobserve(el);
          const k = (el.dataset.wait as 'card' | 'tile') || 'card';
          delete el.dataset.wait;
          revealSingleElement(el, k, 0, idx, true);
        }
      });
    });
  } else {
    below.forEach((el, idx) => revealSingleElement(el, kind, baseDelay + idx * 0.05, idx, true));
  }
}

/**
 * Embrix Fade List Reveal (Eo) for table rows, settings rows, and catalog items
 */
export function animateFadeList(
  elements: HTMLElement[],
  options: { stagger?: number; delay?: number; maxItems?: number } = {}
): void {
  const { stagger = 0.03, delay = 0.12, maxItems = 18 } = options;
  const targets = elements.slice(0, maxItems);
  if (!targets.length) return;
  gsap.killTweensOf(targets);

  if (prefersReducedMotion()) {
    gsap.set(targets, { opacity: 1 });
    return;
  }

  gsap.fromTo(
    targets,
    { opacity: 0 },
    {
      opacity: 1,
      duration: motionDuration(0.42 * EMBRIX_PACE),
      ease: 'sine.out',
      stagger: motionDuration(Math.min(stagger, 0.03) * EMBRIX_PACE),
      delay: motionDuration(delay * EMBRIX_PACE),
      clearProps: 'opacity',
    }
  );
}

/**
 * Embrix Directional Route / Sub-Tab Transition (fu)
 */
export function animateDirectionalSwap(el: HTMLElement | null, direction: 1 | -1 = 1): void {
  if (!el) return;
  gsap.killTweensOf(el);

  if (prefersReducedMotion()) {
    gsap.set(el, { opacity: 1, clearProps: 'transform' });
    return;
  }

  if (isMobileViewport()) {
    gsap.fromTo(
      el,
      { opacity: 0.35 },
      { opacity: 1, duration: motionDuration(0.4), ease: 'sine.out', overwrite: 'auto', clearProps: 'opacity' }
    );
    return;
  }

  gsap.fromTo(
    el,
    { x: direction * 22, opacity: 0.72 },
    {
      x: 0,
      opacity: 1,
      duration: motionDuration(0.55),
      ease: 'expo.out',
      overwrite: 'auto',
      clearProps: 'transform,opacity',
    }
  );
}

/**
 * Embrix Progress / Meter Fill Reveal
 */
export function animateMeterBar(fillEl: HTMLElement | null, ratio: number): void {
  if (!fillEl) return;
  const clamped = Math.max(0, Math.min(1, ratio));
  gsap.killTweensOf(fillEl);
  if (prefersReducedMotion()) {
    gsap.set(fillEl, { scaleX: clamped });
    return;
  }
  gsap.fromTo(
    fillEl,
    { scaleX: 0 },
    {
      scaleX: clamped,
      duration: motionDuration(0.95),
      delay: motionDuration(0.12),
      ease: 'expo.out',
      overwrite: 'auto',
    }
  );
}

/**
 * Embrix Shell Entrance Timeline (.side, .top, .app-stage, .mobile-tabbar)
 */
export function animateShellMount(rootEl: HTMLElement | null): void {
  if (!rootEl || prefersReducedMotion()) return;

  const tl = gsap.timeline();
  if (isMobileViewport()) {
    const topChildren = rootEl.querySelectorAll('header button, header a');
    if (topChildren.length) {
      tl.fromTo(topChildren, { opacity: 0 }, { opacity: 1, duration: 0.6, ease: 'sine.out', stagger: 0.04, clearProps: 'opacity' });
    }
    const tabbar = rootEl.querySelector('.mobile-tabbar');
    if (tabbar) {
      tl.fromTo(tabbar, { y: 90 }, { y: 0, duration: 0.7, ease: 'expo.out', clearProps: 'transform' }, 0.2);
    }
  } else {
    const sideItems = rootEl.querySelectorAll('.side__brand, .side__search, .side__item, .side__group, .promo');
    if (sideItems.length) {
      tl.fromTo(
        sideItems,
        { opacity: 0, x: -14 },
        { opacity: 1, x: 0, duration: 0.6, ease: 'expo.out', stagger: 0.03, clearProps: 'transform,opacity' },
        0
      );
    }
    const stage = rootEl.querySelector('.app-stage');
    if (stage) {
      tl.fromTo(stage, { y: 24, opacity: 0 }, { y: 0, opacity: 1, duration: 0.85, ease: 'expo.out', clearProps: 'transform,opacity' }, 0);
    }
  }
}

/**
 * Validation Error Horizontal Shake
 */
export function triggerValidationShake(el: HTMLElement | null): void {
  if (!el || prefersReducedMotion()) return;
  gsap.fromTo(
    el,
    { x: 0 },
    {
      keyframes: { x: [0, -8, 7, -5, 3, 0] },
      duration: 0.42,
      ease: 'power2.out',
      clearProps: 'transform',
    }
  );
}

/**
 * Icon Bounce Feedback on Click (0.55s back.out(3), scale 0.7 -> 1)
 */
export function triggerIconBounce(el: HTMLElement | null): void {
  if (!el || prefersReducedMotion()) return;
  const target = el.querySelector('svg') ?? el;
  gsap.fromTo(
    target,
    { scale: 0.7 },
    { scale: 1, duration: 0.55, ease: 'back.out(3)', overwrite: true, clearProps: 'transform' }
  );
}

/**
 * Value Flash Bounce on Update
 */
export function triggerValueFlash(el: HTMLElement | null): void {
  if (!el) return;
  el.classList.remove('is-flash');
  void el.offsetWidth;
  el.classList.add('is-flash');
  if (!prefersReducedMotion()) {
    gsap.fromTo(
      el,
      { y: -4, scale: 1.08 },
      { y: 0, scale: 1, duration: 0.55, ease: 'back.out(2.4)', overwrite: 'auto', clearProps: 'transform' }
    );
  }
}

/**
 * Floating Delta Feedback ("+Rp 852.000,00")
 */
export function spawnFloatingDelta(
  anchorEl: HTMLElement | null,
  label: string,
  tone: 'good' | 'bad' = 'good'
): void {
  if (!anchorEl || prefersReducedMotion()) return;
  const rect = anchorEl.getBoundingClientRect();
  const badge = document.createElement('span');
  badge.className = 'float-up-badge';
  badge.textContent = label;
  badge.setAttribute('aria-hidden', 'true');
  if (tone === 'bad') {
    badge.style.color = 'var(--bad)';
  }
  badge.style.left = `${rect.left + rect.width / 2}px`;
  badge.style.top = `${rect.top}px`;
  document.body.append(badge);

  gsap.fromTo(
    badge,
    { opacity: 0, y: 6, xPercent: -50, scale: 0.9 },
    {
      keyframes: [
        { opacity: 1, y: -12, scale: 1, duration: 0.35, ease: 'back.out(2)' },
        { opacity: 0, y: -40, duration: 0.8, ease: 'power2.in', delay: 0.6 },
      ],
      onComplete: () => badge.remove(),
    }
  );
}
