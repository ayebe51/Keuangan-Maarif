<script setup lang="ts">
import { ref } from 'vue';
import { ChevronDown, ChevronRight, Edit3 } from 'lucide-vue-next';
import StatusPill from '@/components/ui/StatusPill.vue';
import AppButton from '@/components/ui/AppButton.vue';
import type { AccountTreeNode } from '@/types/accounting';

const props = withDefaults(
  defineProps<{
    node: AccountTreeNode;
    depth?: number;
    canManage?: boolean;
  }>(),
  {
    depth: 0,
    canManage: false,
  }
);

const emit = defineEmits<{
  edit: [node: AccountTreeNode];
}>();

const expanded = ref(props.depth < 2);

const typeLabels: Record<string, string> = {
  asset: 'Aset',
  liability: 'Kewajiban',
  equity: 'Ekuitas',
  revenue: 'Pendapatan',
  expense: 'Beban',
};
</script>

<template>
  <div class="select-none">
    <div
      :style="{ paddingLeft: `${depth * 20 + 12}px` }"
      class="flex flex-wrap items-center justify-between gap-2 py-2.5 pr-3 border-b border-[var(--line)] hover:bg-[var(--card-3)] transition-colors"
    >
      <div class="flex items-center gap-2 min-w-0 flex-1">
        <button
          v-if="node.children && node.children.length > 0"
          type="button"
          :aria-expanded="expanded"
          :aria-label="expanded ? `Ciutkan ${node.name}` : `Bentangkan ${node.name}`"
          class="w-7 h-7 rounded-lg grid place-items-center text-[var(--muted)] hover:text-[var(--ink)] hover:bg-[var(--card-2)] cursor-pointer shrink-0"
          @click="expanded = !expanded"
        >
          <ChevronDown v-if="expanded" class="w-4 h-4" aria-hidden="true" />
          <ChevronRight v-else class="w-4 h-4" aria-hidden="true" />
        </button>
        <span v-else class="w-7 h-7 shrink-0" aria-hidden="true" />

        <span class="font-mono-num text-xs font-bold text-[var(--ink)] bg-[var(--card-2)] px-2 py-0.5 rounded-md ring-1 ring-[var(--line)] shrink-0">
          {{ node.code }}
        </span>

        <span :class="['text-sm truncate', node.is_postable ? 'font-medium text-[var(--ink)]' : 'font-bold text-[var(--ink)]']">
          {{ node.name }}
        </span>
      </div>

      <div class="flex flex-wrap items-center gap-2 shrink-0">
        <span class="text-xs text-[var(--muted)]">
          {{ typeLabels[node.account_type] ?? node.account_type }}
        </span>
        <span
          :class="[
            'text-xs font-semibold',
            node.normal_balance === 'debit' ? 'text-[var(--debit-text)]' : 'text-[var(--credit-text)]',
          ]"
        >
          {{ node.normal_balance === 'debit' ? 'Debit' : 'Kredit' }}
        </span>
        <StatusPill :tone="node.is_postable ? 'good' : 'neutral'" plain>
          {{ node.is_postable ? 'Postable' : 'Header' }}
        </StatusPill>
        <AppButton
          v-if="canManage"
          size="sm"
          variant="ghost"
          :aria-label="`Ubah akun ${node.code} ${node.name}`"
          @click="emit('edit', node)"
        >
          <Edit3 class="w-3.5 h-3.5" aria-hidden="true" />
          Ubah
        </AppButton>
      </div>
    </div>

    <div v-if="expanded && node.children && node.children.length > 0">
      <CoaTreeNode
        v-for="child in node.children"
        :key="child.id"
        :node="child"
        :depth="depth + 1"
        :can-manage="canManage"
        @edit="(n) => emit('edit', n)"
      />
    </div>
  </div>
</template>
