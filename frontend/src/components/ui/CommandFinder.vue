<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import gsap from 'gsap';
import { ArrowRight, Search } from 'lucide-vue-next';
import { usePermission } from '@/composables/usePermission';
import { prefersReducedMotion } from '@/plugins/motion';
import { NAV_ITEMS, type NavItem } from '@/router/navigation';

const props = defineProps<{
  open: boolean;
}>();

const emit = defineEmits<{
  'update:open': [value: boolean];
}>();

const router = useRouter();
const { hasAnyPermission } = usePermission();

const dialogRef = ref<HTMLDialogElement | null>(null);
const cardRef = ref<HTMLElement | null>(null);
const inputRef = ref<HTMLInputElement | null>(null);
const query = ref('');
const selectedIndex = ref(0);

const canViewTransactions = computed(() =>
  hasAnyPermission(['bank.view', 'classification.view'])
);

const filteredItems = computed<NavItem[]>(() => {
  const allowed = NAV_ITEMS.filter((item) => hasAnyPermission(item.permissions));
  const q = query.value.trim().toLowerCase();
  if (!q) return allowed;
  return allowed.filter(
    (item) =>
      item.label.toLowerCase().includes(q) ||
      item.subtitle.toLowerCase().includes(q) ||
      item.group.toLowerCase().includes(q)
  );
});

watch(filteredItems, () => {
  selectedIndex.value = 0;
});

watch(
  () => props.open,
  async (isOpen) => {
    const dialog = dialogRef.value;
    if (!dialog) return;
    if (isOpen && !dialog.open) {
      query.value = '';
      selectedIndex.value = 0;
      dialog.showModal();
      await nextTick();
      if (!prefersReducedMotion() && cardRef.value) {
        gsap.fromTo(
          cardRef.value,
          { y: -18, scale: 0.97, opacity: 0 },
          { y: 0, scale: 1, opacity: 1, duration: 0.45, ease: 'back.out(1.6)', clearProps: 'transform,opacity' }
        );
      }
      setTimeout(() => inputRef.value?.focus(), 20);
    } else if (!isOpen && dialog.open) {
      dialog.close();
    }
  }
);

function closeFinder() {
  if (dialogRef.value?.open) {
    dialogRef.value.close();
  }
}

function handleClose() {
  if (dialogRef.value) dialogRef.value.returnValue = '';
  emit('update:open', false);
}

function navigateTo(item: NavItem) {
  closeFinder();
  router.push(item.to);
}

function openTransactions() {
  closeFinder();
  router.push('/transactions');
}

function handleKeydown(e: KeyboardEvent) {
  if (e.isComposing) return;
  if (e.key === 'ArrowDown') {
    e.preventDefault();
    if (filteredItems.value.length > 0) {
      selectedIndex.value = (selectedIndex.value + 1) % filteredItems.value.length;
    }
  } else if (e.key === 'ArrowUp') {
    e.preventDefault();
    if (filteredItems.value.length > 0) {
      selectedIndex.value =
        (selectedIndex.value - 1 + filteredItems.value.length) % filteredItems.value.length;
    }
  } else if (e.key === 'Enter') {
    const target = filteredItems.value[selectedIndex.value];
    if (target) {
      e.preventDefault();
      navigateTo(target);
    }
  }
}

function handleGlobalShortcut(e: KeyboardEvent) {
  if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
    e.preventDefault();
    emit('update:open', !props.open);
  }
}

onMounted(() => window.addEventListener('keydown', handleGlobalShortcut));
onUnmounted(() => window.removeEventListener('keydown', handleGlobalShortcut));
</script>

