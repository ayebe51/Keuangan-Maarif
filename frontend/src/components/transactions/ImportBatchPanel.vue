<script setup lang="ts">
import { computed, ref } from 'vue';
import { useQuery } from '@tanstack/vue-query';
import { Eye, RefreshCw } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppDrawer from '@/components/ui/AppDrawer.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import BankImportDropzone from '@/components/transactions/BankImportDropzone.vue';
import { fetchBankAccounts } from '@/services/masterDataApi';
import {
  fetchBankImportExceptions,
  fetchBankImportRawSources,
  fetchBankImports,
} from '@/services/transactionsApi';
import { extractApiError } from '@/services/api';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { formatDateId } from '@/utils/date';
import type { BankImportRecord, BankRawSourceRecord } from '@/types/transactions';

const tenant = useTenantStore();
const { hasAnyPermission } = usePermission();

const canImport = computed(() => hasAnyPermission(['bank.import', 'bank.manage']));
const bankFilter = ref<string>('all');
const page = ref(1);

const bankAccountsQuery = useQuery({
  queryKey: computed(() => ['tx-bank-accounts', tenant.activeOrganizationId]),
  queryFn: () => fetchBankAccounts({ is_active: true }),
});

const importsQuery = useQuery({
  queryKey: computed(() => ['bank-imports', tenant.activeOrganizationId, bankFilter.value, page.value]),
  queryFn: () =>
    fetchBankImports({
      bank_account_id: bankFilter.value === 'all' ? undefined : Number(bankFilter.value),
      page: page.value,
      per_page: 15,
    }),
});

