<script setup lang="ts">
import { computed, ref } from 'vue';
import { formatRupiah } from '@/composables/useMoney';
import { useCountUp } from '@/composables/useMotionEffects';

const props = withDefaults(
  defineProps<{
    value: string | number | null | undefined;
    mode?: 'rupiah' | 'integer';
    withPrefix?: boolean;
    showPlus?: boolean;
    delay?: number;
  }>(),
  {
    mode: 'rupiah',
    withPrefix: true,
    showPlus: false,
    delay: 0,
  }
);

const numRef = ref<HTMLElement | null>(null);
const normalized = computed(() => String(props.value ?? (props.mode === 'integer' ? '0' : '0.00')));

const initialText = computed(() => {
  if (props.mode === 'integer') {
    const n = Math.round(Number(normalized.value));
    return Number.isFinite(n) ? n.toLocaleString('id-ID') : normalized.value;
  }
  return formatRupiah(normalized.value, {
    withPrefix: props.withPrefix,
    showPlus: props.showPlus,
  });
});

useCountUp(numRef, normalized, {
  withPrefix: props.withPrefix,
  showPlus: props.showPlus,
  delay: props.delay,
  mode: props.mode,
});
</script>

<template>
  <span ref="numRef" class="font-mono-num tabular-nums">{{ initialText }}</span>
</template>
