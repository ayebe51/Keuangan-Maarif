<script setup lang="ts">
import { computed, ref } from 'vue';
import { ArrowRight } from 'lucide-vue-next';
import { useCardLift, useHeroGridShimmer } from '@/composables/useMotionEffects';

const props = withDefaults(
  defineProps<{
    variant?: 'default' | 'hero';
    highlightTone?: 'good' | 'warn' | 'bad' | null;
    flush?: boolean;
    lift?: boolean;
    footerLabel?: string;
    footerTo?: string;
  }>(),
  {
    variant: 'default',
    highlightTone: null,
    flush: false,
    lift: false,
    footerLabel: undefined,
    footerTo: undefined,
  }
);

const cardRef = ref<HTMLElement | null>(null);
const gridRef = ref<HTMLElement | null>(null);
const isHero = computed(() => props.variant === 'hero');
const enableLift = computed(() => props.lift);

useHeroGridShimmer(gridRef, isHero);
useCardLift(cardRef, enableLift);
</script>

<template>
  <article
    ref="cardRef"
    :class="[
      isHero ? 'maarif-hero-card' : 'maarif-card',
      !isHero && highlightTone ? `maarif-card--tone-${highlightTone}` : '',
      'flex flex-col min-w-0 overflow-hidden',
    ]"
    :data-lift="lift ? 'true' : undefined"
  >
    <span v-if="isHero" ref="gridRef" class="hero-grid-overlay" aria-hidden="true" />

    <div :class="[flush ? 'p-0' : 'p-[var(--pad)]', 'flex-1 flex flex-col min-w-0 relative z-[1]']">
      <slot />
    </div>

    <RouterLink
      v-if="footerLabel && footerTo"
      :to="footerTo"
      :class="[
        'flex items-center justify-between gap-2.5 min-h-[44px] px-[var(--pad)] text-[length:var(--fs-md)] font-semibold transition-colors duration-200 relative z-[1] group',
        isHero
          ? 'bg-[var(--hero-footer-bg)] hover:bg-[var(--hero-footer-hover)] text-[var(--accent-ink)] border-t border-[var(--hero-line)]'
          : 'bg-[var(--card-2)] hover:bg-[var(--well)] text-[var(--ink-2)] hover:text-[var(--ink)] border-t border-[var(--line)]',
      ]"
    >
      <span>{{ footerLabel }}</span>
      <ArrowRight
        class="w-4 h-4 shrink-0 transition-transform duration-200 ease-[var(--ease)] group-hover:translate-x-[3px]"
        aria-hidden="true"
      />
    </RouterLink>
    <slot v-else name="footer" />
  </article>
</template>
