<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { AlertTriangle, CalendarPlus, Lock, LockOpen, Plus, RefreshCw, ShieldAlert } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import AppField from '@/components/ui/AppField.vue';
import {
  closeFiscalPeriod,
  createFiscalPeriod,
  createOpeningBalance,
  fetchAccounts,
  fetchBankAccounts,
  fetchFiscalPeriods,
  fetchOpeningBalances,
  processOpeningBalance,
  reopenFiscalPeriod,
} from '@/services/masterDataApi';
import { extractApiError } from '@/services/api';
import { useMoney } from '@/composables/useMoney';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import { formatDateId, todayIsoDate } from '@/utils/date';
import type {
  FiscalPeriodRecord,
  OpeningBalanceSourceRecord,
  PeriodCloseDiscrepancyPayload,
} from '@/types/accounting';

const queryClient = useQueryClient();
const tenant = useTenantStore();
const notifications = useNotificationStore();
const { hasAnyPermission, hasPermission, canApproveRecord } = usePermission();
const { formatRupiah } = useMoney();

const activeTab = ref<'periods' | 'opening-balances'>('periods');
const sectionRef = ref<HTMLElement | null>(null);
const tabPanelRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);

useSplitHeading(
  headingRef,
  computed(() => 'Periode Fiskal & Saldo Awal')
);

const canViewPeriods = computed(() =>
  hasAnyPermission(['period.view', 'period.manage', 'period.close', 'period.reopen'])
);
const canManagePeriod = computed(() => hasPermission('period.manage'));
const canClosePeriod = computed(() => hasPermission('period.close'));
const canReopenPeriod = computed(() => hasPermission('period.reopen'));

const canRecordOb = computed(() => hasAnyPermission(['coa.manage', 'period.manage', 'journal.create']));
const canProcessOb = computed(() => hasPermission('journal.post'));

// Queries
const periodsQuery = useQuery({
  queryKey: computed(() => ['fiscal-periods', tenant.activeOrganizationId]),
  queryFn: fetchFiscalPeriods,
  enabled: canViewPeriods,
});

const openingBalancesQuery = useQuery({
  queryKey: computed(() => ['opening-balances', tenant.activeOrganizationId]),
  queryFn: fetchOpeningBalances,
  enabled: canViewPeriods,
});

const bankAccountsQuery = useQuery({
  queryKey: computed(() => ['bank-accounts-for-ob', tenant.activeOrganizationId]),
  queryFn: () => fetchBankAccounts({ is_active: true }),
  enabled: canViewPeriods,
});

const postableAccountsQuery = useQuery({
  queryKey: computed(() => ['postable-accounts-for-ob', tenant.activeOrganizationId]),
  queryFn: () => fetchAccounts({ is_postable: true }),
  enabled: computed(() => hasAnyPermission(['coa.view', 'coa.manage'])),
});

const periods = computed(() => periodsQuery.data.value ?? []);
const openingBalances = computed(() => openingBalancesQuery.data.value ?? []);

usePageMotion(sectionRef, [activeTab, periods, openingBalances], {
  directionalTargetRef: tabPanelRef,
  tabOrder: () => (activeTab.value === 'periods' ? 0 : 1),
});

