<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { Check, RefreshCw, Sparkles, Split, Wand2, X } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppDrawer from '@/components/ui/AppDrawer.vue';
import BankTransactionSplitDrawer from '@/components/transactions/BankTransactionSplitDrawer.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import AppField from '@/components/ui/AppField.vue';
import {
  fetchAccounts,
  fetchCounterparties,
  fetchTransactionCategories,
} from '@/services/masterDataApi';
import {
  applyClassificationSuggestion,
  classifyBatchTransactions,
  classifySingleTransaction,
  fetchClassificationSuggestions,
  fetchUnclassifiedTransactions,
  manualClassifyTransaction,
  rejectClassificationSuggestion,
} from '@/services/transactionsApi';
import { extractApiError } from '@/services/api';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import { formatDateId } from '@/utils/date';
import {
  BUSINESS_TRANSACTION_TYPE_OPTIONS,
  type BankTransactionRecord,
  type ClassificationSuggestionRecord,
} from '@/types/transactions';

const queryClient = useQueryClient();
const tenant = useTenantStore();
const notifications = useNotificationStore();
const { hasAnyPermission } = usePermission();
const { formatRupiah } = useMoney();

const canClassify = computed(() => hasAnyPermission(['classification.review', 'classification.override']));
const canViewCoa = computed(() => hasAnyPermission(['coa.view', 'coa.manage']));
const canViewMaster = computed(() => hasAnyPermission(['master_data.view', 'master_data.manage']));

const subTab = ref<'unclassified' | 'suggestions'>('unclassified');
const selectedIds = ref<number[]>([]);

const unclassifiedQuery = useQuery({
  queryKey: computed(() => ['unclassified-transactions', tenant.activeOrganizationId]),
  queryFn: () => fetchUnclassifiedTransactions({ per_page: 30 }),
});

const suggestionsQuery = useQuery({
  queryKey: computed(() => ['classification-suggestions', tenant.activeOrganizationId]),
  queryFn: () => fetchClassificationSuggestions({ per_page: 30 }),
});

const accountsQuery = useQuery({
  queryKey: computed(() => ['cls-postable-accounts', tenant.activeOrganizationId]),
  queryFn: () => fetchAccounts({ is_postable: true }),
  enabled: canViewCoa,
});

const categoriesQuery = useQuery({
  queryKey: computed(() => ['cls-categories', tenant.activeOrganizationId]),
  queryFn: () => fetchTransactionCategories({ is_active: true }),
  enabled: canViewMaster,
});

const counterpartiesQuery = useQuery({
  queryKey: computed(() => ['cls-counterparties', tenant.activeOrganizationId]),
  queryFn: () => fetchCounterparties({ is_active: true }),
  enabled: canViewMaster,
});

const unclassifiedRows = computed(() => unclassifiedQuery.data.value?.data ?? []);
const suggestionRows = computed(() => suggestionsQuery.data.value?.data ?? []);

function toggleSelection(id: number) {
  if (selectedIds.value.includes(id)) {
    selectedIds.value = selectedIds.value.filter((x) => x !== id);
  } else {
    selectedIds.value = [...selectedIds.value, id];
  }
}

const splitOpen = ref(false);
const splitTargetTx = ref<BankTransactionRecord | null>(null);

function openSplitDrawer(row: BankTransactionRecord) {
  splitTargetTx.value = row;
  splitOpen.value = true;
}

function toggleAll() {
  if (selectedIds.value.length === unclassifiedRows.value.length) {
    selectedIds.value = [];
  } else {
    selectedIds.value = unclassifiedRows.value.map((r) => r.id);
  }
}

async function invalidateQueues() {
  await Promise.all([
    queryClient.invalidateQueries({ queryKey: ['unclassified-transactions'] }),
    queryClient.invalidateQueries({ queryKey: ['classification-suggestions'] }),
    queryClient.invalidateQueries({ queryKey: ['bank-transactions'] }),
  ]);
}

const batchMutation = useMutation({
  mutationFn: (ids: number[]) => classifyBatchTransactions(ids),
  onSuccess: async (res) => {
    selectedIds.value = [];
    notifications.push(`${res.total_processed} transaksi berhasil diproses oleh mesin klasifikasi.`, 'good');
    await invalidateQueues();
  },
  onError: (err) => notifications.push(extractApiError(err).message, 'bad'),
});

