<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  CheckCircle2,
  GitMerge,
  Layers,
  Plus,
  RefreshCw,
  RotateCcw,
  Send,
  ShieldAlert,
  Sparkles,
  Unlink2,
  Wrench,
  XCircle,
} from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import AnimatedMoney from '@/components/ui/AnimatedMoney.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import { fetchBankAccounts } from '@/services/masterDataApi';
import {
  aggregateMatchReconciliationItems,
  autoMatchReconciliation,
  createReconciliation,
  fetchReconciliationDetail,
  fetchReconciliations,
  fetchReconciliationUnmatched,
  manualMatchReconciliationItem,
  refreshReconciliationBalances,
  storeReconciliationException,
  transitionReconciliationException,
  transitionReconciliationSession,
  unmatchReconciliationItem,
} from '@/services/reconciliationsApi';
import { useNotificationStore } from '@/stores/notificationStore';
import { useTenantStore } from '@/stores/tenantStore';
import type { BankAccountRecord } from '@/types/accounting';
import type {
  ReconciliationItemRecord,
  ReconciliationRecord,
  UnmatchedDataPayload,
} from '@/types/reconciliations';
import { formatDateId } from '@/utils/date';

const { formatRupiah } = useMoney();
const { hasPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();
const tenant = useTenantStore();

const sectionRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);
useSplitHeading(
  headingRef,
  computed(() => 'Rekonsiliasi Bank')
);

const loading = ref(false);
const busy = ref(false);
const sessions = ref<ReconciliationRecord[]>([]);
const bankAccounts = ref<BankAccountRecord[]>([]);
const selectedBankFilter = ref<string>('');
const activeSession = ref<ReconciliationRecord | null>(null);

usePageMotion(sectionRef, [activeSession, loading, sessions]);
const unmatched = ref<UnmatchedDataPayload>({
  unmatched_bank_transactions: [],
  unmatched_journal_lines: [],
});

const selectedBankIds = ref<number[]>([]);
const selectedLineIds = ref<number[]>([]);

const createOpen = ref(false);
const createError = ref<string | null>(null);
const createForm = reactive({
  bank_account_id: null as number | null,
  fiscal_period_id: null as number | null,
  reconciliation_date: new Date().toISOString().slice(0, 10),
  statement_opening_balance: '0.00',
  statement_ending_balance: '0.00',
  notes: '',
});

const exceptionOpen = ref(false);
const exceptionError = ref<string | null>(null);
const exceptionForm = reactive({
  item_type: 'BANK_FEE',
  reconciliation_side: 'bank' as 'bank' | 'book',
  amount: '0.00',
  reason: '',
});

const canExecute = computed(() => hasPermission('reconciliation.execute'));
const canApprove = computed(() => hasPermission('reconciliation.approve_exception'));

// Mandatory ConfirmDialog for destructive reconciliation actions (reopen, reject, cancel, rejectException, unmatch — min 10 trimmed chars)
type ReconDestructiveTarget =
  | { kind: 'session'; action: 'reject' | 'reopen' | 'cancel'; session: ReconciliationRecord }
  | { kind: 'reject-exception'; sessionId: number; item: ReconciliationItemRecord }
  | { kind: 'unmatch-item'; sessionId: number; item: ReconciliationItemRecord };

const destructiveOpen = ref(false);
const destructiveTarget = ref<ReconDestructiveTarget | null>(null);
const destructiveReason = ref('');
const destructiveError = ref<string | null>(null);
const destructiveSubmitting = ref(false);

const destructiveTrimmedLength = computed(() => destructiveReason.value.trim().length);
const destructiveReasonValid = computed(() => destructiveTrimmedLength.value >= 10);

const destructiveTitle = computed(() => {
  const t = destructiveTarget.value;
  if (!t) return 'Konfirmasi Tindakan Rekonsiliasi';
  if (t.kind === 'reject-exception') return 'Konfirmasi Penolakan Exception Rekonsiliasi';
  if (t.kind === 'unmatch-item') return 'Konfirmasi Pelepasan Pasangan (Unmatch)';
  switch (t.action) {
    case 'reopen':
      return 'Konfirmasi Buka Kembali (Reopen) Sesi Rekonsiliasi';
    case 'reject':
      return 'Konfirmasi Penolakan Sesi Rekonsiliasi';
    default:
      return 'Konfirmasi Pembatalan Sesi Rekonsiliasi';
  }
});

