<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
  defineProps<{
    tone?: 'good' | 'warn' | 'bad' | 'info' | 'neutral' | 'gold';
    plain?: boolean;
  }>(),
  {
    tone: 'neutral',
    plain: false,
  }
);

const toneClasses = computed(() => {
  switch (props.tone) {
    case 'good':
      return {
        wrap: 'bg-[var(--card-2)] text-[var(--ink)] shadow-[inset_0_0_0_1px_var(--line)]',
        dot: 'bg-[var(--live)]',
      };
    case 'warn':
    case 'gold':
      return {
        wrap: 'bg-[var(--warn-soft)] text-[var(--warn)]',
        dot: 'bg-[var(--warn)]',
      };
    case 'bad':
      return {
        wrap: 'bg-[var(--bad-soft)] text-[var(--bad)]',
        dot: 'bg-[var(--bad)]',
      };
    case 'info':
      return {
        wrap: 'bg-[var(--info-soft)] text-[var(--info)]',
        dot: 'bg-[var(--info)]',
      };
    default:
      return {
        wrap: 'bg-[var(--card-2)] text-[var(--ink-2)] shadow-[inset_0_0_0_1px_var(--line)]',
        dot: 'bg-[var(--muted)]',
      };
  }
});
</script>

<template>
  <span
    :class="[
      'inline-flex items-center gap-[5px] h-[26px] px-2.5 rounded-[8px] text-[length:var(--fs-xs)] font-semibold whitespace-nowrap',
      toneClasses.wrap,
    ]"
  >
    <span v-if="!plain" :class="['w-1.5 h-1.5 rounded-full shrink-0', toneClasses.dot]" aria-hidden="true" />
    <slot />
  </span>
</template>