// Table columns
const periodColumns: TableColumn[] = [
  { key: 'code', label: 'Kode', mono: true },
  { key: 'name', label: 'Nama Periode' },
  { key: 'period_type', label: 'Tipe' },
  { key: 'range', label: 'Rentang Tanggal' },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const obColumns: TableColumn[] = [
  { key: 'effective_date', label: 'Tanggal Efektif' },
  { key: 'description', label: 'Uraian Saldo Awal' },
  { key: 'direction', label: 'Arah' },
  { key: 'amount', label: 'Nominal', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'journal', label: 'Jurnal', mono: true },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

// Create Period Modal
const createPeriodOpen = ref(false);
const periodForm = reactive({
  code: '',
  name: '',
  period_type: 'monthly',
  start_date: '',
  end_date: '',
  is_current: false,
});
const periodErrors = reactive<Record<string, string>>({});

function openCreatePeriod() {
  periodForm.code = '';
  periodForm.name = '';
  periodForm.period_type = 'monthly';
  periodForm.start_date = '';
  periodForm.end_date = '';
  periodForm.is_current = false;
  Object.keys(periodErrors).forEach((k) => delete periodErrors[k]);
  createPeriodOpen.value = true;
}

const createPeriodMutation = useMutation({
  mutationFn: createFiscalPeriod,
  onSuccess: async () => {
    createPeriodOpen.value = false;
    notifications.push('Periode fiskal baru berhasil dibuat.', 'good');
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['fiscal-periods'] }),
      tenant.loadFiscalPeriods(),
    ]);
  },
  onError: (err) => {
    const info = extractApiError(err);
    if (info.fieldErrors) {
      for (const [k, msgs] of Object.entries(info.fieldErrors)) {
        periodErrors[k] = msgs[0] ?? info.message;
      }
    }
    notifications.push(info.message, 'bad');
  },
});

function submitCreatePeriod() {
  Object.keys(periodErrors).forEach((k) => delete periodErrors[k]);
  if (!periodForm.code.trim()) periodErrors.code = 'Kode periode wajib diisi (misal 2026-04).';
  if (!periodForm.name.trim()) periodErrors.name = 'Nama periode wajib diisi.';
  if (!periodForm.start_date) periodErrors.start_date = 'Tanggal mulai wajib diisi.';
  if (!periodForm.end_date) periodErrors.end_date = 'Tanggal selesai wajib diisi.';
  if (periodForm.start_date && periodForm.end_date && periodForm.end_date < periodForm.start_date) {
    periodErrors.end_date = 'Tanggal selesai tidak boleh lebih awal dari tanggal mulai.';
  }
  if (Object.keys(periodErrors).length > 0) return;

  createPeriodMutation.mutate({
    code: periodForm.code.trim(),
    name: periodForm.name.trim(),
    period_type: periodForm.period_type,
    start_date: periodForm.start_date,
    end_date: periodForm.end_date,
    is_current: periodForm.is_current,
  });
}

// Close Period + 409 SUBLEDGER_GL_DISCREPANCY Blocker Modal
const periodToClose = ref<FiscalPeriodRecord | null>(null);
const closeConfirmOpen = ref(false);
const blockerOpen = ref(false);
const blockerData = ref<PeriodCloseDiscrepancyPayload | null>(null);

function requestClosePeriod(period: FiscalPeriodRecord) {
  periodToClose.value = period;
  closeConfirmOpen.value = true;
}

const closePeriodMutation = useMutation({
  mutationFn: (id: number) => closeFiscalPeriod(id),
  onSuccess: async () => {
    closeConfirmOpen.value = false;
    periodToClose.value = null;
    notifications.push('Periode fiskal berhasil ditutup.', 'good');
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['fiscal-periods'] }),
      tenant.loadFiscalPeriods(),
    ]);
  },
  onError: (err) => {
    closeConfirmOpen.value = false;
    const info = extractApiError(err);
    const raw = (info.raw ?? {}) as PeriodCloseDiscrepancyPayload;
    if (
      info.status === 409 ||
      info.code === 'SUBLEDGER_GL_DISCREPANCY' ||
      info.code === 'BANK_RECONCILIATION_PERIOD_CLOSE_BLOCKED'
    ) {
      blockerData.value = {
        message: info.message,
        error_code: raw.error_code ?? info.code,
        reconciliation: raw.reconciliation,
        blocking_details: raw.blocking_details,
      };
      blockerOpen.value = true;
      return;
    }
    notifications.push(info.message, 'bad');
  },
});

// Reopen Period Modal
const reopenModalOpen = ref(false);
const periodToReopen = ref<FiscalPeriodRecord | null>(null);
const reopenReason = ref('');
const reopenReasonError = ref('');