const singleMutation = useMutation({
  mutationFn: (id: number) => classifySingleTransaction(id),
  onSuccess: async (biz) => {
    notifications.push(`Transaksi diklasifikasikan (${biz.classification_status}).`, 'good');
    await invalidateQueues();
  },
  onError: (err) => notifications.push(extractApiError(err).message, 'bad'),
});

const applySugMutation = useMutation({
  mutationFn: (id: number) => applyClassificationSuggestion(id),
  onSuccess: async () => {
    notifications.push('Saran klasifikasi diterapkan.', 'good');
    await invalidateQueues();
  },
  onError: (err) => notifications.push(extractApiError(err).message, 'bad'),
});

const rejectSugMutation = useMutation({
  mutationFn: (id: number) => rejectClassificationSuggestion(id),
  onSuccess: async () => {
    notifications.push('Saran klasifikasi ditolak.', 'warn');
    await invalidateQueues();
  },
  onError: (err) => notifications.push(extractApiError(err).message, 'bad'),
});

// Manual Classify Drawer
const manualDrawerOpen = ref(false);
const targetTx = ref<BankTransactionRecord | null>(null);
const manualForm = reactive({
  transaction_type: 'DIRECT_INCOME',
  transaction_category_id: '',
  target_account_id: '',
  counterparty_id: '',
  description: '',
  notes: '',
  save_as_rule: false,
  rule_pattern: '',
});
const manualErrors = reactive<Record<string, string>>({});

const allowedTypeOptions = computed(() => {
  const dir = targetTx.value?.direction;
  if (!dir) return BUSINESS_TRANSACTION_TYPE_OPTIONS;
  return BUSINESS_TRANSACTION_TYPE_OPTIONS.filter((opt) => opt.allowedDirections.includes(dir));
});

function openManualClassify(tx: BankTransactionRecord) {
  targetTx.value = tx;
  manualForm.transaction_type = tx.direction === 'IN' ? 'DIRECT_INCOME' : 'OPERATING_EXPENSE';
  manualForm.transaction_category_id = '';
  manualForm.target_account_id = '';
  manualForm.counterparty_id = tx.counterparty_id ? String(tx.counterparty_id) : '';
  manualForm.description = tx.description;
  manualForm.notes = '';
  manualForm.save_as_rule = false;
  manualForm.rule_pattern = '';
  Object.keys(manualErrors).forEach((k) => delete manualErrors[k]);
  manualDrawerOpen.value = true;
}

const manualMutation = useMutation({
  mutationFn: () => {
    if (!targetTx.value) throw new Error('Transaksi tidak ditemukan.');
    return manualClassifyTransaction(targetTx.value.id, {
      transaction_type: manualForm.transaction_type,
      transaction_category_id: manualForm.transaction_category_id ? Number(manualForm.transaction_category_id) : null,
      target_account_id: manualForm.target_account_id ? Number(manualForm.target_account_id) : null,
      counterparty_id: manualForm.counterparty_id ? Number(manualForm.counterparty_id) : null,
      description: manualForm.description.trim() || null,
      notes: manualForm.notes.trim() || null,
      save_as_rule: manualForm.save_as_rule,
      rule_pattern: manualForm.save_as_rule ? manualForm.rule_pattern.trim() || null : null,
    });
  },
  onSuccess: async () => {
    manualDrawerOpen.value = false;
    notifications.push('Klasifikasi manual berhasil disimpan.', 'good');
    await invalidateQueues();
  },
  onError: (err) => {
    const info = extractApiError(err);
    if (info.fieldErrors) {
      for (const [k, msgs] of Object.entries(info.fieldErrors)) {
        manualErrors[k] = msgs[0] ?? info.message;
      }
    }
    notifications.push(info.message, 'bad');
  },
});

function submitManualClassify() {
  Object.keys(manualErrors).forEach((k) => delete manualErrors[k]);
  if (!manualForm.transaction_type) {
    manualErrors.transaction_type = 'Tipe transaksi wajib dipilih.';
  }
  if (manualForm.save_as_rule && !manualForm.rule_pattern.trim()) {
    manualErrors.rule_pattern = 'Pola kata kunci aturan wajib diisi jika disimpan sebagai aturan.';
  }
  if (Object.keys(manualErrors).length > 0) return;
  manualMutation.mutate();
}

