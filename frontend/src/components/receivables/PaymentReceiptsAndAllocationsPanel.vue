<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { ArrowRightLeft, Link2, Plus, RefreshCw, RotateCcw, Sparkles } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import { fetchBankAccounts, fetchCounterparties } from '@/services/masterDataApi';
import {
  allocatePayment,
  autoMatchAllocations,
  createPaymentReceipt,
  fetchOpenReceivables,
  fetchPaymentAllocations,
  fetchPaymentReceipts,
  fetchUnlinkedBankTransactionsIn,
  linkReceiptBankTransaction,
  resolveReceiptCandidates,
  resolveUnappliedPaymentReceipt,
  reversePaymentAllocation,
} from '@/services/receivablesApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { BankAccountRecord, CounterpartyRecord } from '@/types/accounting';
import type {
  PaymentAllocationRecord,
  PaymentReceiptRecord,
  ReceivableRecord,
} from '@/types/receivables';
import type { BankTransactionRecord } from '@/types/transactions';
import { formatDateId } from '@/utils/date';

const emit = defineEmits<{
  changed: [];
}>();

const { formatRupiah, parseMoneyToCents } = useMoney();
const { hasAnyPermission } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const autoMatching = ref(false);
const receipts = ref<PaymentReceiptRecord[]>([]);
const allocations = ref<PaymentAllocationRecord[]>([]);
const bankAccounts = ref<BankAccountRecord[]>([]);
const counterparties = ref<CounterpartyRecord[]>([]);
const eligibleInvoices = ref<ReceivableRecord[]>([]);
const unlinkedBankTxs = ref<BankTransactionRecord[]>([]);

const receiptModalOpen = ref(false);
const receiptSubmitting = ref(false);
const receiptError = ref<string | null>(null);
const receiptForm = reactive({
  payment_method: 'bank_transfer' as 'bank_transfer' | 'cash',
  record_unverified_claim: false,
  bank_transaction_id: null as number | null,
  bank_account_id: null as number | null,
  receipt_date: new Date().toISOString().slice(0, 10),
  amount: '0.00',
  counterparty_id: null as number | null,
  reference_number: '',
  payer_name: '',
  description: '',
});

const linkModalOpen = ref(false);
const linkTargetReceipt = ref<PaymentReceiptRecord | null>(null);
const linkBankTxId = ref<number | null>(null);
const linkSubmitting = ref(false);
const linkError = ref<string | null>(null);

const allocModalOpen = ref(false);
const allocTargetReceipt = ref<PaymentReceiptRecord | null>(null);
const allocMode = ref<'exact' | 'partial' | 'overpayment' | 'park_credit'>('exact');
const allocInvoiceId = ref<number | null>(null);
const allocCounterpartyId = ref<number | null>(null);
const allocAmount = ref('0.00');
const allocNotes = ref('');
const allocCandidates = ref<ReceivableRecord[]>([]);
const allocSubmitting = ref(false);
const allocError = ref<string | null>(null);

// Mandatory ConfirmDialog for reversal (minimum 10 characters reason)
const reverseDialogOpen = ref(false);
const reverseTarget = ref<PaymentAllocationRecord | null>(null);
const reverseReason = ref('');
const reverseError = ref<string | null>(null);
const reverseSubmitting = ref(false);

const canAllocate = computed(() =>
  hasAnyPermission(['receivable.allocate', 'receivable.create', 'journal.approve', 'journal.post'])
);
const canReverse = computed(() => hasAnyPermission(['journal.reverse', 'journal.approve']));

const cashAccounts = computed(() => bankAccounts.value.filter((b) => b.type === 'cash' && b.is_active !== false));
const nonCashBankAccounts = computed(() => bankAccounts.value.filter((b) => b.type !== 'cash' && b.is_active !== false));

const filteredAllocInvoices = computed(() => {
  const cpId = allocTargetReceipt.value?.counterparty_id;
  if (!cpId) return allocCandidates.value;
  return allocCandidates.value.filter((inv) => inv.counterparty_id === cpId);
});

