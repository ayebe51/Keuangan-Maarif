<script setup lang="ts">
import { computed, ref } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import { ChevronLeft, ChevronRight, Eye, RefreshCw, Split } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AnimatedMoney from '@/components/ui/AnimatedMoney.vue';
import AppDrawer from '@/components/ui/AppDrawer.vue';
import BankTransactionSplitDrawer from '@/components/transactions/BankTransactionSplitDrawer.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { fetchBankAccounts } from '@/services/masterDataApi';
import { fetchBankTransactionDetail, fetchBankTransactions } from '@/services/transactionsApi';
import { extractApiError } from '@/services/api';
import { centsToDecimalString, parseMoneyToCents, useMoney } from '@/composables/useMoney';
import { usePageMotion } from '@/composables/useMotionEffects';
import { useTenantStore } from '@/stores/tenantStore';
import { formatDateId } from '@/utils/date';
import type { BankTransactionRecord } from '@/types/transactions';

const tenant = useTenantStore();
const { formatRupiah } = useMoney();

const panelRef = ref<HTMLElement | null>(null);
const bankFilter = ref('all');
const directionFilter = ref('ALL');
const search = ref('');
const page = ref(1);

const bankAccountsQuery = useQuery({
  queryKey: computed(() => ['tx-list-banks', tenant.activeOrganizationId]),
  queryFn: () => fetchBankAccounts(),
});

const txQuery = useQuery({
  queryKey: computed(() => [
    'bank-transactions',
    tenant.activeOrganizationId,
    bankFilter.value,
    directionFilter.value,
    search.value,
    page.value,
  ]),
  queryFn: () =>
    fetchBankTransactions({
      bank_account_id: bankFilter.value === 'all' ? undefined : Number(bankFilter.value),
      direction: directionFilter.value === 'ALL' ? undefined : (directionFilter.value as 'IN' | 'OUT'),
      search: search.value.trim() || undefined,
      page: page.value,
      per_page: 20,
    }),
});

const columns: TableColumn[] = [
  { key: 'transaction_date', label: 'Tanggal' },
  { key: 'bank_account', label: 'Rekening' },
  { key: 'description', label: 'Uraian Mutasi Bank' },
  { key: 'bank_debit', label: 'Debet Bank (Keluar)', align: 'right', mono: true },
  { key: 'bank_credit', label: 'Kredit Bank (Masuk)', align: 'right', mono: true },
  { key: 'classification_status', label: 'Klasifikasi' },
  { key: 'reconciliation_status', label: 'Rekonsiliasi' },
  { key: 'actions', label: 'Detail', align: 'right' },
];

const detailOpen = ref(false);
const selectedTxId = ref<number | null>(null);
const splitOpen = ref(false);
const splitTargetTx = ref<BankTransactionRecord | null>(null);

function openSplitDrawer(row: BankTransactionRecord) {
  splitTargetTx.value = row;
  splitOpen.value = true;
}

function canOpenSplit(row: BankTransactionRecord): boolean {
  const recon = String(row.reconciliation_status ?? '').toLowerCase();
  if (recon === 'reconciled' || recon === 'matched') return false;
  if (row.business_transaction_id !== null && (row.splits_count ?? 0) === 0) return false;
  return true;
}

function splitStatusLabel(row: BankTransactionRecord): string | null {
  const list = row.splits ?? [];
  if (list.some((s) => s.status === 'posted')) return `Split Posted (${list.length})`;
  if (list.some((s) => s.status === 'draft')) return `Draft Split (${list.length})`;
  if ((row.splits_count ?? 0) > 0) return `Split (${row.splits_count})`;
  return null;
}

usePageMotion(panelRef, [() => txQuery.data.value]);

const txTotals = computed(() => {
  const rows = txQuery.data.value?.data ?? [];
  let inCents = 0n;
  let outCents = 0n;
  for (const row of rows) {
    const cents = parseMoneyToCents(row.amount);
    if (row.direction === 'IN') inCents += cents;
    else outCents += cents;
  }
  return {
    count: txQuery.data.value?.total ?? rows.length,
    creditTotal: centsToDecimalString(inCents),
    debitTotal: centsToDecimalString(outCents),
  };
});