function openReopenModal(period: FiscalPeriodRecord) {
  periodToReopen.value = period;
  reopenReason.value = '';
  reopenReasonError.value = '';
  reopenModalOpen.value = true;
}

const reopenMutation = useMutation({
  mutationFn: ({ id, reason }: { id: number; reason: string }) => reopenFiscalPeriod(id, reason),
  onSuccess: async () => {
    reopenModalOpen.value = false;
    notifications.push('Periode fiskal berhasil dibuka kembali.', 'good');
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['fiscal-periods'] }),
      tenant.loadFiscalPeriods(),
    ]);
  },
  onError: (err) => {
    const info = extractApiError(err);
    reopenReasonError.value = info.fieldErrors?.reason?.[0] ?? info.message;
  },
});

function submitReopen() {
  reopenReasonError.value = '';
  if (reopenReason.value.trim().length < 5) {
    reopenReasonError.value = 'Alasan audit pembukaan kembali periode minimal 5 karakter.';
    return;
  }
  if (!periodToReopen.value) return;
  reopenMutation.mutate({ id: periodToReopen.value.id, reason: reopenReason.value.trim() });
}

// Opening Balances Create & Process
const obCreateOpen = ref(false);
const obForm = reactive({
  bank_account_id: '',
  effective_date: todayIsoDate(),
  amount: '',
  direction: 'debit' as 'debit' | 'credit',
  description: '',
});
const obErrors = reactive<Record<string, string>>({});

function openCreateOb() {
  obForm.bank_account_id = '';
  obForm.effective_date = tenant.activePeriod?.start_date ?? todayIsoDate();
  obForm.amount = '';
  obForm.direction = 'debit';
  obForm.description = '';
  Object.keys(obErrors).forEach((k) => delete obErrors[k]);
  obCreateOpen.value = true;
}

