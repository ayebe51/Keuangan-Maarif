<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { CheckCircle2, RefreshCw, RotateCcw, Send } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AnimatedMoney from '@/components/ui/AnimatedMoney.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePageMotion } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  applyCreditBalance,
  approveCreditBalance,
  fetchCreditBalances,
  fetchReceivableAging,
  fetchReceivableReconciliation,
  fetchReceivables,
  reverseCreditBalance,
} from '@/services/receivablesApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type {
  AgingCounterpartyRow,
  AgingReportResponse,
  CreditBalanceRecord,
  ReceivableReconciliationReport,
  ReceivableRecord,
} from '@/types/receivables';

const { formatRupiah, parseMoneyToCents } = useMoney();
const { hasAnyPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const panelRef = ref<HTMLElement | null>(null);
const loading = ref(false);
const asOfDate = ref(new Date().toISOString().slice(0, 10));
const creditBalances = ref<CreditBalanceRecord[]>([]);
const aging = ref<AgingReportResponse | null>(null);
const reconciliation = ref<ReceivableReconciliationReport | null>(null);

usePageMotion(panelRef, [aging, creditBalances]);

function agingRatio(part: string | undefined, total: string | undefined): number {
  const t = parseMoneyToCents(total ?? '0.00');
  if (t <= 0n) return 0;
  const p = parseMoneyToCents(part ?? '0.00');
  if (p <= 0n) return 0;
  return Math.max(0.05, Math.min(1, Number((p * 100n) / t) / 100));
}
const openInvoices = ref<ReceivableRecord[]>([]);

const applyModalOpen = ref(false);
const applyTarget = ref<CreditBalanceRecord | null>(null);
const applyInvoiceId = ref<number | null>(null);
const applyAmount = ref('0.00');
const applyNotes = ref('');
const applyError = ref<string | null>(null);
const applySubmitting = ref(false);

const canApproveCredit = computed(() =>
  hasAnyPermission(['journal.approve', 'journal.post'])
);
const canReverseCredit = computed(() =>
  hasAnyPermission(['journal.reverse', 'journal.approve'])
);

const isReceivableGlBalanced = computed(() => {
  const rec = reconciliation.value;
  if (!rec) return false;
  return rec.is_reconciled === true || rec.reconciliation_status === 'BALANCED';
});

const creditColumns: TableColumn[] = [
  { key: 'counterparty', label: 'Lembaga / Madrasah' },
  { key: 'credit_type', label: 'Jenis Kredit' },
  { key: 'original_amount', label: 'Nilai Awal', align: 'right', mono: true },
  { key: 'available_amount', label: 'Sisa Tersedia', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const agingColumns: TableColumn[] = [
  { key: 'counterparty_name', label: 'Lembaga / Madrasah' },
  { key: 'current', label: 'Belum Jatuh Tempo', align: 'right', mono: true },
  { key: 'days_1_30', label: '1-30 Hari', align: 'right', mono: true },
  { key: 'days_31_60', label: '31-60 Hari', align: 'right', mono: true },
  { key: 'days_61_90', label: '61-90 Hari', align: 'right', mono: true },
  { key: 'days_over_90', label: '>90 Hari', align: 'right', mono: true },
  { key: 'total_outstanding', label: 'Total Piutang', align: 'right', mono: true },
];

function asCredit(row: Record<string, unknown>): CreditBalanceRecord {
  return row as unknown as CreditBalanceRecord;
}

function asAging(row: Record<string, unknown>): AgingCounterpartyRow {
  return row as unknown as AgingCounterpartyRow;
}

async function loadData() {
  loading.value = true;
  try {
    const [cbRes, agRes, invRes] = await Promise.all([
      fetchCreditBalances({ page: 1 }),
      fetchReceivableAging(asOfDate.value || undefined),
      fetchReceivables({ status: 'issued' }),
    ]);
    creditBalances.value = cbRes.data ?? [];
    aging.value = agRes;
    openInvoices.value = invRes.data ?? [];

    try {
      reconciliation.value = await fetchReceivableReconciliation();
    } catch {
      reconciliation.value = null;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function handleApproveCredit(cb: CreditBalanceRecord) {
  try {
    const res = await approveCreditBalance(cb.id);
    notify.push(res.message, 'good');
    await loadData();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  }
}

async function handleReverseCredit(cb: CreditBalanceRecord) {
  try {
    const res = await reverseCreditBalance(cb.id, 'Pembalikan saldo kredit titipan kas');
    notify.push(res.message, 'good');
    await loadData();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  }
}

function openApplyModal(cb: CreditBalanceRecord) {
  applyTarget.value = cb;
  applyInvoiceId.value = null;
  applyAmount.value = cb.available_amount ?? cb.remaining_amount ?? cb.original_amount;
  applyNotes.value = '';
  applyError.value = null;
  applyModalOpen.value = true;
}

async function submitApply() {
  if (!applyTarget.value || !applyInvoiceId.value) {
    applyError.value = 'Pilih tagihan piutang yang akan dilunasi dengan saldo kredit.';
    return;
  }
  applySubmitting.value = true;
  applyError.value = null;
  try {
    const res = await applyCreditBalance({
      credit_balance_id: applyTarget.value.id,
      invoice_id: applyInvoiceId.value,
      amount: applyAmount.value,
      notes: applyNotes.value.trim() || null,
    });
    notify.push(res.message, 'good');
    applyModalOpen.value = false;
    await loadData();
  } catch (err) {
    applyError.value = extractApiError(err).message;
  } finally {
    applySubmitting.value = false;
  }
}

onMounted(() => {
  loadData();
});
</script>

<template>
  <div ref="panelRef" class="space-y-5">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">
            Aging Schedule Piutang Madrasah &amp; Tie-Out GL (1210)
          </h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Rekonstruksi historis sisa piutang dari subledger immutable per tanggal posisi.
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <input
            v-model="asOfDate"
            type="date"
            aria-label="Tanggal posisi aging piutang"
            class="maarif-input !w-auto"
          />
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Hitung Aging
          </AppButton>
        </div>
      </div>

      <div
        v-if="reconciliation"
        role="status"
        class="mb-4 rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 flex flex-wrap items-center justify-between gap-3 text-xs"
      >
        <span class="font-semibold text-[var(--ink)]">
          Status Rekonsiliasi Subledger Piutang vs Akun Kontrol GL 1210
        </span>
        <StatusPill :tone="isReceivableGlBalanced ? 'good' : 'bad'">
          {{ isReceivableGlBalanced ? 'Tie-Out 100% Seimbang (1210)' : 'Terdapat Selisih GL 1210' }}
        </StatusPill>
      </div>

      <div v-if="aging?.summary" class="grid grid-cols-2 md:grid-cols-6 gap-3 mb-4">
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">Current</p>
          <p class="font-mono-num text-sm font-bold text-[var(--good)] mt-1">
            <AnimatedMoney :value="aging.summary.current" />
          </p>
          <span class="meter mt-2" aria-hidden="true">
            <i :data-ratio="agingRatio(aging.summary.current, aging.summary.total_outstanding)" />
          </span>
        </div>
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">1-30 Hari</p>
          <p class="font-mono-num text-sm font-bold text-[var(--ink)] mt-1">
            <AnimatedMoney :value="aging.summary.days_1_30" />
          </p>
          <span class="meter mt-2" aria-hidden="true">
            <i :data-ratio="agingRatio(aging.summary.days_1_30, aging.summary.total_outstanding)" />
          </span>
        </div>
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">31-60 Hari</p>
          <p class="font-mono-num text-sm font-bold text-[var(--warn)] mt-1">
            <AnimatedMoney :value="aging.summary.days_31_60" />
          </p>
          <span class="meter is-warn mt-2" aria-hidden="true">
            <i :data-ratio="agingRatio(aging.summary.days_31_60, aging.summary.total_outstanding)" />
          </span>
        </div>
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">61-90 Hari</p>
          <p class="font-mono-num text-sm font-bold text-[var(--warn)] mt-1">
            <AnimatedMoney :value="aging.summary.days_61_90" />
          </p>
          <span class="meter is-warn mt-2" aria-hidden="true">
            <i :data-ratio="agingRatio(aging.summary.days_61_90, aging.summary.total_outstanding)" />
          </span>
        </div>
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">&gt;90 Hari</p>
          <p class="font-mono-num text-sm font-bold text-[var(--bad)] mt-1">
            <AnimatedMoney :value="aging.summary.days_over_90" />
          </p>
          <span class="meter is-bad mt-2" aria-hidden="true">
            <i :data-ratio="agingRatio(aging.summary.days_over_90, aging.summary.total_outstanding)" />
          </span>
        </div>
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3 transition-[transform] duration-200 ease-[var(--ease)] hover:-translate-y-0.5"
        >
          <p class="text-xs text-[var(--accent)] font-semibold">Total Piutang</p>
          <p class="font-mono-num text-sm font-bold text-[var(--ink)] mt-1">
            <AnimatedMoney :value="aging.summary.total_outstanding" />
          </p>
          <span class="meter mt-2" aria-hidden="true">
            <i data-ratio="1" />
          </span>
        </div>
      </div>

      <DataTable
        :columns="agingColumns"
        :rows="(aging?.by_counterparty ?? []) as unknown as Record<string, unknown>[]"
        label="Tabel aging piutang per madrasah"
        empty-text="Belum ada sisa piutang terbuka pada tanggal ini."
      >
        <template #cell-current="{ row }">{{ formatRupiah(asAging(row).current) }}</template>
        <template #cell-days_1_30="{ row }">{{ formatRupiah(asAging(row).days_1_30) }}</template>
        <template #cell-days_31_60="{ row }">{{ formatRupiah(asAging(row).days_31_60) }}</template>
        <template #cell-days_61_90="{ row }">{{ formatRupiah(asAging(row).days_61_90) }}</template>
        <template #cell-days_over_90="{ row }">
          <span class="text-[var(--bad)] font-semibold">{{ formatRupiah(asAging(row).days_over_90) }}</span>
        </template>
        <template #cell-total_outstanding="{ row }">
          <span class="font-bold">{{ formatRupiah(asAging(row).total_outstanding) }}</span>
        </template>
      </DataTable>
    </AppCard>

    <AppCard>
      <h2 class="text-base font-semibold text-[var(--ink)] mb-1">
        Saldo Kredit Lembaga &amp; Titipan Kas (Akun 2200)
      </h2>
      <p class="text-xs text-[var(--muted)] mb-4">
        Kelebihan pembayaran atau titipan kas yang menunggu persetujuan Checker sebelum diaplikasikan ke tagihan (Dr 2200 / Cr 1210).
      </p>

      <DataTable
        :columns="creditColumns"
        :rows="creditBalances as unknown as Record<string, unknown>[]"
        label="Daftar saldo kredit madrasah"
        empty-text="Belum ada saldo kredit atau titipan kas."
      >
        <template #cell-counterparty="{ row }">
          <span class="font-medium">{{ asCredit(row).counterparty?.name ?? `Madrasah #${asCredit(row).counterparty_id}` }}</span>
        </template>
        <template #cell-original_amount="{ row }">{{ formatRupiah(asCredit(row).original_amount) }}</template>
        <template #cell-available_amount="{ row }">
          <span class="font-semibold text-[var(--credit-text)]">
            {{ formatRupiah(asCredit(row).available_amount ?? asCredit(row).remaining_amount ?? asCredit(row).original_amount) }}
          </span>
        </template>
        <template #cell-status="{ row }">
          <StatusPill :tone="asCredit(row).status === 'approved' || asCredit(row).status === 'available' ? 'good' : 'warn'">
            {{ asCredit(row).status }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <div class="flex justify-end gap-1.5">
            <AppButton
              v-if="canApproveCredit && asCredit(row).status === 'pending_approval'"
              variant="primary"
              size="sm"
              :disabled="!canApproveRecord('journal.approve', asCredit(row).created_by).allowed"
              @click="handleApproveCredit(asCredit(row))"
            >
              <CheckCircle2 :size="14" />
              Setujui
            </AppButton>
            <AppButton
              v-if="canApproveCredit && (asCredit(row).status === 'available' || asCredit(row).status === 'approved')"
              variant="secondary"
              size="sm"
              @click="openApplyModal(asCredit(row))"
            >
              <Send :size="14" />
              Aplikasikan
            </AppButton>
            <AppButton
              v-if="canReverseCredit && asCredit(row).status !== 'reversed'"
              variant="ghost"
              size="sm"
              @click="handleReverseCredit(asCredit(row))"
            >
              <RotateCcw :size="14" />
              Reverse
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppModal :open="applyModalOpen" title="Aplikasikan Saldo Kredit ke Tagihan" @close="applyModalOpen = false">
      <div class="space-y-3.5">
        <div v-if="applyError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ applyError }}
        </div>
        <AppField v-slot="{ id }" label="Tagihan Piutang Tujuan" required>
          <select :id="id" v-model="applyInvoiceId" class="maarif-input">
            <option :value="null">-- Pilih Tagihan --</option>
            <option v-for="inv in openInvoices" :key="inv.id" :value="inv.id">
              {{ inv.receivable_number }} (Sisa {{ formatRupiah(inv.outstanding_amount) }})
            </option>
          </select>
        </AppField>
        <AppField v-slot="{ id }" label="Nominal Aplikasi (Rp)" required>
          <input :id="id" v-model="applyAmount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
        </AppField>
        <AppField v-slot="{ id }" label="Catatan">
          <input :id="id" v-model="applyNotes" type="text" class="maarif-input" />
        </AppField>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="applySubmitting" @click="submitApply">
          Terapkan Saldo Kredit
        </AppButton>
      </template>
    </AppModal>
  </div>
</template>
