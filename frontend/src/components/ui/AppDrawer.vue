<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, ref, useId, watch } from 'vue';
import gsap from 'gsap';
import { X } from 'lucide-vue-next';
import { isMobileViewport, prefersReducedMotion } from '@/plugins/motion';

const props = withDefaults(
  defineProps<{
    open: boolean;
    title: string;
    subtitle?: string;
  }>(),
  {
    subtitle: undefined,
  }
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  close: [];
}>();

const dialogRef = ref<HTMLDialogElement | null>(null);
const panelRef = ref<HTMLElement | null>(null);
const bodyRef = ref<HTMLElement | null>(null);
const titleId = useId();
let pressedOutside = false;
let dragStartY = 0;
let dragDeltaY = 0;

function isPointOutside(e: PointerEvent, panel: HTMLElement): boolean {
  const r = panel.getBoundingClientRect();
  return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
}

function handlePointerDown(e: PointerEvent) {
  if (!panelRef.value) return;
  pressedOutside = isPointOutside(e, panelRef.value);
}

function handlePointerUp(e: PointerEvent) {
  if (!panelRef.value) return;
  if (pressedOutside && isPointOutside(e, panelRef.value)) {
    closeDrawer();
  }
  pressedOutside = false;
}

function onGripDown(e: PointerEvent) {
  if (!isMobileViewport() || !panelRef.value) return;
  dragStartY = e.clientY;
  dragDeltaY = 0;
  (e.currentTarget as HTMLElement).setPointerCapture(e.pointerId);
}

function onGripMove(e: PointerEvent) {
  if (!dragStartY || !panelRef.value) return;
  dragDeltaY = Math.max(0, e.clientY - dragStartY);
  gsap.set(panelRef.value, { y: dragDeltaY });
}

function onGripUp() {
  if (!dragStartY || !panelRef.value) return;
  if (dragDeltaY > 90) {
    dragStartY = 0;
    dragDeltaY = 0;
    closeDrawer();
    return;
  }
  gsap.to(panelRef.value, { y: 0, duration: 0.35, ease: 'power3.out', clearProps: 'transform' });
  dragStartY = 0;
  dragDeltaY = 0;
}

function closeDrawer() {
  const dialog = dialogRef.value;
  if (!dialog?.open) return;
  if (prefersReducedMotion() || !panelRef.value) {
    dialog.close();
    return;
  }
  const mobile = isMobileViewport();
  gsap.to(panelRef.value, {
    ...(mobile ? { yPercent: 100 } : { xPercent: 104 }),
    duration: 0.32,
    ease: 'power3.in',
    onComplete: () => {
      if (panelRef.value) gsap.set(panelRef.value, { clearProps: 'transform' });
      if (dialog.open) dialog.close();
    },
  });
}

function handleClose() {
  if (dialogRef.value) {
    dialogRef.value.returnValue = '';
  }
  emit('update:open', false);
  emit('close');
}

watch(
  () => props.open,
  async (val) => {
    const dialog = dialogRef.value;
    if (!dialog) return;
    if (val && !dialog.open) {
      dialog.showModal();
      await nextTick();
      if (!prefersReducedMotion() && panelRef.value) {
        const mobile = isMobileViewport();
        gsap.fromTo(
          panelRef.value,
          mobile ? { yPercent: 100, opacity: 1 } : { xPercent: 104, opacity: 1 },
          {
            xPercent: 0,
            yPercent: 0,
            opacity: 1,
            duration: mobile ? 0.55 : 0.6,
            ease: 'expo.out',
            clearProps: 'transform,opacity',
          }
        );
        const children = bodyRef.value?.children;
        if (children && children.length > 0) {
          gsap.fromTo(
            children,
            { opacity: 0, y: 12 },
            {
              opacity: 1,
              y: 0,
              duration: 0.5,
              delay: 0.12,
              stagger: 0.04,
              ease: 'power3.out',
              clearProps: 'transform,opacity',
            }
          );
        }
      }
    } else if (!val && dialog.open) {
      closeDrawer();
    }
  }
);

onMounted(() => {
  const dialog = dialogRef.value;
  if (dialog) {
    dialog.addEventListener('pointerdown', handlePointerDown);
    dialog.addEventListener('pointerup', handlePointerUp);
  }
});

onUnmounted(() => {
  const dialog = dialogRef.value;
  if (dialog) {
    dialog.removeEventListener('pointerdown', handlePointerDown);
    dialog.removeEventListener('pointerup', handlePointerUp);
  }
});
</script>

<template>
  <dialog
    ref="dialogRef"
    :aria-labelledby="titleId"
    closedby="any"
    class="m-0 p-0 ml-auto h-full max-h-none w-full bg-transparent"
    @close="handleClose"
  >
    <div
      ref="panelRef"
      class="fixed top-3 right-3 bottom-3 w-[min(480px,calc(100vw-24px))] rounded-[20px] max-[760px]:top-auto max-[760px]:right-0 max-[760px]:left-0 max-[760px]:bottom-0 max-[760px]:w-full max-[760px]:max-h-[90dvh] max-[760px]:rounded-t-[22px] max-[760px]:rounded-b-none bg-[var(--card)] text-[var(--ink)] shadow-[var(--shadow-lg)] ring-1 ring-inset ring-[var(--line-2)] flex flex-col overflow-hidden"
    >
      <div
        class="hidden max-[760px]:flex justify-center pt-2.5 pb-1 cursor-grab touch-none"
        aria-hidden="true"
        @pointerdown="onGripDown"
        @pointermove="onGripMove"
        @pointerup="onGripUp"
      >
        <span class="w-10 h-1 rounded-full bg-[var(--line-ctl)]" />
      </div>

      <div class="flex items-start justify-between gap-3 px-6 pt-5 pb-3.5 max-[760px]:pt-2 border-b border-[var(--line)]">
        <div class="min-w-0">
          <h1 :id="titleId" class="text-[length:var(--fs-2xl)] font-semibold tracking-tight leading-tight">
            {{ title }}
          </h1>
          <p v-if="subtitle" class="text-[length:var(--fs-xs)] text-[var(--muted)] mt-1">
            {{ subtitle }}
          </p>
        </div>
        <button
          type="button"
          aria-label="Tutup panel"
          class="w-8 h-8 rounded-[9px] grid place-items-center text-[var(--muted)] hover:text-[var(--ink)] hover:bg-[var(--well)] shrink-0 cursor-pointer transition-colors"
          @click="closeDrawer"
        >
          <X class="w-4 h-4" aria-hidden="true" />
        </button>
      </div>

      <div ref="bodyRef" class="flex-1 overflow-y-auto px-6 py-5 space-y-4">
        <slot />
      </div>

      <div
        v-if="$slots.footer"
        class="px-6 py-3.5 border-t border-[var(--line)] bg-[var(--card)] flex flex-wrap items-center justify-end gap-2"
      >
        <slot name="footer" :close="closeDrawer" />
      </div>
    </div>
  </dialog>
</template>
