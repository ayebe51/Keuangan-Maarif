<script setup lang="ts">
import AppModal from '@/components/ui/AppModal.vue';
import AppButton from '@/components/ui/AppButton.vue';

withDefaults(
  defineProps<{
    open: boolean;
    title: string;
    message: string;
    confirmLabel?: string;
    cancelLabel?: string;
    variant?: 'primary' | 'danger' | 'gold';
    loading?: boolean;
  }>(),
  {
    confirmLabel: 'Konfirmasi',
    cancelLabel: 'Batal',
    variant: 'primary',
    loading: false,
  }
);

const emit = defineEmits<{
  'update:open': [value: boolean];
  confirm: [];
  cancel: [];
}>();
</script>

<template>
  <AppModal
    :open="open"
    :title="title"
    closedby="closerequest"
    @update:open="(v) => emit('update:open', v)"
  >
    <p class="text-sm text-[var(--ink-2)] leading-relaxed">{{ message }}</p>
    <slot />

    <template #footer="{ close }">
      <AppButton
        type="button"
        variant="secondary"
        autofocus
        @click="
          close('cancel');
          emit('cancel');
        "
      >
        {{ cancelLabel }}
      </AppButton>
      <AppButton
        type="button"
        :variant="variant"
        :loading="loading"
        @click="emit('confirm')"
      >
        {{ confirmLabel }}
      </AppButton>
    </template>
  </AppModal>
</template>