const detailQuery = useQuery({
  queryKey: computed(() => ['bank-tx-detail', selectedTxId.value]),
  queryFn: () => fetchBankTransactionDetail(selectedTxId.value!),
  enabled: computed(() => detailOpen.value && selectedTxId.value !== null),
});

function openDetail(row: BankTransactionRecord) {
  selectedTxId.value = row.id;
  detailOpen.value = true;
}

const classTone = (status: string | null): 'good' | 'warn' | 'gold' | 'info' | 'neutral' => {
  if (status === 'approved' || status === 'classified') return 'good';
  if (status === 'suggested' || status === 'reviewed') return 'gold';
  if (status === 'rejected') return 'warn';
  return 'neutral';
};
</script>

<template>
  <div ref="panelRef">
    <AppCard>
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
      <div class="flex flex-wrap items-center gap-2.5">
        <SegmentedControl
          v-model="directionFilter"
          aria-label="Filter arah mutasi bank"
          :options="[
            { value: 'ALL', label: 'Semua' },
            { value: 'IN', label: 'Kredit Masuk' },
            { value: 'OUT', label: 'Debet Keluar' },
          ]"
          @update:model-value="page = 1"
        />

        <label for="btx-bank-filter" class="visually-hidden">Filter rekening bank</label>
        <select
          id="btx-bank-filter"
          v-model="bankFilter"
          class="maarif-input !min-h-[36px] !text-xs w-[180px]"
          @change="page = 1"
        >
          <option value="all">Semua Rekening</option>
          <option v-for="bank in bankAccountsQuery.data.value ?? []" :key="bank.id" :value="String(bank.id)">
            {{ bank.bank_name }} - {{ bank.account_number }}
          </option>
        </select>

        <label for="btx-search" class="visually-hidden">Cari uraian atau referensi mutasi bank</label>
        <input
          id="btx-search"
          v-model="search"
          type="search"
          placeholder="Cari uraian / referensi..."
          class="maarif-input !min-h-[36px] !text-xs w-[210px]"
          @input="page = 1"
        />
      </div>

      <AppButton size="sm" variant="secondary" :loading="txQuery.isFetching.value" @click="txQuery.refetch()">
        <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
        Segarkan
      </AppButton>
    </div>

    <div v-if="(txQuery.data.value?.data?.length ?? 0) > 0" class="grid grid-cols-1 sm:grid-cols-3 gap-3 mb-4">
      <div
        data-animate="tile"
        class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
      >
        <p class="text-xs text-[var(--muted)]">Total Mutasi Terfilter</p>
        <p class="font-mono-num text-base font-bold text-[var(--ink)] mt-1">
          <AnimatedMoney :value="txTotals.count" mode="integer" />
        </p>
      </div>
      <div
        data-animate="tile"
        class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
      >
        <p class="text-xs text-[var(--muted)]">Kredit Bank (Masuk, Halaman Ini)</p>
        <p class="font-mono-num text-base font-bold text-[var(--credit-text)] mt-1">
          <AnimatedMoney :value="txTotals.creditTotal" />
        </p>
      </div>
      <div
        data-animate="tile"
        class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
      >
        <p class="text-xs text-[var(--muted)]">Debet Bank (Keluar, Halaman Ini)</p>
        <p class="font-mono-num text-base font-bold text-[var(--debit-text)] mt-1">
          <AnimatedMoney :value="txTotals.debitTotal" />
        </p>
      </div>
    </div>

    <div v-if="txQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
      {{ extractApiError(txQuery.error.value).message }}
    </div>

    <div v-else-if="txQuery.isLoading.value" class="h-52 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

    <template v-else>
      <DataTable
        :columns="columns"
        :rows="(txQuery.data.value?.data ?? []) as unknown as Record<string, unknown>[]"
        label="Tabel mutasi bank ternormalisasi"
        interactive
        empty-text="Belum ada mutasi bank yang sesuai dengan filter."
        @row-click="(r) => openDetail(r as unknown as BankTransactionRecord)"
      >
        <template #cell-transaction_date="{ value }">
          <span class="whitespace-nowrap">{{ formatDateId(value as string) }}</span>
        </template>
        <template #cell-bank_account="{ row }">
          <span class="text-xs font-medium text-[var(--ink-2)]">
            {{ (row as unknown as BankTransactionRecord).bank_account?.bank_name ?? '—' }}
          </span>
        </template>
        <template #cell-description="{ row, value }">
          <div class="max-w-[280px]">
            <div class="text-xs font-medium text-[var(--ink)] truncate">{{ String(value) }}</div>
            <div v-if="(row as unknown as BankTransactionRecord).counterparty" class="text-xs text-[var(--accent-text)] truncate">
              {{ (row as unknown as BankTransactionRecord).counterparty?.name }}
            </div>
          </div>
        </template>
        <template #cell-bank_debit="{ row }">
          <span
            v-if="(row as unknown as BankTransactionRecord).direction === 'OUT'"
            class="font-semibold text-[var(--debit-text)]"
          >
            {{ formatRupiah((row as unknown as BankTransactionRecord).amount) }}
          </span>
          <span v-else class="text-[var(--muted)]">—</span>
        </template>
        <template #cell-bank_credit="{ row }">
          <span
            v-if="(row as unknown as BankTransactionRecord).direction === 'IN'"
            class="font-semibold text-[var(--credit-text)]"
          >
            {{ formatRupiah((row as unknown as BankTransactionRecord).amount) }}
          </span>
          <span v-else class="text-[var(--muted)]">—</span>
        </template>
        <template #cell-classification_status="{ row, value }">
          <div class="inline-flex flex-wrap items-center gap-1">
            <StatusPill :tone="classTone(value as string | null)" plain>
              {{ String(value ?? 'unclassified') }}
            </StatusPill>
            <StatusPill
              v-if="splitStatusLabel(row as unknown as BankTransactionRecord)"
              tone="info"
              plain
            >
              {{ splitStatusLabel(row as unknown as BankTransactionRecord) }}
            </StatusPill>
          </div>
        </template>
        <template #cell-reconciliation_status="{ value }">
          <StatusPill :tone="value === 'reconciled' ? 'good' : 'neutral'" plain>
            {{ String(value ?? 'unreconciled') }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <div class="inline-flex items-center justify-end gap-1">
            <AppButton
              v-if="canOpenSplit(row as unknown as BankTransactionRecord)"
              size="sm"
              variant="secondary"
              @click.stop="openSplitDrawer(row as unknown as BankTransactionRecord)"
            >
              <Split class="w-3.5 h-3.5" aria-hidden="true" />
              Split
            </AppButton>
            <AppButton
              size="sm"
              variant="ghost"
              :aria-label="`Lihat detail mutasi ${(row as unknown as BankTransactionRecord).id}`"
              @click.stop="openDetail(row as unknown as BankTransactionRecord)"
            >
              <Eye class="w-3.5 h-3.5" aria-hidden="true" />
              Detail
            </AppButton>
          </div>
        </template>
      </DataTable>

      <!-- Pagination -->
      <div
        v-if="txQuery.data.value && txQuery.data.value.last_page > 1"
        class="mt-4 pt-3 border-t border-[var(--line)] flex items-center justify-between gap-3 text-xs text-[var(--muted)]"
      >
        <span>
          Halaman {{ txQuery.data.value.current_page }} dari {{ txQuery.data.value.last_page }}
          ({{ txQuery.data.value.total }} mutasi)
        </span>
        <div class="flex items-center gap-1.5">
          <AppButton size="sm" variant="secondary" :disabled="page <= 1" @click="page--">
            <ChevronLeft class="w-3.5 h-3.5" aria-hidden="true" />
            Sebelumnya
          </AppButton>
          <AppButton
            size="sm"
            variant="secondary"
            :disabled="page >= txQuery.data.value.last_page"
            @click="page++"
          >
            Berikutnya
            <ChevronRight class="w-3.5 h-3.5" aria-hidden="true" />
          </AppButton>
        </div>
      </div>
    </template>

    <!-- Bank Transaction Forensic Detail Drawer -->
    <AppDrawer
      v-model:open="detailOpen"
      title="Detail Mutasi Rekening Koran"
      :subtitle="detailQuery.data.value ? `ID #${detailQuery.data.value.id}` : undefined"
    >
      <div v-if="detailQuery.isLoading.value" class="h-44 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />
      <div v-else-if="detailQuery.data.value" class="space-y-4 text-xs">
        <div class="maarif-card-sub p-4 space-y-2">
          <div class="flex items-center justify-between gap-2">
            <span class="text-[var(--muted)]">Tanggal Transaksi</span>
            <span class="font-semibold text-[var(--ink)]">{{ formatDateId(detailQuery.data.value.transaction_date) }}</span>
          </div>
          <div class="flex items-center justify-between gap-2">
            <span class="text-[var(--muted)]">Rekening Bank</span>
            <span class="font-semibold text-[var(--ink)]">
              {{ detailQuery.data.value.bank_account?.bank_name }} ({{ detailQuery.data.value.bank_account?.account_number }})
            </span>
          </div>
          <div class="flex items-center justify-between gap-2">
            <span class="text-[var(--muted)]">Arah &amp; Nominal</span>
            <span
              :class="[
                'font-mono-num font-bold text-sm',
                detailQuery.data.value.direction === 'IN' ? 'text-[var(--credit-text)]' : 'text-[var(--debit-text)]',
              ]"
            >
              {{ detailQuery.data.value.direction === 'IN' ? 'Kredit Bank (Masuk)' : 'Debet Bank (Keluar)' }}:
              {{ formatRupiah(detailQuery.data.value.amount) }}
            </span>
          </div>
          <div v-if="detailQuery.data.value.balance_after" class="flex items-center justify-between gap-2">
            <span class="text-[var(--muted)]">Saldo Setelah Mutasi</span>
            <span class="font-mono-num font-semibold text-[var(--ink)]">
              {{ formatRupiah(detailQuery.data.value.balance_after) }}
            </span>
          </div>
        </div>

        <div class="maarif-card-sub p-4 space-y-1.5">
          <div class="font-semibold text-[var(--ink)]">Uraian &amp; Counterparty</div>
          <p class="text-[var(--ink-2)] leading-relaxed">{{ detailQuery.data.value.description }}</p>
          <p v-if="detailQuery.data.value.counterparty" class="text-[var(--accent-text)] font-semibold">
            Teridentifikasi: {{ detailQuery.data.value.counterparty.name }}
          </p>
        </div>

        <div v-if="detailQuery.data.value.raw_source" class="maarif-card-sub p-4 space-y-1.5">
          <div class="font-semibold text-[var(--ink)]">Sumber File Mentah</div>
          <p class="text-[var(--muted)]">
            File: {{ detailQuery.data.value.bank_import?.filename ?? detailQuery.data.value.raw_source.source_file }}
            (Baris {{ detailQuery.data.value.raw_source.source_row }})
          </p>
          <pre class="p-2.5 rounded-lg bg-[var(--card)] border border-[var(--line)] font-mono-num overflow-x-auto text-[var(--ink-2)]">{{ JSON.stringify(detailQuery.data.value.raw_source.raw_data, null, 2) }}</pre>
        </div>
      </div>
    </AppDrawer>

    <BankTransactionSplitDrawer
      v-model:open="splitOpen"
      :transaction="splitTargetTx"
      @saved="txQuery.refetch()"
    />
    </AppCard>
  </div>
</template>
