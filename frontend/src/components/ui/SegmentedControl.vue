<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { moveElasticPill } from '@/plugins/motion';

export interface SegmentOption {
  value: string;
  label: string;
}

const props = withDefaults(
  defineProps<{
    modelValue: string;
    options: SegmentOption[];
    accent?: boolean;
    ariaLabel?: string;
  }>(),
  {
    accent: false,
    ariaLabel: 'Pilihan filter',
  }
);

const emit = defineEmits<{
  'update:modelValue': [value: string];
}>();

const containerRef = ref<HTMLElement | null>(null);
const thumbRef = ref<HTMLElement | null>(null);
let observer: ResizeObserver | null = null;

function syncThumb(animate = true) {
  const activeBtn = containerRef.value?.querySelector<HTMLElement>('[aria-pressed="true"]') ?? null;
  moveElasticPill(thumbRef.value, activeBtn, { animate, radius: 999 });
}

watch(
  () => props.modelValue,
  async () => {
    await nextTick();
    syncThumb(true);
  }
);

onMounted(() => {
  syncThumb(false);
  if (typeof ResizeObserver !== 'undefined' && containerRef.value) {
    observer = new ResizeObserver(() => syncThumb(false));
    observer.observe(containerRef.value);
  }
});

onUnmounted(() => {
  observer?.disconnect();
});
</script>

<template>
  <div
    ref="containerRef"
    role="group"
    :aria-label="ariaLabel"
    class="relative inline-flex items-center p-[3px] rounded-full bg-[var(--card-2)] shadow-[inset_0_0_0_1px_var(--line-ctl)] overflow-x-auto max-w-full"
  >
    <span
      ref="thumbRef"
      aria-hidden="true"
      :class="[
        'absolute inset-0 pointer-events-none opacity-0',
        accent ? 'bg-[var(--accent)] shadow-[var(--glow)]' : 'bg-[var(--ink)]',
      ]"
    />
    <button
      v-for="opt in options"
      :key="opt.value"
      type="button"
      :aria-pressed="modelValue === opt.value"
      :class="[
        'relative z-[1] h-[30px] px-3.5 rounded-full text-[length:var(--fs-sm)] font-semibold whitespace-nowrap cursor-pointer transition-colors duration-200 delay-50',
        modelValue === opt.value
          ? accent
            ? 'text-[var(--accent-ink)]'
            : 'text-[var(--card)]'
          : 'text-[var(--ink-2)] hover:text-[var(--ink)]',
      ]"
      @click="emit('update:modelValue', opt.value)"
    >
      {{ opt.label }}
    </button>
  </div>
</template>
