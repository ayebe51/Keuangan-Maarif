import { ref } from 'vue';
import { defineStore } from 'pinia';

export type ToastTone = 'good' | 'warn' | 'bad' | 'info';

export interface ToastItem {
  id: number;
  message: string;
  tone: ToastTone;
}

export const useNotificationStore = defineStore('notification', () => {
  const toasts = ref<ToastItem[]>([]);
  let seq = 1;

  function push(message: string, tone: ToastTone = 'good', durationMs = 4200): number {
    const id = seq++;
    toasts.value.push({ id, message, tone });
    if (durationMs > 0) {
      setTimeout(() => dismiss(id), durationMs);
    }
    return id;
  }

  function dismiss(id: number) {
    toasts.value = toasts.value.filter((t) => t.id !== id);
  }

  return {
    toasts,
    push,
    dismiss,
  };
});
