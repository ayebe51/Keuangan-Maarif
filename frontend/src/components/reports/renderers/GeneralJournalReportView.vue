<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ChevronDown, ChevronRight, Search } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  DrillDownTargetType,
  GeneralJournalEntry,
  GeneralJournalReportPayload,
} from '@/types/reports';

const props = defineProps<{
  report: GeneralJournalReportPayload;
}>();

const emit = defineEmits<{
  drillDown: [targetType: DrillDownTargetType, targetId: number];
}>();

const { formatRupiah, parseMoneyToCents } = useMoney();

const PAGE_SIZE = 25;
const currentPage = ref(1);
const expandedIds = ref<Set<number>>(new Set());

watch(
  () => props.report,
  () => {
    currentPage.value = 1;
    expandedIds.value = new Set();
  }
);

const entries = computed<GeneralJournalEntry[]>(() => props.report.entries ?? []);
const summary = computed(() => props.report.summary ?? {});

const totalPages = computed(() => Math.max(1, Math.ceil(entries.value.length / PAGE_SIZE)));
const pagedEntries = computed(() => {
  const start = (currentPage.value - 1) * PAGE_SIZE;
  return entries.value.slice(start, start + PAGE_SIZE);
});

function toggleEntry(id: number) {
  const next = new Set(expandedIds.value);
  if (next.has(id)) {
    next.delete(id);
  } else {
    next.add(id);
  }
  expandedIds.value = next;
}

function moneyText(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return '—';
  return formatRupiah(value);
}

function moneyToneClass(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return 'text-[var(--muted)]';
  return parseMoneyToCents(value) < 0n ? 'text-[var(--bad)]' : 'text-[var(--ink)]';
}

function statusTone(status: string): 'good' | 'warn' | 'bad' | 'neutral' {
  if (status === 'posted') return 'good';
  if (status === 'reversed') return 'warn';
  if (status === 'cancelled' || status === 'rejected') return 'bad';
  return 'neutral';
}
</script>

