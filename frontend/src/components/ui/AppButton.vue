<script setup lang="ts">
import { ref } from 'vue';
import { Loader2 } from 'lucide-vue-next';
import { useMagnetic } from '@/composables/useMotionEffects';
import { triggerIconBounce } from '@/plugins/motion';

const props = withDefaults(
  defineProps<{
    variant?: 'primary' | 'secondary' | 'ghost' | 'danger' | 'gold';
    size?: 'sm' | 'md' | 'lg';
    type?: 'button' | 'submit' | 'reset';
    loading?: boolean;
    disabled?: boolean;
    magnetic?: boolean;
    pill?: boolean;
    ariaLabel?: string;
  }>(),
  {
    variant: 'secondary',
    size: 'md',
    type: 'button',
    loading: false,
    disabled: false,
    magnetic: undefined,
    pill: false,
    ariaLabel: undefined,
  }
);

const btnRef = ref<HTMLButtonElement | null>(null);
useMagnetic(btnRef, props.magnetic ?? props.variant === 'primary');

const sizeClasses: Record<string, string> = {
  sm: 'h-[34px] px-3 text-[length:var(--fs-sm)] rounded-[10px]',
  md: 'h-[40px] px-4 text-[length:var(--fs-md)] rounded-[11px]',
  lg: 'h-[50px] px-[22px] text-[length:var(--fs-lg)] rounded-[13px]',
};

const variantClasses: Record<string, string> = {
  primary:
    'bg-[var(--accent)] hover:bg-[var(--accent-hi)] text-[var(--accent-ink)] shadow-[var(--glow)]',
  gold: 'bg-[var(--warn-soft)] hover:bg-[var(--warn)] text-[var(--warn)] hover:text-[#1a0d06]',
  secondary:
    'bg-[var(--card-2)] hover:bg-[var(--well)] text-[var(--ink)] shadow-[inset_0_0_0_1px_var(--line-ctl)]',
  ghost: 'bg-transparent hover:bg-[var(--card-3)] text-[var(--ink-2)] hover:text-[var(--ink)]',
  danger: 'bg-[var(--bad-soft)] hover:bg-[var(--bad)] text-[var(--bad)] hover:text-[var(--card)]',
};

function handleClick() {
  if (!props.disabled && !props.loading) {
    triggerIconBounce(btnRef.value);
  }
}
</script>

<template>
  <button
    ref="btnRef"
    :type="type"
    :disabled="disabled || loading"
    :aria-label="ariaLabel"
    :class="[
      'inline-flex items-center justify-center gap-2 font-semibold whitespace-nowrap select-none cursor-pointer transition-[background-color,color,transform,box-shadow] duration-200 ease-[var(--ease)] active:scale-[0.97] disabled:opacity-50 disabled:cursor-not-allowed disabled:active:scale-100',
      sizeClasses[size],
      variantClasses[variant],
      pill ? '!rounded-full' : '',
    ]"
    @click="handleClick"
  >
    <Loader2 v-if="loading" class="w-4 h-4 maarif-spinner shrink-0" aria-hidden="true" />
    <slot />
  </button>
</template>