const columns: TableColumn[] = [
  { key: 'filename', label: 'Nama File' },
  { key: 'bank_account', label: 'Rekening Bank' },
  { key: 'period', label: 'Rentang Mutasi' },
  { key: 'counts', label: 'Baris (Impor / Skip / Error)', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Detail', align: 'right' },
];

const drawerOpen = ref(false);
const selectedBatch = ref<BankImportRecord | null>(null);
const drawerTab = ref<'raw' | 'exceptions'>('raw');

const rawSourcesQuery = useQuery({
  queryKey: computed(() => ['bank-import-raw', selectedBatch.value?.id]),
  queryFn: () => fetchBankImportRawSources(selectedBatch.value!.id, { per_page: 50 }),
  enabled: computed(() => drawerOpen.value && selectedBatch.value !== null && drawerTab.value === 'raw'),
});

const exceptionsQuery = useQuery({
  queryKey: computed(() => ['bank-import-exceptions', selectedBatch.value?.id]),
  queryFn: () => fetchBankImportExceptions(selectedBatch.value!.id, { per_page: 50 }),
  enabled: computed(() => drawerOpen.value && selectedBatch.value !== null && drawerTab.value === 'exceptions'),
});

function openBatchDrawer(batch: BankImportRecord, initialTab: 'raw' | 'exceptions' = 'raw') {
  selectedBatch.value = batch;
  drawerTab.value = initialTab;
  drawerOpen.value = true;
}

const rawColumns: TableColumn[] = [
  { key: 'source_row', label: 'Baris', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'preview', label: 'Data Mentah & Catatan' },
];
</script>

<template>
  <div class="space-y-4">
    <BankImportDropzone
      v-if="canImport"
      :bank-accounts="bankAccountsQuery.data.value ?? []"
    />

    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Riwayat Batch Import Rekening Koran</h2>
          <p class="text-xs text-[var(--muted)]">
            Setiap file disimpan lengkap dengan jejak baris mentah (raw source) dan antrean anomali.
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <label for="import-bank-filter" class="visually-hidden">Filter rekening bank</label>
          <select id="import-bank-filter" v-model="bankFilter" class="maarif-input !min-h-[36px] !text-xs w-[190px]">
            <option value="all">Semua Rekening Bank</option>
            <option v-for="bank in bankAccountsQuery.data.value ?? []" :key="bank.id" :value="String(bank.id)">
              {{ bank.bank_name }} - {{ bank.account_number }}
            </option>
          </select>

          <AppButton size="sm" variant="secondary" :loading="importsQuery.isFetching.value" @click="importsQuery.refetch()">
            <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
            Segarkan
          </AppButton>
        </div>
      </div>

      <div v-if="importsQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
        {{ extractApiError(importsQuery.error.value).message }}
      </div>

      <div v-else-if="importsQuery.isLoading.value" class="h-44 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

      <DataTable
        v-else
        :columns="columns"
        :rows="(importsQuery.data.value?.data ?? []) as unknown as Record<string, unknown>[]"
        label="Tabel riwayat batch import rekening koran"
        empty-text="Belum ada batch rekening koran yang diimpor."
      >
        <template #cell-filename="{ row, value }">
          <div>
            <div class="font-semibold text-[var(--ink)]">{{ String(value) }}</div>
            <div class="text-xs text-[var(--muted)] uppercase">{{ (row as unknown as BankImportRecord).format }}</div>
          </div>
        </template>
        <template #cell-bank_account="{ row }">
          <span class="text-xs">
            {{ (row as unknown as BankImportRecord).bank_account?.bank_name ?? '—' }}
            <span class="font-mono-num text-[var(--muted)]">
              ({{ (row as unknown as BankImportRecord).bank_account?.account_number ?? '' }})
            </span>
          </span>
        </template>
        <template #cell-period="{ row }">
          <span class="text-xs whitespace-nowrap">
            {{ formatDateId((row as unknown as BankImportRecord).period_start) }} s/d
            {{ formatDateId((row as unknown as BankImportRecord).period_end) }}
          </span>
        </template>
        <template #cell-counts="{ row }">
          <span class="text-xs">
            {{ (row as unknown as BankImportRecord).imported_rows }} /
            {{ (row as unknown as BankImportRecord).skipped_rows }} /
            <span :class="(row as unknown as BankImportRecord).error_rows > 0 ? 'text-[var(--bad)] font-bold' : ''">
              {{ (row as unknown as BankImportRecord).error_rows }}
            </span>
          </span>
        </template>
        <template #cell-status="{ row, value }">
          <StatusPill
            :tone="
              (row as unknown as BankImportRecord).has_discrepancies || (row as unknown as BankImportRecord).error_rows > 0
                ? 'warn'
                : value === 'done' || value === 'completed'
                  ? 'good'
                  : 'info'
            "
          >
            {{ String(value) }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <div class="inline-flex items-center justify-end gap-1.5">
            <AppButton size="sm" variant="ghost" @click="openBatchDrawer(row as unknown as BankImportRecord, 'raw')">
              <Eye class="w-3.5 h-3.5" aria-hidden="true" />
              Raw Source
            </AppButton>
            <AppButton
              v-if="(row as unknown as BankImportRecord).error_rows > 0 || (row as unknown as BankImportRecord).has_discrepancies"
              size="sm"
              variant="danger"
              @click="openBatchDrawer(row as unknown as BankImportRecord, 'exceptions')"
            >
              Exception
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppDrawer
      v-model:open="drawerOpen"
      :title="selectedBatch ? `Batch: ${selectedBatch.filename}` : 'Detail Import'"
      :subtitle="selectedBatch ? `${selectedBatch.bank_account?.bank_name ?? ''}, ${selectedBatch.total_rows} total baris` : undefined"
    >
      <div class="space-y-4">
        <SegmentedControl
          v-model="drawerTab"
          aria-label="Pilih rincian batch import"
          :options="[
            { value: 'raw', label: 'Raw Sources' },
            { value: 'exceptions', label: 'Exceptions & Duplikat' },
          ]"
        />

        <div
          v-if="(drawerTab === 'raw' ? rawSourcesQuery.isLoading.value : exceptionsQuery.isLoading.value)"
          class="h-40 rounded-xl bg-[var(--card-2)] animate-pulse"
          aria-busy="true"
        />

        <DataTable
          v-else
          :columns="rawColumns"
          :rows="((drawerTab === 'raw' ? rawSourcesQuery.data.value?.data : exceptionsQuery.data.value?.data) ?? []) as unknown as Record<string, unknown>[]"
          label="Rincian baris mentah import bank"
          :responsive-stack="false"
          empty-text="Tidak ada baris pada kategori ini."
        >
          <template #cell-status="{ value }">
            <StatusPill :tone="value === 'normalized' ? 'good' : value === 'error' ? 'bad' : 'warn'" plain>
              {{ String(value) }}
            </StatusPill>
          </template>
          <template #cell-preview="{ row }">
            <div class="text-xs space-y-1 max-w-[260px]">
              <div class="text-[var(--ink-2)] break-words font-mono-num">
                {{ JSON.stringify((row as unknown as BankRawSourceRecord).raw_data) }}
              </div>
              <div v-if="(row as unknown as BankRawSourceRecord).error_message" class="text-[var(--bad)] font-semibold">
                {{ (row as unknown as BankRawSourceRecord).error_code }}:
                {{ (row as unknown as BankRawSourceRecord).error_message }}
              </div>
            </div>
          </template>
        </DataTable>
      </div>
    </AppDrawer>
  </div>
</template>