const unclassifiedColumns: TableColumn[] = [
  { key: 'select', label: 'Pilih' },
  { key: 'transaction_date', label: 'Tanggal' },
  { key: 'description', label: 'Uraian Mutasi Bank' },
  { key: 'bank_debit', label: 'Debet Bank (Keluar)', align: 'right', mono: true },
  { key: 'bank_credit', label: 'Kredit Bank (Masuk)', align: 'right', mono: true },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const suggestionColumns: TableColumn[] = [
  { key: 'transaction', label: 'Mutasi Bank' },
  { key: 'suggestion', label: 'Saran Klasifikasi' },
  { key: 'confidence', label: 'Confidence' },
  { key: 'evidence', label: 'Alasan / Bukti' },
  { key: 'actions', label: 'Tindakan', align: 'right' },
];
</script>

<template>
  <AppCard>
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
      <SegmentedControl
        v-model="subTab"
        aria-label="Pilih antrean review klasifikasi"
        :options="[
          { value: 'unclassified', label: `Unclassified (${unclassifiedRows.length})` },
          { value: 'suggestions', label: `Saran AI & Heuristik (${suggestionRows.length})` },
        ]"
      />

      <div class="flex flex-wrap items-center gap-2">
        <AppButton
          v-if="subTab === 'unclassified' && canClassify"
          size="sm"
          variant="primary"
          :disabled="selectedIds.length === 0"
          :loading="batchMutation.isPending.value"
          @click="batchMutation.mutate(selectedIds)"
        >
          <Sparkles class="w-3.5 h-3.5" aria-hidden="true" />
          Klasifikasikan Terpilih ({{ selectedIds.length }})
        </AppButton>

        <AppButton
          size="sm"
          variant="secondary"
          :loading="unclassifiedQuery.isFetching.value || suggestionsQuery.isFetching.value"
          @click="invalidateQueues"
        >
          <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
          Segarkan
        </AppButton>
      </div>
    </div>

    <!-- Sub-tab 1: Unclassified -->
    <template v-if="subTab === 'unclassified'">
      <div v-if="canClassify && unclassifiedRows.length > 0" class="mb-3 flex items-center gap-2">
        <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
          <input
            type="checkbox"
            :checked="selectedIds.length > 0 && selectedIds.length === unclassifiedRows.length"
            class="w-4 h-4 accent-[var(--accent)]"
            @change="toggleAll"
          />
          Pilih semua di halaman ini
        </label>
      </div>

      <div v-if="unclassifiedQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
        {{ extractApiError(unclassifiedQuery.error.value).message }}
      </div>

      <div v-else-if="unclassifiedQuery.isLoading.value" class="h-44 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

      <DataTable
        v-else
        :columns="unclassifiedColumns"
        :rows="unclassifiedRows as unknown as Record<string, unknown>[]"
        label="Antrean transaksi belum terklasifikasi"
        empty-text="Seluruh mutasi bank saat ini sudah terklasifikasi."
      >
        <template #cell-select="{ row }">
          <input
            type="checkbox"
            :aria-label="`Pilih mutasi ${(row as unknown as BankTransactionRecord).id}`"
            :checked="selectedIds.includes((row as unknown as BankTransactionRecord).id)"
            class="w-4 h-4 accent-[var(--accent)]"
            @change="toggleSelection((row as unknown as BankTransactionRecord).id)"
          />
        </template>
        <template #cell-transaction_date="{ value }">
          <span class="whitespace-nowrap">{{ formatDateId(value as string) }}</span>
        </template>
        <template #cell-description="{ row, value }">
          <div class="max-w-[280px]">
            <div class="text-xs font-medium text-[var(--ink)] truncate">{{ String(value) }}</div>
            <div class="text-xs text-[var(--muted)]">
              {{ (row as unknown as BankTransactionRecord).bank_account?.bank_name ?? '' }}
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
        <template #cell-actions="{ row }">
          <div v-if="canClassify" class="inline-flex items-center justify-end gap-1.5">
            <AppButton
              size="sm"
              variant="secondary"
              :loading="singleMutation.isPending.value"
              @click="singleMutation.mutate((row as unknown as BankTransactionRecord).id)"
            >
              Auto
            </AppButton>
            <AppButton
              size="sm"
              variant="secondary"
              @click="openSplitDrawer(row as unknown as BankTransactionRecord)"
            >
              <Split class="w-3.5 h-3.5" aria-hidden="true" />
              Split
            </AppButton>
            <AppButton
              size="sm"
              variant="primary"
              @click="openManualClassify(row as unknown as BankTransactionRecord)"
            >
              <Wand2 class="w-3.5 h-3.5" aria-hidden="true" />
              Klasifikasi Manual
            </AppButton>
          </div>
        </template>
      </DataTable>
    </template>

    <!-- Sub-tab 2: AI & Heuristic Suggestions -->
    <template v-else>
      <div v-if="suggestionsQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
        {{ extractApiError(suggestionsQuery.error.value).message }}
      </div>

      <div v-else-if="suggestionsQuery.isLoading.value" class="h-44 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

      <DataTable
        v-else
        :columns="suggestionColumns"
        :rows="suggestionRows as unknown as Record<string, unknown>[]"
        label="Antrean saran klasifikasi AI dan heuristik"
        empty-text="Tidak ada saran klasifikasi yang menunggu tinjauan."
      >
        <template #cell-transaction="{ row }">
          <div class="max-w-[240px] space-y-0.5">
            <div class="text-xs font-semibold text-[var(--ink)] truncate">
              {{ (row as unknown as ClassificationSuggestionRecord).bank_transaction?.description ?? '—' }}
            </div>
            <div class="text-xs font-mono-num">
              <span
                :class="
                  (row as unknown as ClassificationSuggestionRecord).bank_transaction?.direction === 'IN'
                    ? 'text-[var(--credit-text)]'
                    : 'text-[var(--debit-text)]'
                "
              >
                {{ formatRupiah((row as unknown as ClassificationSuggestionRecord).bank_transaction?.amount) }}
              </span>
            </div>
          </div>
        </template>
        <template #cell-suggestion="{ row }">
          <div class="text-xs space-y-0.5">
            <div class="font-semibold text-[var(--ink)]">
              {{ (row as unknown as ClassificationSuggestionRecord).suggested_type }}
            </div>
            <div v-if="(row as unknown as ClassificationSuggestionRecord).suggested_account" class="font-mono-num text-[var(--muted)]">
              {{ (row as unknown as ClassificationSuggestionRecord).suggested_account?.code }} -
              {{ (row as unknown as ClassificationSuggestionRecord).suggested_account?.name }}
            </div>
          </div>
        </template>
        <template #cell-confidence="{ value }">
          <StatusPill :tone="Number(value) >= 0.8 ? 'good' : 'gold'" plain>
            {{ Math.round(Number(value ?? 0) * 100) }}%
          </StatusPill>
        </template>
        <template #cell-evidence="{ row }">
          <p class="text-xs text-[var(--ink-2)] max-w-[240px] leading-snug">
            {{
              (row as unknown as ClassificationSuggestionRecord).explanation ??
              (row as unknown as ClassificationSuggestionRecord).evidence ??
              '—'
            }}
          </p>
        </template>
        <template #cell-actions="{ row }">
          <div v-if="canClassify" class="inline-flex items-center justify-end gap-1.5">
            <AppButton
              size="sm"
              variant="primary"
              :loading="applySugMutation.isPending.value"
              @click="applySugMutation.mutate((row as unknown as ClassificationSuggestionRecord).id)"
            >
              <Check class="w-3.5 h-3.5" aria-hidden="true" />
              Terapkan
            </AppButton>
            <AppButton
              size="sm"
              variant="danger"
              :aria-label="`Tolak saran ${(row as unknown as ClassificationSuggestionRecord).id}`"
              :loading="rejectSugMutation.isPending.value"
              @click="rejectSugMutation.mutate((row as unknown as ClassificationSuggestionRecord).id)"
            >
              <X class="w-3.5 h-3.5" aria-hidden="true" />
              Tolak
            </AppButton>
          </div>
        </template>
      </DataTable>
    </template>

    <!-- Manual Classify AppDrawer -->
    <AppDrawer
      v-model:open="manualDrawerOpen"
      title="Klasifikasi Manual Mutasi Bank"
      :subtitle="targetTx ? `${formatDateId(targetTx.transaction_date)} (${targetTx.direction === 'IN' ? 'Kredit Bank' : 'Debet Bank'})` : undefined"
    >
      <form v-if="targetTx" id="manual-classify-form" novalidate class="space-y-4" @submit.prevent="submitManualClassify">
        <div class="maarif-card-sub p-3.5 space-y-1.5 text-xs">
          <div class="flex items-center justify-between gap-2">
            <span class="text-[var(--muted)]">Nominal Mutasi</span>
            <span
              :class="[
                'font-mono-num font-bold text-sm',
                targetTx.direction === 'IN' ? 'text-[var(--credit-text)]' : 'text-[var(--debit-text)]',
              ]"
            >
              {{ formatRupiah(targetTx.amount) }}
            </span>
          </div>
          <p class="text-[var(--ink-2)] leading-snug">{{ targetTx.description }}</p>
        </div>

        <AppField label="Tipe Transaksi Bisnis" required :error="manualErrors.transaction_type">
          <template #default="{ id, describedBy, invalid }">
            <select
              :id="id"
              v-model="manualForm.transaction_type"
              required
              :aria-describedby="describedBy"
              :aria-invalid="invalid"
              class="maarif-input"
            >
              <option v-for="opt in allowedTypeOptions" :key="opt.value" :value="opt.value">
                {{ opt.label }} ({{ opt.value }})
              </option>
            </select>
          </template>
        </AppField>

        <AppField v-if="canViewMaster" label="Kategori Transaksi (Opsional)">
          <template #default="{ id }">
            <select :id="id" v-model="manualForm.transaction_category_id" class="maarif-input">
              <option value="">Tidak dipilih</option>
              <option v-for="cat in categoriesQuery.data.value ?? []" :key="cat.id" :value="String(cat.id)">
                {{ cat.code }} - {{ cat.name }}
              </option>
            </select>
          </template>
        </AppField>

        <AppField v-if="canViewCoa" label="Akun COA Tujuan (Opsional)">
          <template #default="{ id }">
            <select :id="id" v-model="manualForm.target_account_id" class="maarif-input">
              <option value="">Otomatis dari Kategori / Tipe</option>
              <option v-for="acc in accountsQuery.data.value ?? []" :key="acc.id" :value="String(acc.id)">
                {{ acc.code }} - {{ acc.name }}
              </option>
            </select>
          </template>
        </AppField>

        <AppField v-if="canViewMaster" label="Counterparty / Madrasah (Opsional)">
          <template #default="{ id }">
            <select :id="id" v-model="manualForm.counterparty_id" class="maarif-input">
              <option value="">Tidak ditentukan</option>
              <option v-for="cp in counterpartiesQuery.data.value ?? []" :key="cp.id" :value="String(cp.id)">
                {{ cp.name }}
              </option>
            </select>
          </template>
        </AppField>

        <AppField label="Uraian Transaksi Bisnis">
          <template #default="{ id }">
            <textarea :id="id" v-model="manualForm.description" class="maarif-input" />
          </template>
        </AppField>

        <div class="maarif-card-sub p-3.5 space-y-3">
          <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
            <input v-model="manualForm.save_as_rule" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
            Simpan pola ini sebagai Aturan Klasifikasi otomatis
          </label>
          <AppField
            v-if="manualForm.save_as_rule"
            label="Kata Kunci / Pola Aturan"
            required
            hint="Mutasi berikutnya dengan kata kunci ini akan dicocokkan otomatis."
            :error="manualErrors.rule_pattern"
          >
            <template #default="{ id, describedBy, invalid }">
              <input
                :id="id"
                v-model="manualForm.rule_pattern"
                type="text"
                required
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
                class="maarif-input"
                placeholder="Contoh: FOTOCOPY BERKAS"
              />
            </template>
          </AppField>
        </div>
      </form>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close()">Batal</AppButton>
        <AppButton
          type="submit"
          form="manual-classify-form"
          variant="primary"
          :loading="manualMutation.isPending.value"
        >
          Simpan Klasifikasi
        </AppButton>
      </template>
    </AppDrawer>

    <BankTransactionSplitDrawer
      v-model:open="splitOpen"
      :transaction="splitTargetTx"
    />
  </AppCard>
</template>