<template>
  <dialog
    ref="dialogRef"
    aria-label="Pencarian cepat navigasi"
    closedby="any"
    class="m-0 mx-auto mt-[12vh] w-full max-w-[640px] p-3"
    @close="handleClose"
  >
    <div
      ref="cardRef"
      class="bg-[var(--card)] text-[var(--ink)] rounded-[20px] shadow-[var(--shadow-lg)] ring-1 ring-inset ring-[var(--line-2)] overflow-hidden"
    >
      <div class="flex items-center gap-3 h-[60px] px-5 border-b border-[var(--line)] has-[input:focus-visible]:shadow-[inset_0_-2px_0_var(--accent-text)]">
        <Search class="w-[18px] h-[18px] text-[var(--muted)] shrink-0" aria-hidden="true" />
        <label for="command-finder-input" class="visually-hidden">Cari modul keuangan</label>
        <input
          id="command-finder-input"
          ref="inputRef"
          v-model="query"
          type="search"
          autocomplete="off"
          autocorrect="off"
          autocapitalize="none"
          spellcheck="false"
          placeholder="Cari modul, laporan keuangan, piutang, atau master data..."
          class="flex-1 min-w-0 bg-transparent border-0 px-1.5 py-1 text-[1rem] font-medium text-[var(--ink)] placeholder:text-[var(--muted)] focus-visible:outline-none"
          @keydown="handleKeydown"
        />
        <button
          type="button"
          class="h-7 px-2.5 rounded-md bg-[var(--card-2)] ring-1 ring-inset ring-[var(--line-ctl)] text-[length:var(--fs-xs)] font-bold text-[var(--muted)] hover:text-[var(--ink)] cursor-pointer transition-colors"
          @click="closeFinder"
        >
          esc
        </button>
      </div>

      <div class="max-h-[min(56vh,440px)] overflow-y-auto p-2">
        <div class="px-3 pt-2 pb-1 text-[length:var(--fs-xs)] font-bold uppercase tracking-wider text-[var(--muted)]">
          Navigasi Modul Keuangan
        </div>

        <p v-if="filteredItems.length === 0" class="px-4 py-8 text-center text-[length:var(--fs-md)] text-[var(--muted)]">
          Tidak ada modul yang cocok dengan pencarian "{{ query }}".
        </p>

        <button
          v-for="(item, idx) in filteredItems"
          :key="item.id"
          type="button"
          :aria-selected="idx === selectedIndex"
          :class="[
            'w-full flex items-center gap-3 px-3 py-2.5 rounded-[12px] text-left cursor-pointer transition-colors group',
            idx === selectedIndex ? 'bg-[var(--card-2)]' : 'hover:bg-[var(--card-2)]',
          ]"
          @mouseenter="selectedIndex = idx"
          @click="navigateTo(item)"
        >
          <span
            :class="[
              'w-9 h-9 rounded-[10px] grid place-items-center shrink-0 transition-colors',
              idx === selectedIndex
                ? 'bg-[var(--accent)] text-[var(--accent-ink)]'
                : 'bg-[var(--accent-soft)] text-[var(--accent-text)]',
            ]"
          >
            <component :is="item.icon" class="w-4 h-4" aria-hidden="true" />
          </span>
          <span class="flex-1 min-w-0">
            <span class="block text-[length:var(--fs-md)] font-semibold text-[var(--ink)] truncate">{{ item.label }}</span>
            <span class="block text-[length:var(--fs-xs)] text-[var(--muted)] truncate">{{ item.subtitle }}</span>
          </span>
          <ArrowRight
            class="w-4 h-4 text-[var(--muted)] shrink-0 transition-transform duration-200 group-hover:translate-x-[2px]"
            aria-hidden="true"
          />
        </button>
      </div>

      <div
        class="flex items-center justify-between gap-4 px-5 py-2.5 border-t border-[var(--line)] bg-[var(--card-2)] text-[length:var(--fs-xs)] text-[var(--muted)] font-medium"
      >
        <div class="flex items-center gap-4">
          <span>
            <kbd class="px-1.5 py-0.5 rounded bg-[var(--card)] ring-1 ring-inset ring-[var(--line-ctl)] font-semibold">↑↓</kbd>
            pilih
          </span>
          <span>
            <kbd class="px-1.5 py-0.5 rounded bg-[var(--card)] ring-1 ring-inset ring-[var(--line-ctl)] font-semibold">↵</kbd>
            buka
          </span>
        </div>
        <button
          v-if="canViewTransactions"
          type="button"
          class="text-[var(--accent-text)] font-semibold hover:underline cursor-pointer"
          @click="openTransactions"
        >
          Semua transaksi
        </button>
        <span v-else class="text-[var(--accent-text)] font-semibold">LP Ma'arif NU Cilacap</span>
      </div>
    </div>
  </dialog>
</template>