const destructiveMessage = computed(() => {
  const t = destructiveTarget.value;
  if (!t) return '';
  if (t.kind === 'reject-exception') {
    return `Anda akan menolak exception ${t.item.item_type} (#${t.item.id}) senilai ${formatRupiah(t.item.statement_amount ?? t.item.amount)}. Item ini tidak akan diposting sebagai jurnal penyesuaian.`;
  }
  if (t.kind === 'unmatch-item') {
    return `Anda akan melepas pasangan (unmatch) item rekonsiliasi ${t.item.item_type} (#${t.item.id}). Mutasi bank dan baris jurnal terkait akan kembali berstatus belum cocok (unmatched).`;
  }
  const bankLabel = t.session.bank_account?.account_name ?? `Sesi #${t.session.id}`;
  if (t.action === 'reopen') {
    return `Anda akan membuka kembali sesi rekonsiliasi #${t.session.id} (${bankLabel}) yang sudah final (completed). Status mutasi bank akan diturunkan agar dapat direvisi kembali.`;
  }
  if (t.action === 'reject') {
    return `Anda akan menolak pengajuan finalisasi sesi rekonsiliasi #${t.session.id} (${bankLabel}) dan mengembalikannya untuk revisi.`;
  }
  return `Anda akan membatalkan sesi rekonsiliasi #${t.session.id} (${bankLabel}) dan melepas seluruh kunci mutasi bank yang terkait dengan sesi ini.`;
});

const destructiveConfirmLabel = computed(() => {
  const t = destructiveTarget.value;
  if (!t) return 'Konfirmasi';
  if (t.kind === 'reject-exception') return 'Ya, Tolak Exception';
  if (t.kind === 'unmatch-item') return 'Ya, Lepas Pasangan';
  if (t.action === 'reopen') return 'Ya, Reopen Sesi';
  if (t.action === 'reject') return 'Ya, Tolak Sesi';
  return 'Ya, Batalkan Sesi';
});

function openDestructiveDialog(target: ReconDestructiveTarget) {
  destructiveTarget.value = target;
  destructiveReason.value = '';
  destructiveError.value = null;
  destructiveOpen.value = true;
}

function closeDestructiveDialog() {
  destructiveOpen.value = false;
  destructiveTarget.value = null;
  destructiveReason.value = '';
  destructiveError.value = null;
}

async function confirmDestructiveAction() {
  if (!destructiveTarget.value || destructiveSubmitting.value) return;
  const trimmed = destructiveReason.value.trim();
  if (trimmed.length < 10) {
    destructiveError.value = 'Alasan tindakan wajib diisi minimal 10 karakter (tidak termasuk spasi kosong).';
    return;
  }
  destructiveError.value = null;
  destructiveSubmitting.value = true;
  busy.value = true;
  const t = destructiveTarget.value;
  try {
    if (t.kind === 'reject-exception') {
      const res = await transitionReconciliationException(t.sessionId, t.item.id, 'rejectException', {
        reason: trimmed,
      });
      notify.push(res.message, 'good');
      closeDestructiveDialog();
      await openSession(t.sessionId);
    } else if (t.kind === 'unmatch-item') {
      const res = await unmatchReconciliationItem(t.sessionId, t.item.id, trimmed);
      notify.push(res.message, 'good');
      closeDestructiveDialog();
      await openSession(t.sessionId);
    } else {
      const res = await transitionReconciliationSession(t.session.id, t.action, { reason: trimmed });
      notify.push(res.message, 'good');
      closeDestructiveDialog();
      await loadSessions();
      await openSession(t.session.id);
    }
  } catch (err) {
    const msg = extractApiError(err).message;
    destructiveError.value = msg;
    notify.push(msg, 'bad');
  } finally {
    destructiveSubmitting.value = false;
    busy.value = false;
  }
}

