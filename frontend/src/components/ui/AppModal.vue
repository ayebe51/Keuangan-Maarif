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
    wide?: boolean;
    closedby?: 'any' | 'closerequest' | 'none';
  }>(),
  {
    subtitle: undefined,
    wide: false,
    closedby: 'any',
  }
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  close: [returnValue: string];
}>();

const dialogRef = ref<HTMLDialogElement | null>(null);
const cardRef = ref<HTMLElement | null>(null);
const titleId = useId();
let pressedOutside = false;

function isPointOutside(e: PointerEvent, dialog: HTMLDialogElement): boolean {
  const r = dialog.getBoundingClientRect();
  return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
}

function handlePointerDown(e: PointerEvent) {
  const dialog = dialogRef.value;
  if (!dialog || props.closedby !== 'any') return;
  pressedOutside = isPointOutside(e, dialog);
}

function handlePointerUp(e: PointerEvent) {
  const dialog = dialogRef.value;
  if (!dialog || props.closedby !== 'any') return;
  if (pressedOutside && isPointOutside(e, dialog)) {
    closeModal();
  }
  pressedOutside = false;
}

async function syncDialogState(isOpen: boolean) {
  const dialog = dialogRef.value;
  if (!dialog) return;

  if (isOpen && !dialog.open) {
    dialog.showModal();
    await nextTick();
    if (!prefersReducedMotion() && cardRef.value) {
      const mobile = isMobileViewport();
      gsap.fromTo(
        cardRef.value,
        mobile ? { yPercent: 100, opacity: 1 } : { scale: 0.86, opacity: 0 },
        {
          yPercent: 0,
          scale: 1,
          opacity: 1,
          duration: mobile ? 0.55 : 0.5,
          ease: mobile ? 'expo.out' : 'back.out(1.5)',
          clearProps: 'transform,opacity',
        }
      );
    }
  } else if (!isOpen && dialog.open) {
    dialog.close();
  }
}

function closeModal(returnValue = '') {
  const dialog = dialogRef.value;
  if (dialog && dialog.open) {
    dialog.close(returnValue);
  }
}

function handleClose() {
  const dialog = dialogRef.value;
  const val = dialog?.returnValue ?? '';
  if (dialog) {
    dialog.returnValue = '';
  }
  emit('update:open', false);
  emit('close', val);
}

function handleCancel(e: Event) {
  if (props.closedby === 'none') {
    e.preventDefault();
  }
}

watch(
  () => props.open,
  (val) => syncDialogState(val)
);

onMounted(() => {
  if (props.open) {
    syncDialogState(true);
  }
  const dialog = dialogRef.value;
  if (dialog && !('closedBy' in HTMLDialogElement.prototype)) {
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
  <!-- Native <dialog> modal provides aria-modal, focus containment, and Esc natively -->
  <dialog
    ref="dialogRef"
    :aria-labelledby="titleId"
    :closedby="closedby"
    class="m-auto w-full p-4 max-[760px]:m-0 max-[760px]:mt-auto max-[760px]:p-0"
    @close="handleClose"
    @cancel="handleCancel"
  >
    <div
      ref="cardRef"
      :class="[
        'mx-auto bg-[var(--card)] text-[var(--ink)] rounded-[20px] max-[760px]:rounded-t-[22px] max-[760px]:rounded-b-none shadow-[var(--shadow-lg)] ring-1 ring-inset ring-[var(--line-2)] flex flex-col max-h-[calc(100dvh-40px)] max-[760px]:max-h-[90dvh] overflow-hidden',
        wide ? 'max-w-[720px]' : 'max-w-[520px] max-[760px]:max-w-none',
      ]"
    >
      <div class="flex items-start justify-between gap-3 px-6 pt-5 pb-3 border-b border-[var(--line)]">
        <div class="min-w-0">
          <h1 :id="titleId" class="text-[length:var(--fs-2xl)] font-semibold tracking-tight leading-snug">
            {{ title }}
          </h1>
          <p v-if="subtitle" class="text-[length:var(--fs-xs)] text-[var(--muted)] mt-1">
            {{ subtitle }}
          </p>
        </div>
        <button
          type="button"
          aria-label="Tutup dialog"
          class="w-8 h-8 rounded-[9px] grid place-items-center text-[var(--muted)] hover:text-[var(--ink)] hover:bg-[var(--well)] shrink-0 cursor-pointer transition-colors"
          @click="closeModal('cancel')"
        >
          <X class="w-4 h-4" aria-hidden="true" />
        </button>
      </div>

      <div class="px-6 py-4 overflow-y-auto flex-1">
        <slot />
      </div>

      <div
        v-if="$slots.footer"
        class="px-6 py-3.5 border-t border-[var(--line)] bg-[var(--card-2)] flex flex-wrap items-center justify-end gap-2"
      >
        <slot name="footer" :close="closeModal" />
      </div>
    </div>
  </dialog>
</template>
