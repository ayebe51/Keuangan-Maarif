<script setup lang="ts">
import { computed, useId } from 'vue';

const props = withDefaults(
  defineProps<{
    label: string;
    required?: boolean;
    hint?: string;
    error?: string;
    fieldId?: string;
  }>(),
  {
    required: false,
    hint: undefined,
    error: undefined,
    fieldId: undefined,
  }
);

const generatedId = useId();
const controlId = computed(() => props.fieldId ?? `field-${generatedId}`);
const hintId = computed(() => `${controlId.value}-hint`);
const errorId = computed(() => `${controlId.value}-error`);

const describedBy = computed(() => {
  const ids: string[] = [];
  if (props.hint) ids.push(hintId.value);
  if (props.error) ids.push(errorId.value);
  return ids.length > 0 ? ids.join(' ') : undefined;
});

const ariaInvalid = computed<'true' | 'false'>(() => (props.error ? 'true' : 'false'));
</script>

<template>
  <div class="space-y-1.5">
    <label :for="controlId" class="block text-xs font-semibold text-[var(--ink-2)]">
      {{ label }}
      <span v-if="required" aria-hidden="true" class="text-[var(--bad)]">*</span>
    </label>

    <p v-if="hint" :id="hintId" class="text-xs text-[var(--muted)] leading-snug">
      {{ hint }}
    </p>

    <slot
      :id="controlId"
      :described-by="describedBy"
      :invalid="ariaInvalid"
    />

    <p v-if="error" :id="errorId" class="text-xs font-medium text-[var(--bad)] leading-snug">
      {{ error }}
    </p>
  </div>
</template>