const sessionColumns: TableColumn[] = [
  { key: 'reconciliation_date', label: 'Tanggal & Periode' },
  { key: 'bank_account', label: 'Rekening Bank' },
  { key: 'statement_ending_balance', label: 'Saldo Koran', align: 'right', mono: true },
  { key: 'book_ending_balance', label: 'Saldo Buku', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const itemColumns: TableColumn[] = [
  { key: 'item_type', label: 'Jenis & Level' },
  { key: 'match_status', label: 'Status' },
  { key: 'statement_amount', label: 'Nominal Koran', align: 'right', mono: true },
  { key: 'book_amount', label: 'Nominal Buku', align: 'right', mono: true },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asRecon(row: Record<string, unknown>): ReconciliationRecord {
  return row as unknown as ReconciliationRecord;
}

function asItem(row: Record<string, unknown>): ReconciliationItemRecord {
  return row as unknown as ReconciliationItemRecord;
}

function getBankEndingBalance(r: ReconciliationRecord): string | null | undefined {
  return r.bank_balance ?? r.statement_ending_balance;
}

function getBookEndingBalance(r: ReconciliationRecord): string | null | undefined {
  return r.book_balance ?? r.book_ending_balance;
}

function getVarianceBalance(r: ReconciliationRecord): string {
  return r.unexplained_difference ?? r.difference ?? r.variance_amount ?? '0.00';
}

function statusTone(status: string): 'good' | 'warn' | 'bad' | 'info' | 'neutral' {
  switch (status) {
    case 'completed':
    case 'matched':
    case 'approved_exception':
      return 'good';
    case 'pending_approval':
    case 'in_progress':
      return 'warn';
    case 'rejected':
    case 'cancelled':
      return 'bad';
    default:
      return 'neutral';
  }
}

async function loadSessions() {
  loading.value = true;
  try {
    const [res, banks] = await Promise.all([
      fetchReconciliations({
        bank_account_id: selectedBankFilter.value ? Number(selectedBankFilter.value) : undefined,
      }),
      bankAccounts.value.length > 0 ? Promise.resolve(bankAccounts.value) : fetchBankAccounts(),
    ]);
    sessions.value = res.data ?? [];
    bankAccounts.value = banks;
    if (!createForm.bank_account_id && banks.length > 0) createForm.bank_account_id = banks[0].id;
    if (!createForm.fiscal_period_id && tenant.fiscalPeriods.length > 0) {
      createForm.fiscal_period_id = tenant.fiscalPeriods[0].id;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function openSession(id: number) {
  busy.value = true;
  selectedBankIds.value = [];
  selectedLineIds.value = [];
  try {
    const [detail, unm] = await Promise.all([
      fetchReconciliationDetail(id),
      fetchReconciliationUnmatched(id).catch(() => ({
        unmatched_bank_transactions: [],
        unmatched_journal_lines: [],
      })),
    ]);
    activeSession.value = detail;
    unmatched.value = unm;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busy.value = false;
  }
}

async function submitCreateSession() {
  createError.value = null;
  if (!createForm.bank_account_id || !createForm.fiscal_period_id) {
    createError.value = 'Pilih rekening bank dan periode akuntansi.';
    return;
  }
  busy.value = true;
  try {
    const res = await createReconciliation({
      bank_account_id: createForm.bank_account_id,
      fiscal_period_id: createForm.fiscal_period_id,
      reconciliation_date: createForm.reconciliation_date || null,
      statement_opening_balance: createForm.statement_opening_balance,
      statement_ending_balance: createForm.statement_ending_balance,
      notes: createForm.notes.trim() || null,
    });
    notify.push(res.message, 'good');
    createOpen.value = false;
    await loadSessions();
    if (res.data?.id) {
      await openSession(res.data.id);
    }
  } catch (err) {
    createError.value = extractApiError(err).message;
  } finally {
    busy.value = false;
  }
}

async function handleRefreshBalances() {
  if (!activeSession.value) return;
  busy.value = true;
  try {
    const res = await refreshReconciliationBalances(activeSession.value.id);
    notify.push(res.message, 'good');
    await openSession(activeSession.value.id);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busy.value = false;
  }
}

async function handleAutoMatch() {
  if (!activeSession.value) return;
  busy.value = true;
  try {
    const res = await autoMatchReconciliation(activeSession.value.id, 3);
    notify.push(res.message, 'good');
    await openSession(activeSession.value.id);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busy.value = false;
  }
}

function toggleBankSelection(id: number) {
  if (selectedBankIds.value.includes(id)) {
    selectedBankIds.value = selectedBankIds.value.filter((x) => x !== id);
  } else {
    selectedBankIds.value = [...selectedBankIds.value, id];
  }
}

function toggleLineSelection(id: number) {
  if (selectedLineIds.value.includes(id)) {
    selectedLineIds.value = selectedLineIds.value.filter((x) => x !== id);
  } else {
    selectedLineIds.value = [...selectedLineIds.value, id];
  }
}

async function handleManualMatch() {
  if (!activeSession.value || selectedBankIds.value.length !== 1 || selectedLineIds.value.length !== 1) return;
  busy.value = true;
  try {
    const res = await manualMatchReconciliationItem(activeSession.value.id, {
      bank_transaction_id: selectedBankIds.value[0],
      journal_line_id: selectedLineIds.value[0],
      evidence: 'Pencocokan manual 1:1 oleh operator rekonsiliasi',
    });
    notify.push(res.message, 'good');
    await openSession(activeSession.value.id);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busy.value = false;
  }
}

async function handleAggregateMatch() {
  if (!activeSession.value || selectedBankIds.value.length === 0 || selectedLineIds.value.length === 0) return;
  busy.value = true;
  try {
    const res = await aggregateMatchReconciliationItems(activeSession.value.id, {
      bank_transaction_ids: selectedBankIds.value,
      journal_line_ids: selectedLineIds.value,
      evidence: 'Aggregate match L3 via panel rekonsiliasi',
    });
    notify.push(res.message, 'good');
    await openSession(activeSession.value.id);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busy.value = false;
  }
}

function handleUnmatch(item: ReconciliationItemRecord) {
  if (!activeSession.value) return;
  openDestructiveDialog({
    kind: 'unmatch-item',
    sessionId: activeSession.value.id,
    item,
  });
}

async function submitException() {
  if (!activeSession.value) return;
  exceptionError.value = null;
  if (!exceptionForm.reason.trim()) {
    exceptionError.value = 'Alasan reconciling item / exception wajib diisi.';
    return;
  }
  busy.value = true;
  try {
    const res = await storeReconciliationException(activeSession.value.id, {
      item_type: exceptionForm.item_type,
      reconciliation_side: exceptionForm.reconciliation_side,
      amount: exceptionForm.amount,
      reason: exceptionForm.reason.trim(),
    });
    notify.push(res.message, 'good');
    exceptionOpen.value = false;
    exceptionForm.reason = '';
    await openSession(activeSession.value.id);
  } catch (err) {
    exceptionError.value = extractApiError(err).message;
  } finally {
    busy.value = false;
  }
}

async function handleExceptionAction(
  item: ReconciliationItemRecord,
  action: 'approveException' | 'rejectException' | 'postAdjustment'
) {
  if (!activeSession.value) return;
  if (action === 'rejectException') {
    openDestructiveDialog({
      kind: 'reject-exception',
      sessionId: activeSession.value.id,
      item,
    });
    return;
  }
  busy.value = true;
  try {
    const res = await transitionReconciliationException(activeSession.value.id, item.id, action);
    notify.push(res.message, 'good');
    await openSession(activeSession.value.id);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busy.value = false;
  }
}

async function handleSessionLifecycle(action: 'submit' | 'approve' | 'reject' | 'reopen' | 'cancel') {
  if (!activeSession.value) return;
  if (action === 'reject' || action === 'reopen' || action === 'cancel') {
    openDestructiveDialog({
      kind: 'session',
      action,
      session: activeSession.value,
    });
    return;
  }
  busy.value = true;
  try {
    const res = await transitionReconciliationSession(activeSession.value.id, action);
    notify.push(res.message, 'good');
    await loadSessions();
    await openSession(activeSession.value.id);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busy.value = false;
  }
}

onMounted(() => {
  loadSessions();
});
</script>

<template>
  <section ref="sectionRef" class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 ref="headingRef" class="text-[1.75rem] font-bold tracking-tight text-[var(--ink)]">
          Rekonsiliasi Bank
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          Pencocokan otomatis L1/L2/L3 dan manual mutasi rekening koran BRI terhadap buku bank GL 11xx dengan persetujuan Maker-Checker.
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <select
          v-model="selectedBankFilter"
          aria-label="Filter rekening bank"
          class="maarif-input !w-auto min-w-[200px]"
          @change="loadSessions"
        >
          <option value="">Semua Rekening Bank</option>
          <option v-for="b in bankAccounts" :key="b.id" :value="String(b.id)">
            {{ b.account_name }} ({{ b.account_number }})
          </option>
        </select>
        <AppButton v-if="canExecute" variant="primary" size="sm" @click="createOpen = true">
          <Plus :size="15" />
          Buat Sesi Rekonsiliasi
        </AppButton>
        <AppButton variant="secondary" size="sm" :loading="loading" @click="loadSessions">
          <RefreshCw :size="15" />
          Muat Ulang
        </AppButton>
      </div>
    </div>

    <AppCard>
      <DataTable
        :columns="sessionColumns"
        :rows="sessions as unknown as Record<string, unknown>[]"
        label="Daftar sesi rekonsiliasi bank"
        empty-text="Belum ada sesi rekonsiliasi bank."
      >
        <template #cell-reconciliation_date="{ row }">
          <div class="text-xs">
            <p class="font-semibold">{{ formatDateId(asRecon(row).reconciliation_date) }}</p>
            <p class="text-[var(--muted)]">
              {{ asRecon(row).fiscal_period?.name ?? `${formatDateId(asRecon(row).period_start)} s.d. ${formatDateId(asRecon(row).period_end)}` }}
            </p>
          </div>
        </template>
        <template #cell-bank_account="{ row }">
          <div class="text-xs">
            <p class="font-medium">{{ asRecon(row).bank_account?.account_name ?? 'Rekening Bank' }}</p>
            <p class="font-mono-num text-[var(--muted)]">{{ asRecon(row).bank_account?.account_number ?? '-' }}</p>
          </div>
        </template>
        <template #cell-statement_ending_balance="{ row }">
          {{ formatRupiah(getBankEndingBalance(asRecon(row))) }}
        </template>
        <template #cell-book_ending_balance="{ row }">
          {{ formatRupiah(getBookEndingBalance(asRecon(row))) }}
        </template>
        <template #cell-status="{ row }">
          <StatusPill :tone="statusTone(asRecon(row).status)">{{ asRecon(row).status }}</StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <AppButton variant="secondary" size="sm" @click="openSession(asRecon(row).id)">
            Buka Workbench
          </AppButton>
        </template>
      </DataTable>
    </AppCard>

    <AppCard v-if="activeSession" class="space-y-5">
      <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div class="flex flex-wrap items-center gap-2">
            <h2 class="text-base font-bold text-[var(--ink)]">
              Workbench Rekonsiliasi #{{ activeSession.id }} ({{ activeSession.bank_account?.account_name ?? 'Bank' }})
            </h2>
            <StatusPill :tone="statusTone(activeSession.status)">{{ activeSession.status }}</StatusPill>
          </div>
          <p class="text-xs text-[var(--muted)] mt-1">
            Periode {{ formatDateId(activeSession.period_start) }} s.d. {{ formatDateId(activeSession.period_end) }}
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <AppButton v-if="canExecute" variant="secondary" size="sm" :loading="busy" @click="handleRefreshBalances">
            <RefreshCw :size="14" />
            Refresh Saldo
          </AppButton>
          <AppButton v-if="canExecute" variant="gold" size="sm" :loading="busy" @click="handleAutoMatch">
            <Sparkles :size="14" />
            Auto-Match L1/L2/L3
          </AppButton>
          <AppButton v-if="canExecute" variant="secondary" size="sm" @click="exceptionOpen = true">
            <Wrench :size="14" />
            Ajukan Exception
          </AppButton>
          <AppButton
            v-if="canExecute && (activeSession.status === 'draft' || activeSession.status === 'in_progress')"
            variant="primary"
            size="sm"
            :loading="busy"
            @click="handleSessionLifecycle('submit')"
          >
            <Send :size="14" />
            Submit Approval
          </AppButton>
          <AppButton
            v-if="canApprove && activeSession.status === 'pending_approval'"
            variant="primary"
            size="sm"
            :disabled="!canApproveRecord('reconciliation.approve_exception', activeSession.created_by).allowed"
            :loading="busy"
            @click="handleSessionLifecycle('approve')"
          >
            <CheckCircle2 :size="14" />
            Setujui &amp; Finalisasi
          </AppButton>
          <AppButton
            v-if="canApprove && activeSession.status === 'completed'"
            variant="ghost"
            size="sm"
            @click="handleSessionLifecycle('reopen')"
          >
            <RotateCcw :size="14" />
            Reopen
          </AppButton>
        </div>
      </div>

      <p
        v-if="
          activeSession.status === 'pending_approval' &&
          canApprove &&
          !canApproveRecord('reconciliation.approve_exception', activeSession.created_by).allowed
        "
        role="alert"
        class="rounded-xl bg-[var(--warn-soft)] p-3 text-xs text-[var(--warn)] flex items-center gap-2"
      >
        <ShieldAlert :size="15" class="shrink-0" />
        <span>Maker pembuat sesi rekonsiliasi tidak diperbolehkan menyetujui finalisasi sendiri (DEC-002).</span>
      </p>

      <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">Saldo Rekening Koran Akhir</p>
          <p class="font-mono-num text-base font-bold text-[var(--ink)] mt-1">
            <AnimatedMoney :value="getBankEndingBalance(activeSession)" />
          </p>
        </div>
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">Saldo Buku Besar (GL)</p>
          <p class="font-mono-num text-base font-bold text-[var(--ink)] mt-1">
            <AnimatedMoney :value="getBookEndingBalance(activeSession)" />
          </p>
        </div>
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3.5 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">Selisih Rekonsiliasi</p>
          <p class="font-mono-num text-base font-bold text-[var(--accent)] mt-1">
            <AnimatedMoney :value="getVarianceBalance(activeSession)" />
          </p>
        </div>
      </div>

      <div class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h3 class="text-sm font-semibold text-[var(--ink)]">
            Pencocokan Unmatched (Bank vs Buku Besar)
          </h3>
          <div v-if="canExecute" class="flex flex-wrap gap-2">
            <AppButton
              variant="secondary"
              size="sm"
              :disabled="selectedBankIds.length !== 1 || selectedLineIds.length !== 1 || busy"
              @click="handleManualMatch"
            >
              <GitMerge :size="14" />
              Pasangkan 1:1
            </AppButton>
            <AppButton
              variant="primary"
              size="sm"
              :disabled="selectedBankIds.length === 0 || selectedLineIds.length === 0 || busy"
              @click="handleAggregateMatch"
            >
              <Layers :size="14" />
              Aggregate Match L3 ({{ selectedBankIds.length }} vs {{ selectedLineIds.length }})
            </AppButton>
          </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <div class="rounded-xl border border-[var(--line)] p-3 space-y-2">
            <h4 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
              Mutasi Bank Belum Cocok ({{ unmatched.unmatched_bank_transactions.length }})
            </h4>
            <div v-if="unmatched.unmatched_bank_transactions.length === 0" class="text-xs text-[var(--muted)] py-4 text-center">
              Semua mutasi bank telah dicocokkan.
            </div>
            <label
              v-for="btx in unmatched.unmatched_bank_transactions"
              :key="btx.id"
              class="flex items-start gap-2.5 rounded-lg border border-[var(--line)] bg-[var(--card-2)] p-2.5 text-xs cursor-pointer"
            >
              <input
                type="checkbox"
                :checked="selectedBankIds.includes(btx.id)"
                @change="toggleBankSelection(btx.id)"
              />
              <div class="flex-1 min-w-0">
                <div class="flex justify-between gap-2">
                  <span class="font-medium">{{ formatDateId(btx.transaction_date) }} ({{ btx.direction }})</span>
                  <span class="font-mono-num font-semibold">{{ formatRupiah(btx.amount) }}</span>
                </div>
                <p class="text-[var(--muted)] truncate mt-0.5">{{ btx.description }}</p>
              </div>
            </label>
          </div>

          <div class="rounded-xl border border-[var(--line)] p-3 space-y-2">
            <h4 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
              Baris Jurnal GL Belum Cocok ({{ unmatched.unmatched_journal_lines.length }})
            </h4>
            <div v-if="unmatched.unmatched_journal_lines.length === 0" class="text-xs text-[var(--muted)] py-4 text-center">
              Semua baris jurnal kas/bank telah dicocokkan.
            </div>
            <label
              v-for="jl in unmatched.unmatched_journal_lines"
              :key="jl.id"
              class="flex items-start gap-2.5 rounded-lg border border-[var(--line)] bg-[var(--card-2)] p-2.5 text-xs cursor-pointer"
            >
              <input
                type="checkbox"
                :checked="selectedLineIds.includes(jl.id)"
                @change="toggleLineSelection(jl.id)"
              />
              <div class="flex-1 min-w-0">
                <div class="flex justify-between gap-2">
                  <span class="font-mono-num font-medium">{{ jl.entry_number }} ({{ formatDateId(jl.entry_date) }})</span>
                  <span class="font-mono-num font-semibold">
                    {{ formatRupiah(jl.debit !== '0.00' ? jl.debit : jl.credit) }}
                  </span>
                </div>
                <p class="text-[var(--muted)] truncate mt-0.5">{{ jl.entry_description }}</p>
              </div>
            </label>
          </div>
        </div>
      </div>

      <div class="space-y-2">
        <h3 class="text-sm font-semibold text-[var(--ink)]">Item Hasil Match &amp; Exception</h3>
        <DataTable
          :columns="itemColumns"
          :rows="(activeSession.items ?? []) as unknown as Record<string, unknown>[]"
          label="Daftar item rekonsiliasi"
          empty-text="Belum ada item rekonsiliasi."
        >
          <template #cell-item_type="{ row }">
            <div class="text-xs">
              <p class="font-semibold">{{ asItem(row).item_type }}</p>
              <p class="text-[var(--muted)]">{{ asItem(row).reason ?? asItem(row).evidence ?? '-' }}</p>
            </div>
          </template>
          <template #cell-match_status="{ row }">
            <StatusPill :tone="statusTone(asItem(row).match_status)">
              {{ asItem(row).match_status }}
            </StatusPill>
          </template>
          <template #cell-statement_amount="{ row }">
            {{ formatRupiah(asItem(row).statement_amount ?? asItem(row).amount) }}
          </template>
          <template #cell-book_amount="{ row }">
            {{ formatRupiah(asItem(row).book_amount) }}
          </template>
          <template #cell-actions="{ row }">
            <div class="flex justify-end gap-1.5">
              <AppButton
                v-if="canApprove && asItem(row).match_status === 'pending_approval'"
                variant="primary"
                size="sm"
                :disabled="!canApproveRecord('reconciliation.approve_exception', asItem(row).created_by).allowed"
                @click="handleExceptionAction(asItem(row), 'approveException')"
              >
                <CheckCircle2 :size="14" />
                Setujui
              </AppButton>
              <AppButton
                v-if="canApprove && asItem(row).match_status === 'pending_approval'"
                variant="danger"
                size="sm"
                @click="handleExceptionAction(asItem(row), 'rejectException')"
              >
                <XCircle :size="14" />
                Tolak
              </AppButton>
              <AppButton
                v-if="canApprove && asItem(row).match_status === 'approved_exception'"
                variant="gold"
                size="sm"
                @click="handleExceptionAction(asItem(row), 'postAdjustment')"
              >
                Post Adjustment
              </AppButton>
              <AppButton
                v-if="canExecute && asItem(row).match_status === 'matched'"
                variant="ghost"
                size="sm"
                @click="handleUnmatch(asItem(row))"
              >
                <Unlink2 :size="14" />
                Unmatch
              </AppButton>
            </div>
          </template>
        </DataTable>
      </div>
    </AppCard>

    <AppModal :open="createOpen" title="Buat Sesi Rekonsiliasi Bank" @close="createOpen = false">
      <div class="space-y-3.5">
        <div v-if="createError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ createError }}
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Rekening Bank" required>
            <select :id="id" v-model="createForm.bank_account_id" class="maarif-input">
              <option v-for="b in bankAccounts" :key="b.id" :value="b.id">
                {{ b.account_name }} ({{ b.account_number }})
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Periode Akuntansi" required>
            <select :id="id" v-model="createForm.fiscal_period_id" class="maarif-input">
              <option v-for="fp in tenant.fiscalPeriods" :key="fp.id" :value="fp.id">
                {{ fp.name }} ({{ fp.status }})
              </option>
            </select>
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Saldo Awal Rekening Koran (Rp)">
            <input :id="id" v-model="createForm.statement_opening_balance" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
          </AppField>
          <AppField v-slot="{ id }" label="Saldo Akhir Rekening Koran (Rp)">
            <input :id="id" v-model="createForm.statement_ending_balance" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
          </AppField>
        </div>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="busy" @click="submitCreateSession">
          Buat Sesi
        </AppButton>
      </template>
    </AppModal>

    <AppModal :open="exceptionOpen" title="Ajukan Exception / Reconciling Item" @close="exceptionOpen = false">
      <div class="space-y-3.5">
        <div v-if="exceptionError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ exceptionError }}
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Jenis Item" required>
            <select :id="id" v-model="exceptionForm.item_type" class="maarif-input">
              <option value="BANK_FEE">Biaya Admin / Jasa Bank</option>
              <option value="BANK_INTEREST">Bunga / Jasa Giro Bank</option>
              <option value="DEPOSIT_IN_TRANSIT">Setoran Dalam Perjalanan</option>
              <option value="OUTSTANDING_CHECK">Cek / Transfer Beredar</option>
              <option value="OTHER">Lainnya</option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Sisi Selisih" required>
            <select :id="id" v-model="exceptionForm.reconciliation_side" class="maarif-input">
              <option value="bank">Sisi Bank</option>
              <option value="book">Sisi Buku Besar</option>
            </select>
          </AppField>
        </div>
        <AppField v-slot="{ id }" label="Nominal (Rp)" required>
          <input :id="id" v-model="exceptionForm.amount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
        </AppField>
        <AppField v-slot="{ id }" label="Alasan / Bukti Dokumen" required>
          <textarea :id="id" v-model="exceptionForm.reason" rows="2" class="maarif-input" placeholder="Biaya administrasi bulanan bank BRI..." />
        </AppField>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="busy" @click="submitException">
          Simpan Exception
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      :open="destructiveOpen"
      :title="destructiveTitle"
      :message="destructiveMessage"
      :confirm-label="destructiveConfirmLabel"
      variant="danger"
      :loading="destructiveSubmitting"
      :confirm-disabled="!destructiveReasonValid"
      @update:open="(v) => { if (!v) closeDestructiveDialog(); }"
      @cancel="closeDestructiveDialog"
      @confirm="confirmDestructiveAction"
    >
      <div class="mt-3 space-y-2">
        <div
          v-if="destructiveError"
          role="alert"
          class="rounded-xl bg-[var(--bad-soft)] p-2.5 text-xs text-[var(--bad)]"
        >
          {{ destructiveError }}
        </div>
        <AppField v-slot="{ id }" label="Alasan Audit (wajib minimal 10 karakter)" required>
          <textarea
            :id="id"
            v-model="destructiveReason"
            rows="3"
            class="maarif-input"
            placeholder="Jelaskan alasan audit untuk pembukaan kembali, penolakan, pembatalan, atau unmatch..."
          />
        </AppField>
        <p class="text-[11px] text-[var(--muted)]">
          Jumlah karakter terisi (setelah trim):
          <span :class="destructiveReasonValid ? 'font-semibold text-[var(--good)]' : 'font-semibold text-[var(--warn)]'">
            {{ destructiveTrimmedLength }}/10
          </span>
        </p>
      </div>
    </ConfirmDialog>
  </section>
</template>
