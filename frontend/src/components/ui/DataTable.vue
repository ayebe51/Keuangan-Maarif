<script setup lang="ts">
import { nextTick, onMounted, ref, watch } from 'vue';
import { useAutoAnimate } from '@formkit/auto-animate/vue';
import { animateFadeList } from '@/plugins/motion';

export interface TableColumn {
  key: string;
  label: string;
  align?: 'left' | 'right' | 'center';
  mono?: boolean;
}

const props = withDefaults(
  defineProps<{
    columns: TableColumn[];
    rows: Record<string, unknown>[];
    rowKey?: string;
    label: string;
    emptyText?: string;
    interactive?: boolean;
    responsiveStack?: boolean;
    animateRows?: boolean;
  }>(),
  {
    rowKey: 'id',
    emptyText: 'Belum ada data untuk ditampilkan.',
    interactive: false,
    responsiveStack: true,
    animateRows: true,
  }
);

const emit = defineEmits<{
  'row-click': [row: Record<string, unknown>];
}>();

const [tbodyRef] = useAutoAnimate({ duration: 220 });
const rowElementsRef = ref<HTMLElement | null>(null);

async function playRowFade() {
  if (!props.animateRows || props.rows.length === 0) return;
  await nextTick();
  const tbody = rowElementsRef.value?.querySelector('tbody');
  if (!tbody) return;
  const rows = Array.from(tbody.querySelectorAll<HTMLElement>('tr'));
  if (rows.length > 0) {
    animateFadeList(rows, { stagger: 0.025, delay: 0.04, maxItems: 15 });
  }
}

onMounted(playRowFade);
watch(
  () => props.rows.length,
  (len, prev) => {
    if (len > 0 && len !== prev) {
      playRowFade();
    }
  }
);
</script>

<template>
  <div ref="rowElementsRef" tabindex="0" role="region" :aria-label="label" class="maarif-table-wrapper">
    <table :class="['maarif-table', responsiveStack ? 'maarif-table--responsive' : '']">
      <thead>
        <tr>
          <th
            v-for="col in columns"
            :key="col.key"
            scope="col"
            :class="[
              col.align === 'right' ? '!text-right' : col.align === 'center' ? '!text-center' : '',
            ]"
          >
            {{ col.label }}
          </th>
        </tr>
      </thead>
      <tbody ref="tbodyRef">
        <tr v-if="rows.length === 0">
          <td :colspan="columns.length" class="text-center py-10 text-[var(--muted)]">
            {{ emptyText }}
          </td>
        </tr>
        <tr
          v-for="(row, idx) in rows"
          v-else
          :key="String(row[rowKey] ?? idx)"
          :class="interactive ? 'is-interactive' : ''"
          @click="interactive && emit('row-click', row)"
        >
          <td
            v-for="col in columns"
            :key="col.key"
            :data-label="col.label"
            :class="[
              col.align === 'right' ? 'text-right' : col.align === 'center' ? 'text-center' : '',
              col.mono ? 'font-mono-num' : '',
            ]"
          >
            <slot :name="`cell-${col.key}`" :row="row" :value="row[col.key]">
              {{ row[col.key] ?? '—' }}
            </slot>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