<template>
  <div class="space-y-4" data-testid="general-journal-renderer">
    <!-- Summary Strip -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Jumlah Jurnal</p>
        <p class="font-mono-num text-sm font-bold text-[var(--ink)] mt-1">
          {{ summary.entry_count ?? entries.length }} jurnal ({{ summary.line_count ?? 0 }} baris)
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Total Debit</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.total_debit)">
          {{ moneyText(summary.total_debit) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Total Kredit</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.total_credit)">
          {{ moneyText(summary.total_credit) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 flex flex-col justify-between">
        <p class="text-xs text-[var(--muted)]">Keseimbangan Jurnal</p>
        <div class="mt-1 flex items-center justify-between gap-2">
          <StatusPill
            :tone="
              summary.is_balanced === true
                ? 'good'
                : summary.is_balanced === false
                  ? 'bad'
                  : 'neutral'
            "
          >
            {{
              summary.is_balanced === true
                ? 'Seimbang'
                : summary.is_balanced === false
                  ? 'Selisih'
                  : '—'
            }}
          </StatusPill>
          <span v-if="summary.variance" class="font-mono-num text-[11px] text-[var(--muted)]">
            {{ moneyText(summary.variance) }}
          </span>
        </div>
      </div>
    </div>

    <!-- Collapsible Journal Entries -->
    <div v-if="pagedEntries.length > 0" class="space-y-2.5">
      <div
        v-for="entry in pagedEntries"
        :key="entry.id"
        class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
      >
        <div class="px-3.5 py-3 flex flex-wrap items-center justify-between gap-2 bg-[var(--card-2)]">
          <button
            type="button"
            class="flex items-center gap-2 text-left min-w-0 flex-1 cursor-pointer"
            :aria-expanded="expandedIds.has(entry.id)"
            @click="toggleEntry(entry.id)"
          >
            <ChevronDown v-if="expandedIds.has(entry.id)" :size="15" class="shrink-0 text-[var(--muted)]" />
            <ChevronRight v-else :size="15" class="shrink-0 text-[var(--muted)]" />
            <div class="min-w-0">
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-mono-num text-xs font-bold text-[var(--ink)]">{{ entry.entry_number }}</span>
                <span class="font-mono-num text-[11px] text-[var(--muted)]">{{ entry.entry_date || '—' }}</span>
                <StatusPill plain :tone="statusTone(entry.status)">{{ entry.status }}</StatusPill>
                <span v-if="entry.fiscal_period" class="text-[11px] text-[var(--muted)]">
                  Periode: {{ entry.fiscal_period.code }}
                </span>
              </div>
              <p class="text-xs text-[var(--ink-2)] truncate mt-0.5">
                {{ entry.description || 'Tanpa keterangan' }}
                <span v-if="entry.reference" class="font-mono-num text-[11px] text-[var(--muted)] ml-1">
                  [Ref: {{ entry.reference }}]
                </span>
              </p>
              <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] text-[var(--muted)] mt-0.5">
                <span v-if="entry.posted_by">Poster: {{ entry.posted_by.name }}</span>
                <span v-if="entry.source_types?.length">Sumber: {{ entry.source_types.join(', ') }}</span>
                <span>{{ entry.lines?.length ?? 0 }} baris</span>
              </div>
            </div>
          </button>

          <div class="flex items-center gap-3 shrink-0">
            <div class="text-right font-mono-num text-xs">
              <p class="text-[var(--ink)] font-semibold">Dr {{ moneyText(entry.entry_total_debit) }}</p>
              <p class="text-[var(--muted)]">Cr {{ moneyText(entry.entry_total_credit) }}</p>
            </div>
            <AppButton
              v-if="typeof entry.id === 'number' && entry.id > 0"
              variant="ghost"
              size="sm"
              title="Telusuri jejak audit jurnal"
              @click="emit('drillDown', 'journal_entry', entry.id)"
            >
              <Search :size="13" />
              Drill-Down
            </AppButton>
          </div>
        </div>

        <div v-if="expandedIds.has(entry.id)" class="border-t border-[var(--line)] p-3">
          <div v-if="entry.lines?.length" class="maarif-table-wrapper">
            <table class="maarif-table">
              <thead>
                <tr>
                  <th scope="col">Kode Akun</th>
                  <th scope="col">Nama Akun</th>
                  <th scope="col">Keterangan Baris</th>
                  <th scope="col">Program</th>
                  <th scope="col" class="!text-right">Debit</th>
                  <th scope="col" class="!text-right">Kredit</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="line in entry.lines" :key="line.id">
                  <td class="font-mono-num text-xs whitespace-nowrap">{{ line.account_code || '—' }}</td>
                  <td class="text-xs text-[var(--ink)]">{{ line.account_name || '—' }}</td>
                  <td class="text-xs text-[var(--ink-2)]">{{ line.description || '—' }}</td>
                  <td class="font-mono-num text-xs text-[var(--muted)] whitespace-nowrap">
                    {{ line.program_code || '—' }}
                  </td>
                  <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(line.debit) }}</td>
                  <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(line.credit) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <p v-else class="text-xs text-[var(--muted)] italic">Tidak ada baris jurnal.</p>
        </div>
      </div>

      <!-- Client-side Pagination -->
      <div
        v-if="totalPages > 1"
        class="flex flex-wrap items-center justify-between gap-2 pt-2 text-xs text-[var(--muted)]"
      >
        <span>
          Halaman {{ currentPage }} dari {{ totalPages }} ({{ entries.length }} jurnal)
        </span>
        <div class="flex items-center gap-2">
          <AppButton
            variant="secondary"
            size="sm"
            :disabled="currentPage <= 1"
            @click="currentPage--"
          >
            Sebelumnya
          </AppButton>
          <AppButton
            variant="secondary"
            size="sm"
            :disabled="currentPage >= totalPages"
            @click="currentPage++"
          >
            Berikutnya
          </AppButton>
        </div>
      </div>
    </div>

    <div
      v-else
      class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-6 text-center text-xs text-[var(--muted)]"
    >
      Belum ada jurnal posted pada periode yang dipilih.
    </div>
  </div>
</template>