const createObMutation = useMutation({
  mutationFn: createOpeningBalance,
  onSuccess: async () => {
    obCreateOpen.value = false;
    notifications.push('Sumber saldo awal berhasil dicatat.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['opening-balances'] });
  },
  onError: (err) => {
    const info = extractApiError(err);
    if (info.fieldErrors) {
      for (const [k, msgs] of Object.entries(info.fieldErrors)) {
        obErrors[k] = msgs[0] ?? info.message;
      }
    }
    notifications.push(info.message, 'bad');
  },
});

function submitCreateOb() {
  Object.keys(obErrors).forEach((k) => delete obErrors[k]);
  if (!obForm.effective_date) obErrors.effective_date = 'Tanggal efektif wajib diisi.';
  const normalizedAmount = obForm.amount.trim().replace(',', '.');
  if (!/^\d+(\.\d{1,2})?$/.test(normalizedAmount) || normalizedAmount === '0' || normalizedAmount === '0.00') {
    obErrors.amount = 'Nominal harus berupa angka positif dengan maksimal 2 desimal (contoh: 72125396.20).';
  }
  if (Object.keys(obErrors).length > 0) return;

  createObMutation.mutate({
    bank_account_id: obForm.bank_account_id ? Number(obForm.bank_account_id) : null,
    effective_date: obForm.effective_date,
    amount: normalizedAmount,
    direction: obForm.direction,
    description: obForm.description.trim() || null,
  });
}

// Process Opening Balance Modal
const obProcessOpen = ref(false);
const selectedOb = ref<OpeningBalanceSourceRecord | null>(null);
const explicitAccountId = ref<string>('');

function openProcessOb(source: OpeningBalanceSourceRecord) {
  selectedOb.value = source;
  explicitAccountId.value = '';
  obProcessOpen.value = true;
}

const processObMutation = useMutation({
  mutationFn: ({ id, accountId }: { id: number; accountId: number | null }) => processOpeningBalance(id, accountId),
  onSuccess: async () => {
    obProcessOpen.value = false;
    notifications.push('Saldo awal berhasil diposting ke jurnal dan buku besar.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['opening-balances'] });
  },
  onError: (err) => {
    notifications.push(extractApiError(err).message, 'bad');
  },
});

function submitProcessOb() {
  if (!selectedOb.value) return;
  processObMutation.mutate({
    id: selectedOb.value.id,
    accountId: explicitAccountId.value ? Number(explicitAccountId.value) : null,
  });
}

const periodStatusTone = (status: string): 'good' | 'warn' | 'bad' | 'neutral' => {
  if (status === 'open') return 'good';
  if (status === 'soft_close') return 'warn';
  if (status === 'closed') return 'bad';
  return 'neutral';
};
</script>

<template>
  <section ref="sectionRef" class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 ref="headingRef" class="text-[1.75rem] font-bold tracking-tight text-[var(--ink)]">
          Periode Fiskal &amp; Saldo Awal
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          Pengelolaan periode tutup buku, kontrol rekonsiliasi subledger ke GL, dan pencatatan saldo awal neraca.
        </p>
      </div>

      <SegmentedControl
        v-model="activeTab"
        aria-label="Pilih sub-modul periode dan saldo awal"
        accent
        :options="[
          { value: 'periods', label: 'Periode Fiskal' },
          { value: 'opening-balances', label: 'Saldo Awal Neraca' },
        ]"
      />
    </div>

    <!-- Tab Panels -->
    <div ref="tabPanelRef">
      <!-- Tab 1: Periode Fiskal -->
      <AppCard v-if="activeTab === 'periods'">
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Daftar Periode Fiskal</h2>
          <p class="text-xs text-[var(--muted)]">
            Penutupan periode memverifikasi kesesuaian subledger Piutang (1210), Dana (21xx), dan Rekonsiliasi Bank.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <AppButton size="sm" variant="secondary" :loading="periodsQuery.isFetching.value" @click="periodsQuery.refetch()">
            <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
            Segarkan
          </AppButton>
          <AppButton v-if="canManagePeriod" size="sm" variant="primary" @click="openCreatePeriod">
            <CalendarPlus class="w-3.5 h-3.5" aria-hidden="true" />
            Buat Periode
          </AppButton>
        </div>
      </div>

      <div v-if="periodsQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
        {{ extractApiError(periodsQuery.error.value).message }}
      </div>

      <div v-else-if="periodsQuery.isLoading.value" class="h-44 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

      <DataTable
        v-else
        :columns="periodColumns"
        :rows="periods as unknown as Record<string, unknown>[]"
        label="Tabel periode fiskal"
        empty-text="Belum ada periode fiskal terdaftar pada organisasi ini."
      >
        <template #cell-name="{ row, value }">
          <div class="flex items-center gap-2">
            <span class="font-semibold text-[var(--ink)]">{{ String(value) }}</span>
            <StatusPill v-if="(row as unknown as FiscalPeriodRecord).is_current" tone="info" plain>
              Aktif
            </StatusPill>
          </div>
        </template>
        <template #cell-range="{ row }">
          <span class="whitespace-nowrap text-xs text-[var(--ink-2)]">
            {{ formatDateId((row as unknown as FiscalPeriodRecord).start_date) }} s/d
            {{ formatDateId((row as unknown as FiscalPeriodRecord).end_date) }}
          </span>
        </template>
        <template #cell-status="{ value }">
          <StatusPill :tone="periodStatusTone(String(value))">
            {{ String(value).toUpperCase() }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <div class="inline-flex items-center justify-end gap-2">
            <AppButton
              v-if="canClosePeriod && (row as unknown as FiscalPeriodRecord).status !== 'closed'"
              size="sm"
              variant="danger"
              @click="requestClosePeriod(row as unknown as FiscalPeriodRecord)"
            >
              <Lock class="w-3.5 h-3.5" aria-hidden="true" />
              Tutup Buku
            </AppButton>
            <AppButton
              v-if="canReopenPeriod && (row as unknown as FiscalPeriodRecord).status === 'closed'"
              size="sm"
              variant="secondary"
              @click="openReopenModal(row as unknown as FiscalPeriodRecord)"
            >
              <LockOpen class="w-3.5 h-3.5" aria-hidden="true" />
              Buka Kembali
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <!-- Tab 2: Saldo Awal Neraca -->
    <AppCard v-else>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Sumber Saldo Awal Neraca</h2>
          <p class="text-xs text-[var(--muted)]">
            Saldo awal dicatat sebagai sumber lalu diposting melalui JournalPostingService ke akun terkait dan Ekuitas Awal (3100).
          </p>
        </div>
        <div class="flex items-center gap-2">
          <AppButton size="sm" variant="secondary" :loading="openingBalancesQuery.isFetching.value" @click="openingBalancesQuery.refetch()">
            <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
            Segarkan
          </AppButton>
          <AppButton v-if="canRecordOb" size="sm" variant="primary" @click="openCreateOb">
            <Plus class="w-3.5 h-3.5" aria-hidden="true" />
            Catat Saldo Awal
          </AppButton>
        </div>
      </div>

      <div v-if="openingBalancesQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
        {{ extractApiError(openingBalancesQuery.error.value).message }}
      </div>

      <div v-else-if="openingBalancesQuery.isLoading.value" class="h-44 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

      <DataTable
        v-else
        :columns="obColumns"
        :rows="openingBalances as unknown as Record<string, unknown>[]"
        label="Tabel sumber saldo awal neraca"
        empty-text="Belum ada sumber saldo awal yang dicatat."
      >
        <template #cell-effective_date="{ value }">
          <span>{{ formatDateId(value as string) }}</span>
        </template>
        <template #cell-direction="{ value }">
          <span :class="['font-semibold', value === 'debit' ? 'text-[var(--debit-text)]' : 'text-[var(--credit-text)]']">
            {{ value === 'debit' ? 'Debit' : 'Kredit' }}
          </span>
        </template>
        <template #cell-amount="{ value }">
          <span class="font-semibold text-[var(--ink)]">{{ formatRupiah(value as string) }}</span>
        </template>
        <template #cell-status="{ value }">
          <StatusPill :tone="value === 'posted' ? 'good' : 'gold'">
            {{ value === 'posted' ? 'Posted' : 'Pending' }}
          </StatusPill>
        </template>
        <template #cell-journal="{ row }">
          <span class="text-xs font-mono-num text-[var(--ink-2)]">
            {{ (row as unknown as OpeningBalanceSourceRecord).journal_entry?.entry_number ?? 'Belum diposting' }}
          </span>
        </template>
        <template #cell-actions="{ row }">
            <AppButton
              v-if="canProcessOb && (row as unknown as OpeningBalanceSourceRecord).status !== 'posted'"
              size="sm"
              variant="primary"
              :disabled="!canApproveRecord('journal.post', (row as unknown as OpeningBalanceSourceRecord).created_by).allowed"
              :title="canApproveRecord('journal.post', (row as unknown as OpeningBalanceSourceRecord).created_by).reason ?? 'Posting saldo awal ke jurnal'"
              @click="openProcessOb(row as unknown as OpeningBalanceSourceRecord)"
            >
              Posting ke Jurnal
            </AppButton>
          </template>
        </DataTable>
      </AppCard>
    </div>

    <!-- Create Fiscal Period Modal -->
    <AppModal v-model:open="createPeriodOpen" title="Buat Periode Fiskal Baru" subtitle="Tentukan rentang tanggal periode akuntansi organisasi.">
      <form id="create-period-form" novalidate class="space-y-4" @submit.prevent="submitCreatePeriod">
        <div class="grid sm:grid-cols-2 gap-4">
          <AppField label="Kode Periode" required hint="Contoh: 2026-04" :error="periodErrors.code">
            <template #default="{ id, describedBy, invalid }">
              <input :id="id" v-model="periodForm.code" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" placeholder="2026-04" />
            </template>
          </AppField>

          <AppField label="Tipe Periode" :error="periodErrors.period_type">
            <template #default="{ id, describedBy, invalid }">
              <select :id="id" v-model="periodForm.period_type" :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input">
                <option value="monthly">Bulanan (Monthly)</option>
                <option value="quarterly">Triwulanan (Quarterly)</option>
                <option value="annual">Tahunan (Annual)</option>
              </select>
            </template>
          </AppField>
        </div>

        <AppField label="Nama Periode" required :error="periodErrors.name">
          <template #default="{ id, describedBy, invalid }">
            <input :id="id" v-model="periodForm.name" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" placeholder="April 2026" />
          </template>
        </AppField>

        <div class="grid sm:grid-cols-2 gap-4">
          <AppField label="Tanggal Mulai" required :error="periodErrors.start_date">
            <template #default="{ id, describedBy, invalid }">
              <input :id="id" v-model="periodForm.start_date" type="date" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" />
            </template>
          </AppField>

          <AppField label="Tanggal Selesai" required :error="periodErrors.end_date">
            <template #default="{ id, describedBy, invalid }">
              <input :id="id" v-model="periodForm.end_date" type="date" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" />
            </template>
          </AppField>
        </div>

        <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
          <input v-model="periodForm.is_current" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
          Tandai sebagai periode aktif berjalan
        </label>
      </form>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton type="submit" form="create-period-form" variant="primary" :loading="createPeriodMutation.isPending.value">
          Simpan Periode
        </AppButton>
      </template>
    </AppModal>

    <!-- Close Period Confirmation -->
    <ConfirmDialog
      v-model:open="closeConfirmOpen"
      title="Konfirmasi Tutup Periode Fiskal"
      :message="`Anda akan menutup periode ${periodToClose?.name ?? ''}. Setelah ditutup, seluruh transaksi baru pada rentang tanggal ini diblokir.`"
      confirm-label="Tutup Periode"
      variant="danger"
      :loading="closePeriodMutation.isPending.value"
      @confirm="periodToClose && closePeriodMutation.mutate(periodToClose.id)"
    />

    <!-- 409 SUBLEDGER_GL_DISCREPANCY / Reconciliation Blocker Modal -->
    <AppModal
      v-model:open="blockerOpen"
      title="Penutupan Periode Diblokir"
      subtitle="Sistem menemukan ketidaksesuaian subledger atau rekonsiliasi bank yang wajib diselesaikan terlebih dahulu."
      wide
    >
      <div v-if="blockerData" class="space-y-4">
        <div role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 flex items-start gap-3">
          <ShieldAlert class="w-5 h-5 shrink-0 mt-0.5" aria-hidden="true" />
          <div class="text-xs space-y-1">
            <p class="font-bold">Kode Blocker: {{ blockerData.error_code ?? 'PERIOD_CLOSE_BLOCKED' }}</p>
            <p>{{ blockerData.message }}</p>
          </div>
        </div>

        <div v-if="blockerData.reconciliation?.receivable_reconciliation" class="maarif-card-sub p-4 space-y-2 text-xs">
          <div class="font-semibold text-[var(--ink)]">Tie-Out Subledger Piutang (1210) vs Buku Besar</div>
          <div class="grid grid-cols-3 gap-3 font-mono-num">
            <div>
              <span class="block text-[var(--muted)]">Total Subledger</span>
              <span class="font-bold text-[var(--ink)]">{{ formatRupiah(blockerData.reconciliation.receivable_reconciliation.subledger_total) }}</span>
            </div>
            <div>
              <span class="block text-[var(--muted)]">Saldo GL 1210</span>
              <span class="font-bold text-[var(--ink)]">{{ formatRupiah(blockerData.reconciliation.receivable_reconciliation.gl_balance) }}</span>
            </div>
            <div>
              <span class="block text-[var(--muted)]">Selisih</span>
              <span class="font-bold text-[var(--bad)]">{{ formatRupiah(blockerData.reconciliation.receivable_reconciliation.discrepancy) }}</span>
            </div>
          </div>
        </div>

        <div v-if="blockerData.reconciliation?.fund_reconciliation" class="maarif-card-sub p-4 space-y-2 text-xs">
          <div class="font-semibold text-[var(--ink)]">Tie-Out Subledger Dana (21xx) vs Buku Besar</div>
          <div class="grid grid-cols-3 gap-3 font-mono-num">
            <div>
              <span class="block text-[var(--muted)]">Total Subledger</span>
              <span class="font-bold text-[var(--ink)]">{{ formatRupiah(blockerData.reconciliation.fund_reconciliation.subledger_total) }}</span>
            </div>
            <div>
              <span class="block text-[var(--muted)]">Saldo GL 21xx</span>
              <span class="font-bold text-[var(--ink)]">{{ formatRupiah(blockerData.reconciliation.fund_reconciliation.gl_balance) }}</span>
            </div>
            <div>
              <span class="block text-[var(--muted)]">Selisih</span>
              <span class="font-bold text-[var(--bad)]">{{ formatRupiah(blockerData.reconciliation.fund_reconciliation.discrepancy) }}</span>
            </div>
          </div>
        </div>

        <div v-if="blockerData.blocking_details?.blocking_reasons?.length" class="maarif-card-sub p-4 space-y-2 text-xs">
          <div class="font-semibold text-[var(--ink)] flex items-center gap-1.5">
            <AlertTriangle class="w-4 h-4 text-[var(--warn)]" aria-hidden="true" />
            Rincian Hambatan Rekonsiliasi Bank
          </div>
          <ul class="list-disc pl-5 space-y-1 text-[var(--ink-2)]">
            <li v-for="(item, idx) in blockerData.blocking_details.blocking_reasons" :key="idx">
              <span class="font-mono-num font-semibold">{{ item.code }}</span>: {{ item.message }}
            </li>
          </ul>
        </div>
      </div>

      <template #footer="{ close }">
        <AppButton variant="secondary" @click="close('ok')">Tutup</AppButton>
        <RouterLink to="/reconciliations">
          <AppButton variant="primary" @click="close('navigate')">Buka Rekonsiliasi Bank</AppButton>
        </RouterLink>
      </template>
    </AppModal>

    <!-- Reopen Period Modal -->
    <AppModal
      v-model:open="reopenModalOpen"
      title="Buka Kembali Periode Fiskal"
      :subtitle="`Periode ${periodToReopen?.name ?? ''} akan dibuka kembali dengan jejak audit wajib.`"
    >
      <form id="reopen-period-form" novalidate class="space-y-4" @submit.prevent="submitReopen">
        <AppField label="Alasan Audit Pembukaan Kembali" required hint="Minimal 5 karakter." :error="reopenReasonError">
          <template #default="{ id, describedBy, invalid }">
            <textarea
              :id="id"
              v-model="reopenReason"
              required
              minlength="5"
              :aria-describedby="describedBy"
              :aria-invalid="invalid"
              class="maarif-input"
              placeholder="Contoh: Penyesuaian audit akhir bulan atas biaya admin giro BRI"
            />
          </template>
        </AppField>
      </form>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton type="submit" form="reopen-period-form" variant="primary" :loading="reopenMutation.isPending.value">
          Buka Kembali Periode
        </AppButton>
      </template>
    </AppModal>

    <!-- Create Opening Balance Modal -->
    <AppModal v-model:open="obCreateOpen" title="Catat Sumber Saldo Awal" subtitle="Catat saldo awal rekening bank atau akun neraca sebelum diposting ke buku besar.">
      <form id="create-ob-form" novalidate class="space-y-4" @submit.prevent="submitCreateOb">
        <AppField label="Rekening Bank (Opsional)" hint="Kosongkan jika saldo awal ditujukan untuk akun kewajiban/piutang non-bank.">
          <template #default="{ id, describedBy }">
            <select :id="id" v-model="obForm.bank_account_id" :aria-describedby="describedBy" class="maarif-input">
              <option value="">Non-Bank / Pilih Akun Saat Posting</option>
              <option v-for="bank in bankAccountsQuery.data.value ?? []" :key="bank.id" :value="String(bank.id)">
                {{ bank.bank_name }} - {{ bank.account_number }}
              </option>
            </select>
          </template>
        </AppField>

        <div class="grid sm:grid-cols-2 gap-4">
          <AppField label="Tanggal Efektif" required :error="obErrors.effective_date">
            <template #default="{ id, describedBy, invalid }">
              <input :id="id" v-model="obForm.effective_date" type="date" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" />
            </template>
          </AppField>

          <AppField label="Arah Saldo" required :error="obErrors.direction">
            <template #default="{ id, describedBy, invalid }">
              <select :id="id" v-model="obForm.direction" :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input">
                <option value="debit">Debit (Aset / Kas / Bank)</option>
                <option value="credit">Kredit (Kewajiban / Titipan)</option>
              </select>
            </template>
          </AppField>
        </div>

        <AppField label="Nominal (Rp)" required hint="Gunakan titik desimal untuk sen, misal 72125396.20" :error="obErrors.amount">
          <template #default="{ id, describedBy, invalid }">
            <input
              :id="id"
              v-model="obForm.amount"
              type="text"
              inputmode="decimal"
              required
              :aria-describedby="describedBy"
              :aria-invalid="invalid"
              class="maarif-input font-mono-num"
              placeholder="72125396.20"
            />
          </template>
        </AppField>

        <AppField label="Uraian" :error="obErrors.description">
          <template #default="{ id, describedBy, invalid }">
            <textarea
              :id="id"
              v-model="obForm.description"
              :aria-describedby="describedBy"
              :aria-invalid="invalid"
              class="maarif-input"
              placeholder="Saldo Awal BRI Giro 308 per 1 Maret 2026"
            />
          </template>
        </AppField>
      </form>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton type="submit" form="create-ob-form" variant="primary" :loading="createObMutation.isPending.value">
          Simpan Sumber Saldo Awal
        </AppButton>
      </template>
    </AppModal>

    <!-- Process Opening Balance Modal -->
    <AppModal
      v-model:open="obProcessOpen"
      title="Posting Saldo Awal ke Jurnal"
      :subtitle="`Nominal ${selectedOb ? formatRupiah(selectedOb.amount) : ''} akan diposting melalui JournalPostingService.`"
    >
      <div class="space-y-4">
        <p class="text-xs text-[var(--ink-2)] leading-relaxed">
          {{ selectedOb?.description || 'Sumber saldo awal siap diposting.' }}
        </p>

        <AppField
          v-if="selectedOb && !selectedOb.bank_account_id"
          label="Akun COA Tujuan (Wajib untuk Non-Bank)"
          hint="Pilih akun postable tujuan posting saldo awal."
        >
          <template #default="{ id, describedBy }">
            <select :id="id" v-model="explicitAccountId" :aria-describedby="describedBy" class="maarif-input">
              <option value="">Pilih akun COA...</option>
              <option v-for="acc in postableAccountsQuery.data.value ?? []" :key="acc.id" :value="String(acc.id)">
                {{ acc.code }} - {{ acc.name }}
              </option>
            </select>
          </template>
        </AppField>
      </div>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton
          variant="primary"
          :loading="processObMutation.isPending.value"
          @click="submitProcessOb"
        >
          Setujui &amp; Posting Jurnal
        </AppButton>
      </template>
    </AppModal>
  </section>
</template>
