<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import {
  AlertTriangle,
  CheckCircle2,
  Eye,
  Play,
  RefreshCw,
  RotateCcw,
  ShieldAlert,
  XCircle,
} from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AnimatedMoney from '@/components/ui/AnimatedMoney.vue';
import AppDrawer from '@/components/ui/AppDrawer.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { centsToDecimalString, parseMoneyToCents, useMoney } from '@/composables/useMoney';
import { usePageMotion } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  approveAndPostBusinessTransaction,
  executeAutoPostBatch,
  fetchBusinessTransactionDetail,
  fetchBusinessTransactions,
  fetchPendingPostingQueue,
  fetchPostingExceptionsQueue,
  rejectBusinessTransaction,
  reverseBusinessTransaction,
} from '@/services/journalsApi';
import { useNotificationStore } from '@/stores/notificationStore';
import {
  resolveJournalCreatorId,
  type AutoPostBatchResult,
  type BusinessTransactionRecord,
} from '@/types/journals';
import { formatDateId } from '@/utils/date';

const emit = defineEmits<{
  posted: [];
}>();

const { formatRupiah } = useMoney();
const { hasPermission, hasRole, isSuperAdmin, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const panelRef = ref<HTMLElement | null>(null);
const queueMode = ref<'pending' | 'exceptions' | 'all'>('pending');
const statusFilter = ref('');
const loading = ref(false);
const batchLoading = ref(false);
const busyId = ref<number | null>(null);
const rows = ref<BusinessTransactionRecord[]>([]);
const page = ref(1);
const totalPages = ref(1);
const totalItems = ref(0);
const batchSummary = ref<AutoPostBatchResult | null>(null);

usePageMotion(panelRef, [rows, queueMode]);

const queueNominalTotal = computed(() => {
  let sum = 0n;
  for (const r of rows.value) {
    sum += parseMoneyToCents(r.amount);
  }
  return centsToDecimalString(sum);
});

const detailOpen = ref(false);
const detailLoading = ref(false);
const detailTx = ref<BusinessTransactionRecord | null>(null);

const rejectOpen = ref(false);
const rejectTarget = ref<BusinessTransactionRecord | null>(null);
const rejectReason = ref('');
const rejectError = ref<string | null>(null);
const rejectSubmitting = ref(false);

const reverseOpen = ref(false);
const reverseTarget = ref<BusinessTransactionRecord | null>(null);
const reverseReason = ref('');
const reverseDate = ref('');
const reverseError = ref<string | null>(null);
const reverseSubmitting = ref(false);

const canRunAutoPostBatch = computed(
  () =>
    hasPermission('journal.post') &&
    (isSuperAdmin.value || hasRole('ACCOUNTING_ADMIN') || hasRole('SEKRETARIS'))
);
const canReview = computed(() => hasPermission('journal.review'));
const canReverse = computed(() => hasPermission('journal.reverse'));
const hasApproveAndPostPerms = computed(
  () => hasPermission('journal.approve') && hasPermission('journal.post')
);

const queueOptions = [
  { value: 'pending', label: 'Antrean Pending Posting' },
  { value: 'exceptions', label: 'Exception & Ditolak' },
  { value: 'all', label: 'Semua Transaksi Bisnis' },
];

const columns: TableColumn[] = [
  { key: 'transaction_date', label: 'Tanggal' },
  { key: 'transaction_number', label: 'Nomor & Keterangan' },
  { key: 'counterparty', label: 'Rekening & Pihak Terkait' },
  { key: 'amount', label: 'Nominal', align: 'right', mono: true },
  { key: 'status', label: 'Status & Maker' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asTx(row: Record<string, unknown>): BusinessTransactionRecord {
  return row as unknown as BusinessTransactionRecord;
}

function getDraftCreatorId(tx: BusinessTransactionRecord): number | null {
  const drafts = tx.journal_entries ?? [];
  const draft = drafts.find((j) => j.status === 'draft') ?? drafts[0];
  return resolveJournalCreatorId(draft);
}

function getApproveGuard(tx: BusinessTransactionRecord): { allowed: boolean; reason: string | null } {
  if (!hasApproveAndPostPerms.value) {
    return {
      allowed: false,
      reason: 'Memerlukan izin journal.approve dan journal.post.',
    };
  }
  const creatorId = getDraftCreatorId(tx);
  return canApproveRecord('journal.approve', creatorId);
}

function getStatusTone(status: string): 'good' | 'warn' | 'bad' | 'info' | 'neutral' {
  switch (status) {
    case 'posted':
      return 'good';
    case 'approved':
      return 'info';
    case 'rejected':
      return 'bad';
    case 'reversed':
      return 'neutral';
    default:
      return 'warn';
  }
}

async function loadData(targetPage = page.value) {
  loading.value = true;
  try {
    page.value = targetPage;
    let res;
    if (queueMode.value === 'pending') {
      res = await fetchPendingPostingQueue({ page: targetPage, per_page: 20 });
    } else if (queueMode.value === 'exceptions') {
      res = await fetchPostingExceptionsQueue({ page: targetPage, per_page: 20 });
    } else {
      res = await fetchBusinessTransactions({
        page: targetPage,
        per_page: 20,
        status: statusFilter.value || undefined,
      });
    }
    rows.value = res.data ?? [];
    totalPages.value = res.last_page ?? 1;
    totalItems.value = res.total ?? 0;
  } catch (err) {
    notify.push(getErrMsg(err), 'bad');
  } finally {
    loading.value = false;
  }
}

function getErrMsg(err: unknown): string {
  return extractApiError(err).message;
}

watch(queueMode, () => {
  batchSummary.value = null;
  loadData(1);
});

async function handleAutoPostBatch() {
  batchLoading.value = true;
  try {
    const res = await executeAutoPostBatch(50);
    batchSummary.value = res.data ?? null;
    notify.push(res.message || 'Eksekusi batch auto-post selesai.', 'good');
    await loadData(1);
    emit('posted');
  } catch (err) {
    notify.push(getErrMsg(err), 'bad');
  } finally {
    batchLoading.value = false;
  }
}

async function handleApproveAndPost(tx: BusinessTransactionRecord) {
  const guard = getApproveGuard(tx);
  if (!guard.allowed) {
    notify.push(guard.reason ?? 'Aksi diblokir oleh aturan Maker-Checker.', 'bad');
    return;
  }

  busyId.value = tx.id;
  try {
    const res = await approveAndPostBusinessTransaction(tx.id);
    if (res.is_duplicate) {
      notify.push(res.message, 'info');
    } else {
      notify.push(res.message, 'good');
    }
    await loadData(page.value);
    emit('posted');
  } catch (err) {
    notify.push(getErrMsg(err), 'bad');
  } finally {
    busyId.value = null;
  }
}

async function openDetail(tx: BusinessTransactionRecord) {
  detailOpen.value = true;
  detailLoading.value = true;
  detailTx.value = tx;
  try {
    detailTx.value = await fetchBusinessTransactionDetail(tx.id);
  } catch (err) {
    notify.push(getErrMsg(err), 'bad');
  } finally {
    detailLoading.value = false;
  }
}

function openRejectModal(tx: BusinessTransactionRecord) {
  rejectTarget.value = tx;
  rejectReason.value = '';
  rejectError.value = null;
  rejectOpen.value = true;
}

async function submitReject() {
  if (!rejectTarget.value) return;
  const trimmed = rejectReason.value.trim();
  if (trimmed.length === 0) {
    rejectError.value = 'Alasan penolakan wajib diisi.';
    return;
  }
  rejectSubmitting.value = true;
  rejectError.value = null;
  try {
    const res = await rejectBusinessTransaction(rejectTarget.value.id, trimmed);
    notify.push(res.message, 'good');
    rejectOpen.value = false;
    await loadData(page.value);
  } catch (err) {
    rejectError.value = getErrMsg(err);
  } finally {
    rejectSubmitting.value = false;
  }
}

function openReverseModal(tx: BusinessTransactionRecord) {
  reverseTarget.value = tx;
  reverseReason.value = '';
  reverseDate.value = '';
  reverseError.value = null;
  reverseOpen.value = true;
}

async function submitReverse() {
  if (!reverseTarget.value) return;
  const trimmed = reverseReason.value.trim();
  if (trimmed.length < 5) {
    reverseError.value = 'Alasan pembalikan (reversal) minimal 5 karakter.';
    return;
  }
  reverseSubmitting.value = true;
  reverseError.value = null;
  try {
    const res = await reverseBusinessTransaction(reverseTarget.value.id, {
      reason: trimmed,
      reversal_date: reverseDate.value || null,
    });
    notify.push(res.message, 'good');
    reverseOpen.value = false;
    await loadData(page.value);
    emit('posted');
  } catch (err) {
    reverseError.value = getErrMsg(err);
  } finally {
    reverseSubmitting.value = false;
  }
}

onMounted(() => {
  loadData(1);
});
</script>

<template>
  <div ref="panelRef" class="space-y-4">
    <div v-if="rows.length > 0" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
      <div
        data-animate="tile"
        class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
      >
        <p class="text-xs text-[var(--muted)]">Jumlah Transaksi Antrean</p>
        <p class="font-mono-num text-base font-bold text-[var(--ink)] mt-1">
          <AnimatedMoney :value="totalItems || rows.length" mode="integer" />
        </p>
      </div>
      <div
        data-animate="tile"
        class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
      >
        <p class="text-xs text-[var(--muted)]">Total Nominal Antrean (Halaman Ini)</p>
        <p class="font-mono-num text-base font-bold text-[var(--accent-text)] mt-1">
          <AnimatedMoney :value="queueNominalTotal" />
        </p>
      </div>
    </div>

    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <SegmentedControl
          v-model="queueMode"
          aria-label="Filter tampilan transaksi bisnis"
          :options="queueOptions"
        />

        <div class="flex flex-wrap items-center gap-2">
          <select
            v-if="queueMode === 'all'"
            v-model="statusFilter"
            aria-label="Filter status transaksi bisnis"
            class="maarif-input !w-auto min-w-[160px]"
            @change="loadData(1)"
          >
            <option value="">Semua Status</option>
            <option value="draft">Draft</option>
            <option value="approved">Disetujui</option>
            <option value="posted">Posted</option>
            <option value="rejected">Ditolak</option>
            <option value="reversed">Dibalik</option>
          </select>

          <AppButton
            v-if="canRunAutoPostBatch && queueMode === 'pending'"
            variant="gold"
            size="sm"
            :loading="batchLoading"
            @click="handleAutoPostBatch"
          >
            <Play :size="15" />
            Jalankan Batch Auto-Post
          </AppButton>

          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData(page)">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <div
        v-if="batchSummary"
        role="status"
        aria-live="polite"
        class="mt-4 rounded-xl border border-[var(--accent)]/25 bg-[var(--accent-soft)] p-3.5 text-xs text-[var(--ink)] flex flex-wrap items-center justify-between gap-3"
      >
        <div class="flex items-center gap-2 font-semibold">
          <CheckCircle2 :size="16" class="text-[var(--good)] shrink-0" />
          <span>Hasil Eksekusi Batch Auto-Post</span>
        </div>
        <div class="flex flex-wrap items-center gap-3 font-mono-num">
          <span>Diproses: {{ batchSummary.processed_count ?? 0 }}</span>
          <span class="text-[var(--good)] font-semibold">
            Diposting: {{ batchSummary.posted_count ?? 0 }}
          </span>
          <span>Dilewati: {{ batchSummary.skipped_count ?? 0 }}</span>
          <span class="text-[var(--bad)]">
            Exception: {{ batchSummary.exception_count ?? 0 }}
          </span>
        </div>
      </div>

      <div class="mt-4">
        <DataTable
          :columns="columns"
          :rows="rows as unknown as Record<string, unknown>[]"
          label="Daftar antrean approval dan posting transaksi bisnis"
          :empty-text="
            loading
              ? 'Memuat antrean transaksi...'
              : 'Tidak ada transaksi bisnis pada antrean ini.'
          "
        >
          <template #cell-transaction_date="{ row }">
            <span class="whitespace-nowrap font-medium">
              {{ formatDateId(asTx(row).transaction_date) }}
            </span>
          </template>

          <template #cell-transaction_number="{ row }">
            <div class="space-y-1">
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-mono-num text-xs font-semibold text-[var(--ink)]">
                  {{ asTx(row).transaction_number }}
                </span>
                <StatusPill plain :tone="asTx(row).direction === 'IN' ? 'good' : 'info'">
                  {{ asTx(row).transaction_type }}
                </StatusPill>
              </div>
              <p class="text-xs text-[var(--ink-2)] max-w-md">
                {{ asTx(row).description }}
              </p>
              <p
                v-if="asTx(row).posting_error?.message"
                class="text-xs text-[var(--bad)] flex items-center gap-1 font-medium"
              >
                <AlertTriangle :size="13" class="shrink-0" />
                {{ asTx(row).posting_error?.message }}
              </p>
            </div>
          </template>

          <template #cell-counterparty="{ row }">
            <div class="space-y-0.5 text-xs">
              <p class="font-medium text-[var(--ink)]">
                {{ asTx(row).counterparty?.name ?? 'Belum ada pihak terkait' }}
              </p>
              <p class="text-[var(--muted)]">
                {{
                  asTx(row).target_account
                    ? `${asTx(row).target_account?.code} ${asTx(row).target_account?.name}`
                    : 'Akun COA belum dipetakan'
                }}
              </p>
            </div>
          </template>

          <template #cell-amount="{ row }">
            <span
              :class="[
                'font-mono-num font-semibold',
                asTx(row).direction === 'IN'
                  ? 'text-[var(--credit-text)]'
                  : 'text-[var(--debit-text)]',
              ]"
            >
              {{ formatRupiah(asTx(row).amount) }}
            </span>
          </template>

          <template #cell-status="{ row }">
            <div class="space-y-1">
              <StatusPill :tone="getStatusTone(asTx(row).status)">
                {{ asTx(row).status }}
              </StatusPill>
              <p
                v-if="queueMode === 'pending' && !getApproveGuard(asTx(row)).allowed && getDraftCreatorId(asTx(row)) !== null"
                class="text-xs text-[var(--warn)] flex items-center gap-1 max-w-[220px]"
              >
                <ShieldAlert :size="13" class="shrink-0" />
                <span>{{ getApproveGuard(asTx(row)).reason }}</span>
              </p>
            </div>
          </template>

          <template #cell-actions="{ row }">
            <div class="flex flex-wrap items-center justify-end gap-1.5">
              <AppButton variant="ghost" size="sm" @click="openDetail(asTx(row))">
                <Eye :size="14" />
                Detail
              </AppButton>

              <AppButton
                v-if="
                  hasApproveAndPostPerms &&
                  (asTx(row).status === 'draft' || asTx(row).status === 'approved') &&
                  !asTx(row).posted_journal_entry_id
                "
                variant="primary"
                size="sm"
                :loading="busyId === asTx(row).id"
                :disabled="!getApproveGuard(asTx(row)).allowed"
                :title="getApproveGuard(asTx(row)).reason ?? 'Setujui dan posting ke buku besar'"
                @click="handleApproveAndPost(asTx(row))"
              >
                <CheckCircle2 :size="14" />
                Setujui &amp; Posting
              </AppButton>

              <AppButton
                v-if="
                  canReview &&
                  (asTx(row).status === 'draft' || asTx(row).status === 'approved') &&
                  !asTx(row).posted_journal_entry_id
                "
                variant="danger"
                size="sm"
                @click="openRejectModal(asTx(row))"
              >
                <XCircle :size="14" />
                Tolak
              </AppButton>

              <AppButton
                v-if="canReverse && asTx(row).status === 'posted'"
                variant="secondary"
                size="sm"
                @click="openReverseModal(asTx(row))"
              >
                <RotateCcw :size="14" />
                Balik
              </AppButton>
            </div>
          </template>
        </DataTable>
      </div>

      <div
        v-if="totalPages > 1"
        class="mt-4 flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--muted)]"
      >
        <span>Halaman {{ page }} dari {{ totalPages }} ({{ totalItems }} transaksi)</span>
        <div class="flex items-center gap-2">
          <AppButton variant="secondary" size="sm" :disabled="page <= 1" @click="loadData(page - 1)">
            Sebelumnya
          </AppButton>
          <AppButton
            variant="secondary"
            size="sm"
            :disabled="page >= totalPages"
            @click="loadData(page + 1)"
          >
            Berikutnya
          </AppButton>
        </div>
      </div>
    </AppCard>

    <AppDrawer
      :open="detailOpen"
      :title="detailTx ? `Detail ${detailTx.transaction_number}` : 'Detail Transaksi Bisnis'"
      subtitle="Rincian sumber mutasi, status klasifikasi, dan draft jurnal terkait"
      @close="detailOpen = false"
    >
      <div v-if="detailLoading" class="py-8 text-center text-sm text-[var(--muted)]">
        Memuat detail transaksi...
      </div>
      <div v-else-if="detailTx" class="space-y-4 text-sm">
        <div class="rounded-xl bg-[var(--card-2)] p-4 space-y-2 border border-[var(--line)]">
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs text-[var(--muted)]">Status Workflow</span>
            <StatusPill :tone="getStatusTone(detailTx.status)">{{ detailTx.status }}</StatusPill>
          </div>
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs text-[var(--muted)]">Tanggal</span>
            <span class="font-medium">{{ formatDateId(detailTx.transaction_date) }}</span>
          </div>
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs text-[var(--muted)]">Jenis Transaksi</span>
            <span class="font-medium">{{ detailTx.transaction_type }}</span>
          </div>
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs text-[var(--muted)]">Nominal</span>
            <span class="font-mono-num font-bold text-[var(--ink)]">
              {{ formatRupiah(detailTx.amount) }}
            </span>
          </div>
          <div class="pt-2 border-t border-[var(--line)]">
            <p class="text-xs text-[var(--muted)]">Uraian</p>
            <p class="mt-1 text-[var(--ink)]">{{ detailTx.description }}</p>
          </div>
        </div>

        <div
          v-if="detailTx.posting_error"
          role="alert"
          class="rounded-xl border border-[var(--bad)]/30 bg-[var(--bad-soft)] p-3.5 text-xs text-[var(--bad)]"
        >
          <p class="font-semibold">Error Posting: {{ detailTx.posting_error.error_code ?? 'ERROR' }}</p>
          <p class="mt-1">{{ detailTx.posting_error.message ?? JSON.stringify(detailTx.posting_error) }}</p>
        </div>

        <div v-if="(detailTx.journal_entries?.length ?? 0) > 0" class="space-y-2">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
            Jurnal Terkait
          </h3>
          <div
            v-for="je in detailTx.journal_entries"
            :key="je.id"
            class="rounded-xl border border-[var(--line)] p-3 space-y-1 bg-[var(--card)]"
          >
            <div class="flex items-center justify-between">
              <span class="font-mono-num font-semibold text-xs">{{ je.entry_number }}</span>
              <StatusPill :tone="getStatusTone(je.status)">{{ je.status }}</StatusPill>
            </div>
            <p class="text-xs text-[var(--ink-2)]">{{ je.description }}</p>
          </div>
        </div>
      </div>

      <template #footer="{ close }">
        <AppButton variant="secondary" @click="close()">Tutup</AppButton>
      </template>
    </AppDrawer>

    <AppModal
      :open="rejectOpen"
      title="Tolak Draft Transaksi"
      :subtitle="
        rejectTarget
          ? `Kembalikan ${rejectTarget.transaction_number} ke antrean review klasifikasi`
          : undefined
      "
      @close="rejectOpen = false"
    >
      <div class="space-y-4">
        <AppField
          v-slot="{ id, describedBy, invalid }"
          label="Alasan Penolakan"
          required
          :error="rejectError ?? undefined"
          hint="Jelaskan ketidaksesuaian akun, counterparty, atau nominal agar operator dapat memperbaiki."
        >
          <textarea
            :id="id"
            v-model="rejectReason"
            rows="3"
            class="maarif-input"
            :aria-invalid="invalid"
            :aria-describedby="describedBy"
            placeholder="Contoh: Salah alokasi akun pendapatan, mohon klasifikasi ulang..."
          />
        </AppField>
      </div>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="danger" :loading="rejectSubmitting" @click="submitReject">
          Konfirmasi Tolak
        </AppButton>
      </template>
    </AppModal>

    <AppModal
      :open="reverseOpen"
      title="Balik Transaksi Posted (Reversal)"
      :subtitle="
        reverseTarget
          ? `Membuat jurnal pembalik otomatis untuk ${reverseTarget.transaction_number}`
          : undefined
      "
      @close="reverseOpen = false"
    >
      <div class="space-y-4">
        <AppField
          v-slot="{ id, describedBy, invalid }"
          label="Alasan Pembalikan"
          required
          :error="reverseError ?? undefined"
          hint="Minimal 5 karakter. Jurnal asal tetap bersifat immutable dan tercatat pada audit trail."
        >
          <textarea
            :id="id"
            v-model="reverseReason"
            rows="3"
            class="maarif-input"
            :aria-invalid="invalid"
            :aria-describedby="describedBy"
            placeholder="Contoh: Kesalahan pencatatan periode atau nominal transaksi..."
          />
        </AppField>

        <AppField
          v-slot="{ id }"
          label="Tanggal Reversal (Opsional)"
          hint="Kosongkan untuk memakai tanggal hari ini (harus berada di periode akuntansi terbuka)."
        >
          <input :id="id" v-model="reverseDate" type="date" class="maarif-input" />
        </AppField>
      </div>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="danger" :loading="reverseSubmitting" @click="submitReverse">
          Proses Reversal
        </AppButton>
      </template>
    </AppModal>
  </div>
</template>