const receiptColumns: TableColumn[] = [
  { key: 'receipt_date', label: 'Tanggal' },
  { key: 'receipt_number', label: 'Nomor & Pembayar' },
  { key: 'payment_method', label: 'Sumber & Referensi' },
  { key: 'amount', label: 'Total Terima', align: 'right', mono: true },
  { key: 'unallocated_amount', label: 'Belum Dialokasi', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const allocColumns: TableColumn[] = [
  { key: 'allocation_date', label: 'Tanggal Alokasi' },
  { key: 'receivable', label: 'Nomor Tagihan & Bukti' },
  { key: 'amount', label: 'Nominal Alokasi', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asReceipt(row: Record<string, unknown>): PaymentReceiptRecord {
  return row as unknown as PaymentReceiptRecord;
}

function asAlloc(row: Record<string, unknown>): PaymentAllocationRecord {
  return row as unknown as PaymentAllocationRecord;
}

function isUnverifiedTransfer(receipt: PaymentReceiptRecord): boolean {
  return receipt.payment_method !== 'cash' && !receipt.bank_transaction_id;
}

function canReceiptBeAllocated(receipt: PaymentReceiptRecord): boolean {
  if (receipt.status === 'allocated' || receipt.status === 'rejected') return false;
  if (isUnverifiedTransfer(receipt)) return false;
  return parseMoneyToCents(receipt.unallocated_amount) > 0n;
}

function receiptStatusLabel(receipt: PaymentReceiptRecord): { label: string; tone: 'good' | 'warn' | 'bad' | 'neutral' } {
  if (isUnverifiedTransfer(receipt)) {
    return { label: 'Menunggu Verifikasi Mutasi', tone: 'warn' };
  }
  switch (receipt.status) {
    case 'allocated':
      return { label: 'Teralokasi Penuh', tone: 'good' };
    case 'partially_allocated':
      return { label: 'Dialokasikan Sebagian', tone: 'warn' };
    case 'identified':
      return { label: 'Terverifikasi (Siap Alokasi)', tone: 'good' };
    case 'received':
      return { label: 'Belum Dialokasikan', tone: 'warn' };
    case 'requires_review':
      return { label: 'Perlu Pemeriksaan', tone: 'warn' };
    case 'rejected':
      return { label: 'Ditolak', tone: 'bad' };
    default:
      return { label: receipt.status, tone: 'neutral' };
  }
}

watch(
  () => receiptForm.payment_method,
  (method) => {
    receiptForm.bank_transaction_id = null;
    if (method === 'cash') {
      receiptForm.record_unverified_claim = false;
      receiptForm.bank_account_id = cashAccounts.value[0]?.id ?? null;
    } else {
      receiptForm.bank_account_id = nonCashBankAccounts.value[0]?.id ?? bankAccounts.value[0]?.id ?? null;
    }
  }
);

watch(
  () => receiptForm.bank_transaction_id,
  (txId) => {
    if (!txId) return;
    const tx = unlinkedBankTxs.value.find((t) => t.id === txId);
    if (tx) {
      receiptForm.bank_account_id = tx.bank_account_id;
      receiptForm.receipt_date = tx.transaction_date;
      receiptForm.amount = tx.amount;
      receiptForm.reference_number = tx.reference_number ?? '';
      receiptForm.payer_name = tx.raw_counterparty_name ?? receiptForm.payer_name;
      if (tx.counterparty_id && !receiptForm.counterparty_id) {
        receiptForm.counterparty_id = tx.counterparty_id;
      }
    }
  }
);

async function loadData() {
  loading.value = true;
  try {
    const [recRes, allocRes, bankList, cpList, openInvs, unlinkedTxs] = await Promise.all([
      fetchPaymentReceipts({ page: 1 }),
      fetchPaymentAllocations({ page: 1 }),
      bankAccounts.value.length > 0 ? Promise.resolve(bankAccounts.value) : fetchBankAccounts(),
      counterparties.value.length > 0 ? Promise.resolve(counterparties.value) : fetchCounterparties({ role: 'school' }),
      fetchOpenReceivables(),
      fetchUnlinkedBankTransactionsIn().catch(() => [] as BankTransactionRecord[]),
    ]);
    receipts.value = recRes.data ?? [];
    allocations.value = allocRes.data ?? [];
    bankAccounts.value = bankList;
    counterparties.value = cpList;
    eligibleInvoices.value = openInvs;
    unlinkedBankTxs.value = unlinkedTxs;
    if (!receiptForm.bank_account_id && bankList.length > 0) {
      receiptForm.bank_account_id = nonCashBankAccounts.value[0]?.id ?? bankList[0].id;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

function openReceiptModal() {
  receiptError.value = null;
  receiptForm.payment_method = 'bank_transfer';
  receiptForm.record_unverified_claim = false;
  receiptForm.bank_transaction_id = null;
  receiptForm.bank_account_id = nonCashBankAccounts.value[0]?.id ?? bankAccounts.value[0]?.id ?? null;
  receiptForm.receipt_date = new Date().toISOString().slice(0, 10);
  receiptForm.amount = '0.00';
  receiptForm.counterparty_id = null;
  receiptForm.reference_number = '';
  receiptForm.payer_name = '';
  receiptForm.description = '';
  receiptModalOpen.value = true;
}

async function submitReceipt() {
  receiptError.value = null;
  if (receiptForm.payment_method === 'bank_transfer' && !receiptForm.record_unverified_claim) {
    if (!receiptForm.bank_transaction_id) {
      receiptError.value =
        'Pilih mutasi bank Cash-In terverifikasi, atau centang opsi klaim transfer sementara (Menunggu Verifikasi Mutasi).';
      return;
    }
  } else {
    if (!receiptForm.bank_account_id || !receiptForm.receipt_date) {
      receiptError.value = 'Pilih rekening dan tanggal penerimaan.';
      return;
    }
  }

  receiptSubmitting.value = true;
  try {
    const payload =
      receiptForm.payment_method === 'bank_transfer' && receiptForm.bank_transaction_id
        ? {
            bank_transaction_id: receiptForm.bank_transaction_id,
            counterparty_id: receiptForm.counterparty_id,
            payer_name: receiptForm.payer_name.trim() || null,
            description: receiptForm.description.trim() || null,
          }
        : {
            bank_account_id: receiptForm.bank_account_id!,
            receipt_date: receiptForm.receipt_date,
            amount: receiptForm.amount,
            counterparty_id: receiptForm.counterparty_id,
            payment_method: receiptForm.payment_method,
            reference_number: receiptForm.reference_number.trim() || null,
            payer_name: receiptForm.payer_name.trim() || null,
            description: receiptForm.description.trim() || null,
          };

    const res = await createPaymentReceipt(payload);
    notify.push(res.message, 'good');
    receiptModalOpen.value = false;
    await loadData();
    emit('changed');
  } catch (err) {
    receiptError.value = extractApiError(err).message;
  } finally {
    receiptSubmitting.value = false;
  }
}

function openLinkBankModal(receipt: PaymentReceiptRecord) {
  linkTargetReceipt.value = receipt;
  linkBankTxId.value = null;
  linkError.value = null;
  linkModalOpen.value = true;
}

async function submitLinkBankTx() {
  if (!linkTargetReceipt.value || !linkBankTxId.value) {
    linkError.value = 'Pilih mutasi bank Cash-In terverifikasi untuk dihubungkan.';
    return;
  }
  linkSubmitting.value = true;
  linkError.value = null;
  try {
    const res = await linkReceiptBankTransaction(linkTargetReceipt.value.id, linkBankTxId.value);
    notify.push(res.message, 'good');
    linkModalOpen.value = false;
    await loadData();
    emit('changed');
  } catch (err) {
    linkError.value = extractApiError(err).message;
  } finally {
    linkSubmitting.value = false;
  }
}

async function handleAutoMatch() {
  autoMatching.value = true;
  try {
    const res = await autoMatchAllocations();
    notify.push(res.message, 'good');
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    autoMatching.value = false;
  }
}

async function openAllocateModal(receipt: PaymentReceiptRecord) {
  allocTargetReceipt.value = receipt;
  allocMode.value = 'exact';
  allocAmount.value = receipt.unallocated_amount || receipt.amount;
  allocInvoiceId.value = null;
  allocCounterpartyId.value = receipt.counterparty_id;
  allocNotes.value = '';
  allocError.value = null;
  allocModalOpen.value = true;
  try {
    const candRes = await resolveReceiptCandidates(receipt.id);
    const list = candRes.candidates ?? candRes.data ?? [];
    allocCandidates.value = list.length > 0 ? list : eligibleInvoices.value;
  } catch {
    allocCandidates.value = eligibleInvoices.value;
  }
}

async function submitAllocation() {
  if (!allocTargetReceipt.value) return;
  allocError.value = null;
  allocSubmitting.value = true;
  try {
    if (allocMode.value === 'park_credit') {
      const cpId = allocTargetReceipt.value.counterparty_id ?? allocCounterpartyId.value;
      if (!cpId) {
        allocError.value = 'Pilih madrasah pemilik saldo kredit/titipan (Akun 2200).';
        allocSubmitting.value = false;
        return;
      }
      const res = await resolveUnappliedPaymentReceipt(allocTargetReceipt.value.id, {
        counterparty_id: cpId,
        park_as_credit: true,
        notes: allocNotes.value.trim() || null,
      });
      notify.push(res.message, 'good');
    } else {
      if (!allocInvoiceId.value) {
        allocError.value = 'Pilih tagihan tujuan untuk alokasi pembayaran.';
        allocSubmitting.value = false;
        return;
      }
      const res = await allocatePayment(allocMode.value, {
        payment_receipt_id: allocTargetReceipt.value.id,
        invoice_id: allocInvoiceId.value,
        amount: allocAmount.value,
        allocation_amount: allocAmount.value,
        notes: allocNotes.value.trim() || null,
      });
      notify.push(res.message, 'good');
    }
    allocModalOpen.value = false;
    await loadData();
    emit('changed');
  } catch (err) {
    allocError.value = extractApiError(err).message;
  } finally {
    allocSubmitting.value = false;
  }
}

function openReverseDialog(alloc: PaymentAllocationRecord) {
  reverseTarget.value = alloc;
  reverseReason.value = '';
  reverseError.value = null;
  reverseDialogOpen.value = true;
}

async function confirmReverseAlloc() {
  if (!reverseTarget.value) return;
  const trimmed = reverseReason.value.trim();
  if (trimmed.length < 10) {
    reverseError.value = 'Alasan pembalikan (reversal) wajib diisi minimal 10 karakter.';
    return;
  }
  reverseSubmitting.value = true;
  reverseError.value = null;
  try {
    const res = await reversePaymentAllocation(reverseTarget.value.id, trimmed);
    notify.push(res.message, 'good');
    reverseDialogOpen.value = false;
    reverseTarget.value = null;
    await loadData();
    emit('changed');
  } catch (err) {
    reverseError.value = extractApiError(err).message;
  } finally {
    reverseSubmitting.value = false;
  }
}

onMounted(() => {
  loadData();
});
</script>

<template>
  <div class="space-y-5">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Riwayat Bukti Penerimaan Pembayaran</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Daftar bukti penerimaan bank terverifikasi, kas tunai (1110), dan klaim transfer menunggu verifikasi mutasi bank.
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <AppButton v-if="canAllocate" variant="gold" size="sm" :loading="autoMatching" @click="handleAutoMatch">
            <Sparkles :size="15" />
            Auto-Match Pembayaran
          </AppButton>
          <AppButton v-if="canAllocate" variant="primary" size="sm" @click="openReceiptModal">
            <Plus :size="15" />
            Catat Penerimaan
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="receiptColumns"
        :rows="receipts as unknown as Record<string, unknown>[]"
        label="Daftar bukti penerimaan pembayaran"
        empty-text="Belum ada bukti penerimaan pembayaran."
      >
        <template #cell-receipt_date="{ row }">
          <span class="whitespace-nowrap">{{ formatDateId(asReceipt(row).receipt_date) }}</span>
        </template>
        <template #cell-receipt_number="{ row }">
          <div class="text-xs">
            <p class="font-mono-num font-semibold">{{ asReceipt(row).receipt_number }}</p>
            <p class="text-[var(--ink-2)]">
              {{ asReceipt(row).counterparty?.name ?? asReceipt(row).payer_name ?? 'Belum teridentifikasi' }}
            </p>
          </div>
        </template>
        <template #cell-payment_method="{ row }">
          <div class="text-xs">
            <p class="font-medium text-[var(--ink)]">
              {{ asReceipt(row).payment_method === 'cash' ? 'Kas Tunai (1110)' : 'Transfer Bank' }}
            </p>
            <p class="text-[var(--muted)] font-mono-num">
              {{ asReceipt(row).reference_number ?? (asReceipt(row).bank_transaction_id ? `Mutasi #${asReceipt(row).bank_transaction_id}` : 'Belum ada mutasi bank') }}
            </p>
          </div>
        </template>
        <template #cell-amount="{ row }">
          <span class="font-mono-num">{{ formatRupiah(asReceipt(row).amount) }}</span>
        </template>
        <template #cell-unallocated_amount="{ row }">
          <span class="font-mono-num font-semibold text-[var(--credit-text)]">
            {{ formatRupiah(asReceipt(row).unallocated_amount) }}
          </span>
        </template>
        <template #cell-status="{ row }">
          <StatusPill :tone="receiptStatusLabel(asReceipt(row)).tone">
            {{ receiptStatusLabel(asReceipt(row)).label }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <div class="flex justify-end gap-1.5">
            <AppButton
              v-if="canAllocate && isUnverifiedTransfer(asReceipt(row)) && asReceipt(row).status !== 'rejected'"
              variant="gold"
              size="sm"
              @click="openLinkBankModal(asReceipt(row))"
            >
              <Link2 :size="14" />
              Hubungkan Mutasi
            </AppButton>
            <AppButton
              v-else-if="canAllocate && canReceiptBeAllocated(asReceipt(row))"
              variant="primary"
              size="sm"
              @click="openAllocateModal(asReceipt(row))"
            >
              <ArrowRightLeft :size="14" />
              Alokasikan
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppCard>
      <h2 class="text-base font-semibold text-[var(--ink)] mb-3">Riwayat Alokasi Pembayaran</h2>
      <DataTable
        :columns="allocColumns"
        :rows="allocations as unknown as Record<string, unknown>[]"
        label="Daftar alokasi pembayaran ke tagihan"
        empty-text="Belum ada alokasi pembayaran."
      >
        <template #cell-allocation_date="{ row }">
          <span class="whitespace-nowrap">{{ formatDateId(asAlloc(row).allocation_date) }}</span>
        </template>
        <template #cell-receivable="{ row }">
          <div class="text-xs">
            <p class="font-mono-num font-semibold">
              {{ asAlloc(row).receivable?.receivable_number ?? `Invoice #${asAlloc(row).receivable_id}` }}
            </p>
            <p class="text-[var(--muted)]">
              {{ asAlloc(row).payment_receipt?.receipt_number ?? 'Dari Saldo Kredit (2200)' }}
            </p>
          </div>
        </template>
        <template #cell-amount="{ row }">
          <div class="text-right">
            <p class="font-mono-num font-semibold">
              {{ formatRupiah(asAlloc(row).amount ?? asAlloc(row).allocated_amount ?? '0.00') }}
            </p>
            <p
              v-if="parseMoneyToCents(asAlloc(row).overpayment_amount) > 0n"
              class="text-[11px] text-[var(--warn)] font-mono-num"
            >
              + Lebih bayar {{ formatRupiah(asAlloc(row).overpayment_amount) }}
            </p>
          </div>
        </template>
        <template #cell-status="{ row }">
          <StatusPill :tone="asAlloc(row).status === 'reversed' ? 'neutral' : 'good'">
            {{ asAlloc(row).status === 'reversed' ? 'Dibalik (Reversed)' : 'Teralokasi' }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <AppButton
            v-if="canReverse && asAlloc(row).status !== 'reversed'"
            variant="ghost"
            size="sm"
            @click="openReverseDialog(asAlloc(row))"
          >
            <RotateCcw :size="14" />
            Reverse
          </AppButton>
        </template>
      </DataTable>
    </AppCard>

    <AppModal :open="receiptModalOpen" title="Catat Bukti Penerimaan Pembayaran" @close="receiptModalOpen = false">
      <div class="space-y-3.5">
        <div v-if="receiptError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ receiptError }}
        </div>
        <AppField v-slot="{ id }" label="Metode Pembayaran" required>
          <select :id="id" v-model="receiptForm.payment_method" class="maarif-input">
            <option value="bank_transfer">Transfer Bank (Wajib Terhubung Mutasi Cash-In)</option>
            <option value="cash">Tunai (Kas Kantor 1110)</option>
          </select>
        </AppField>

        <template v-if="receiptForm.payment_method === 'bank_transfer'">
          <label class="flex items-start gap-2 text-xs text-[var(--ink-2)] cursor-pointer">
            <input v-model="receiptForm.record_unverified_claim" type="checkbox" class="mt-0.5" />
            <span>
              Catat sebagai <strong>Klaim Transfer Sementara</strong> (mutasi bank belum tersedia). Status akan menjadi
              <em>Menunggu Verifikasi Mutasi</em> dan belum dapat melunasi tagihan sampai dihubungkan ke mutasi bank.
            </span>
          </label>

          <AppField
            v-if="!receiptForm.record_unverified_claim"
            v-slot="{ id }"
            label="Pilih Mutasi Bank Cash-In Terverifikasi"
            required
          >
            <select :id="id" v-model="receiptForm.bank_transaction_id" class="maarif-input">
              <option :value="null">-- Pilih Mutasi Bank Masuk --</option>
              <option v-for="tx in unlinkedBankTxs" :key="tx.id" :value="tx.id">
                {{ formatDateId(tx.transaction_date) }} | {{ formatRupiah(tx.amount) }} | {{ tx.reference_number ?? tx.description }}
              </option>
            </select>
          </AppField>
        </template>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" :label="receiptForm.payment_method === 'cash' ? 'Rekening Kas Tunai (1110)' : 'Rekening Bank Penerima'" required>
            <select
              :id="id"
              v-model="receiptForm.bank_account_id"
              class="maarif-input"
              :disabled="receiptForm.payment_method === 'bank_transfer' && !!receiptForm.bank_transaction_id"
            >
              <option
                v-for="b in (receiptForm.payment_method === 'cash' ? cashAccounts : nonCashBankAccounts)"
                :key="b.id"
                :value="b.id"
              >
                {{ b.account_name }} ({{ b.account_number }})
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Tanggal Penerimaan" required>
            <input
              :id="id"
              v-model="receiptForm.receipt_date"
              type="date"
              class="maarif-input"
              :disabled="receiptForm.payment_method === 'bank_transfer' && !!receiptForm.bank_transaction_id"
            />
          </AppField>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Nominal (Rp)" required>
            <input
              :id="id"
              v-model="receiptForm.amount"
              type="text"
              inputmode="decimal"
              class="maarif-input font-mono-num text-right"
              :disabled="receiptForm.payment_method === 'bank_transfer' && !!receiptForm.bank_transaction_id"
            />
          </AppField>
          <AppField v-slot="{ id }" label="Madrasah / Pembayar (Opsional)">
            <select :id="id" v-model="receiptForm.counterparty_id" class="maarif-input">
              <option :value="null">-- Belum Teridentifikasi --</option>
              <option v-for="cp in counterparties" :key="cp.id" :value="cp.id">{{ cp.name }}</option>
            </select>
          </AppField>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Nomor Referensi / Kuitansi">
            <input :id="id" v-model="receiptForm.reference_number" type="text" class="maarif-input" placeholder="No. referensi bank / kuitansi" />
          </AppField>
          <AppField v-slot="{ id }" label="Keterangan">
            <input :id="id" v-model="receiptForm.description" type="text" class="maarif-input" placeholder="Setoran iuran madrasah" />
          </AppField>
        </div>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="receiptSubmitting" @click="submitReceipt">
          Simpan Penerimaan
        </AppButton>
      </template>
    </AppModal>

    <AppModal
      :open="linkModalOpen"
      title="Hubungkan Klaim Transfer ke Mutasi Bank"
      :subtitle="linkTargetReceipt ? `${linkTargetReceipt.receipt_number} (${formatRupiah(linkTargetReceipt.amount)})` : undefined"
      @close="linkModalOpen = false"
    >
      <div class="space-y-3.5">
        <div v-if="linkError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ linkError }}
        </div>
        <p class="text-xs text-[var(--muted)]">
          Mutasi bank Cash-In yang dipilih harus milik madrasah, rekening, dan nominal yang persis sama dengan klaim transfer (DEC-P214R-01 &amp; DEC-P214R-02). Nominal bukti penerimaan tidak diubah otomatis.
        </p>
        <AppField v-slot="{ id }" label="Mutasi Bank Cash-In Tersedia" required>
          <select :id="id" v-model="linkBankTxId" class="maarif-input">
            <option :value="null">-- Pilih Mutasi Bank Masuk --</option>
            <option v-for="tx in unlinkedBankTxs" :key="tx.id" :value="tx.id">
              {{ formatDateId(tx.transaction_date) }} | {{ formatRupiah(tx.amount) }} | {{ tx.reference_number ?? tx.description }}
            </option>
          </select>
        </AppField>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="linkSubmitting" @click="submitLinkBankTx">
          Verifikasi &amp; Hubungkan
        </AppButton>
      </template>
    </AppModal>

    <AppModal
      :open="allocModalOpen"
      title="Alokasikan Penerimaan Pembayaran"
      :subtitle="allocTargetReceipt ? `${allocTargetReceipt.receipt_number} (${formatRupiah(allocTargetReceipt.unallocated_amount || allocTargetReceipt.amount)})` : undefined"
      @close="allocModalOpen = false"
    >
      <div class="space-y-3.5">
        <div v-if="allocError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ allocError }}
        </div>
        <AppField v-slot="{ id }" label="Mode Alokasi" required>
          <select :id="id" v-model="allocMode" class="maarif-input">
            <option value="exact">Alokasi Penuh (Lunas Tepat)</option>
            <option value="partial">Pembayaran Parsial</option>
            <option value="overpayment">Kelebihan Bayar (Overpayment ke Saldo Kredit 2200)</option>
            <option value="park_credit">Parkir sebagai Unapplied Cash / Titipan (2200)</option>
          </select>
        </AppField>

        <template v-if="allocMode === 'park_credit'">
          <AppField v-if="!allocTargetReceipt?.counterparty_id" v-slot="{ id }" label="Madrasah Pemilik Saldo Kredit" required>
            <select :id="id" v-model="allocCounterpartyId" class="maarif-input">
              <option :value="null">-- Pilih Madrasah --</option>
              <option v-for="cp in counterparties" :key="cp.id" :value="cp.id">{{ cp.name }}</option>
            </select>
          </AppField>
        </template>

        <template v-else>
          <AppField v-slot="{ id }" label="Tagihan Tujuan (Termasuk Dibayar Sebagian)" required>
            <select :id="id" v-model="allocInvoiceId" class="maarif-input">
              <option :value="null">-- Pilih Tagihan Terbuka --</option>
              <option v-for="inv in filteredAllocInvoices" :key="inv.id" :value="inv.id">
                {{ inv.receivable_number }} — {{ inv.status === 'partially_paid' ? 'Parsial' : 'Terbit' }} (Sisa {{ formatRupiah(inv.outstanding_amount) }})
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Nominal Dialokasikan (Rp)" required>
            <input :id="id" v-model="allocAmount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
          </AppField>
        </template>

        <AppField v-slot="{ id }" label="Catatan">
          <input :id="id" v-model="allocNotes" type="text" class="maarif-input" placeholder="Catatan alokasi..." />
        </AppField>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="allocSubmitting" @click="submitAllocation">
          Proses Alokasi
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      :open="reverseDialogOpen"
      title="Konfirmasi Pembalikan (Reversal) Alokasi Pembayaran"
      :message="reverseTarget ? `Anda akan membalik alokasi ${reverseTarget.receivable?.receivable_number ?? '#' + reverseTarget.receivable_id} sebesar ${formatRupiah(reverseTarget.amount ?? reverseTarget.allocated_amount ?? '0.00')}. Jurnal pembalik akan diposting otomatis, saldo piutang tagihan akan kembali terbuka, dan hak alokasi yang belum dicairkan akan terkunci kembali.` : ''"
      confirm-label="Konfirmasi Reversal"
      variant="danger"
      :loading="reverseSubmitting"
      @update:open="(v) => (reverseDialogOpen = v)"
      @confirm="confirmReverseAlloc"
    >
      <div class="mt-3 space-y-2">
        <div v-if="reverseError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-2.5 text-xs text-[var(--bad)]">
          {{ reverseError }}
        </div>
        <AppField v-slot="{ id }" label="Alasan Pembalikan (wajib minimal 10 karakter)" required>
          <textarea
            :id="id"
            v-model="reverseReason"
            rows="3"
            class="maarif-input"
            placeholder="Jelaskan alasan koreksi/reversal alokasi secara jelas untuk jejak audit..."
          />
        </AppField>
      </div>
    </ConfirmDialog>
  </div>
</template>
