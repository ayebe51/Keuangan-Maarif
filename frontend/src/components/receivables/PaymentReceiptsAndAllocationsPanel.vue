<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { ArrowRightLeft, Plus, RefreshCw, RotateCcw, Sparkles } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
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
  fetchPaymentAllocations,
  fetchPaymentReceipts,
  fetchReceivables,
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
import { formatDateId } from '@/utils/date';

const emit = defineEmits<{
  changed: [];
}>();

const { formatRupiah } = useMoney();
const { hasAnyPermission } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const autoMatching = ref(false);
const receipts = ref<PaymentReceiptRecord[]>([]);
const allocations = ref<PaymentAllocationRecord[]>([]);
const bankAccounts = ref<BankAccountRecord[]>([]);
const counterparties = ref<CounterpartyRecord[]>([]);
const eligibleInvoices = ref<ReceivableRecord[]>([]);

const receiptModalOpen = ref(false);
const receiptSubmitting = ref(false);
const receiptError = ref<string | null>(null);
const receiptForm = reactive({
  bank_account_id: null as number | null,
  receipt_date: new Date().toISOString().slice(0, 10),
  amount: '0.00',
  counterparty_id: null as number | null,
  payment_method: 'bank_transfer',
  payer_name: '',
  description: '',
});

const allocModalOpen = ref(false);
const allocTargetReceipt = ref<PaymentReceiptRecord | null>(null);
const allocMode = ref<'exact' | 'partial' | 'overpayment' | 'park_credit'>('exact');
const allocInvoiceId = ref<number | null>(null);
const allocAmount = ref('0.00');
const allocNotes = ref('');
const allocCandidates = ref<ReceivableRecord[]>([]);
const allocSubmitting = ref(false);
const allocError = ref<string | null>(null);

const canAllocate = computed(() =>
  hasAnyPermission(['receivable.allocate', 'receivable.create', 'journal.approve', 'journal.post'])
);
const canReverse = computed(() => hasAnyPermission(['journal.reverse', 'journal.approve']));

const receiptColumns: TableColumn[] = [
  { key: 'receipt_date', label: 'Tanggal' },
  { key: 'receipt_number', label: 'Nomor & Pembayar' },
  { key: 'amount', label: 'Total Terima', align: 'right', mono: true },
  { key: 'unallocated_amount', label: 'Belum Dialokasi', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const allocColumns: TableColumn[] = [
  { key: 'allocation_date', label: 'Tanggal Alokasi' },
  { key: 'receivable', label: 'Nomor Tagihan & Bukti' },
  { key: 'allocated_amount', label: 'Nominal Alokasi', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asReceipt(row: Record<string, unknown>): PaymentReceiptRecord {
  return row as unknown as PaymentReceiptRecord;
}

function asAlloc(row: Record<string, unknown>): PaymentAllocationRecord {
  return row as unknown as PaymentAllocationRecord;
}

async function loadData() {
  loading.value = true;
  try {
    const [recRes, allocRes, bankList, cpList, invRes] = await Promise.all([
      fetchPaymentReceipts({ page: 1 }),
      fetchPaymentAllocations({ page: 1 }),
      bankAccounts.value.length > 0 ? Promise.resolve(bankAccounts.value) : fetchBankAccounts(),
      counterparties.value.length > 0 ? Promise.resolve(counterparties.value) : fetchCounterparties(),
      fetchReceivables({ status: 'issued' }),
    ]);
    receipts.value = recRes.data ?? [];
    allocations.value = allocRes.data ?? [];
    bankAccounts.value = bankList;
    counterparties.value = cpList;
    eligibleInvoices.value = invRes.data ?? [];
    if (!receiptForm.bank_account_id && bankList.length > 0) {
      receiptForm.bank_account_id = bankList[0].id;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function submitReceipt() {
  receiptError.value = null;
  if (!receiptForm.bank_account_id || !receiptForm.receipt_date) {
    receiptError.value = 'Pilih rekening bank dan tanggal penerimaan.';
    return;
  }
  receiptSubmitting.value = true;
  try {
    const res = await createPaymentReceipt({
      bank_account_id: receiptForm.bank_account_id,
      receipt_date: receiptForm.receipt_date,
      amount: receiptForm.amount,
      counterparty_id: receiptForm.counterparty_id,
      payment_method: receiptForm.payment_method,
      payer_name: receiptForm.payer_name.trim() || null,
      description: receiptForm.description.trim() || null,
    });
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
  allocNotes.value = '';
  allocError.value = null;
  allocModalOpen.value = true;
  try {
    const candRes = await resolveReceiptCandidates(receipt.id);
    allocCandidates.value = candRes.candidates ?? candRes.data ?? eligibleInvoices.value;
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
      const res = await resolveUnappliedPaymentReceipt(allocTargetReceipt.value.id, {
        resolution_mode: 'park_credit',
        counterparty_id: allocTargetReceipt.value.counterparty_id,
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

async function handleReverseAlloc(alloc: PaymentAllocationRecord) {
  try {
    const res = await reversePaymentAllocation(alloc.id, 'Koreksi alokasi pembayaran piutang');
    notify.push(res.message, 'good');
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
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
          <h2 class="text-base font-semibold text-[var(--ink)]">Penerimaan Pembayaran Piutang</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Catat bukti terima pembayaran bank/kas dan alokasikan ke tagihan secara tepat, parsial, atau lebih bayar.
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <AppButton v-if="canAllocate" variant="gold" size="sm" :loading="autoMatching" @click="handleAutoMatch">
            <Sparkles :size="15" />
            Auto-Match Pembayaran
          </AppButton>
          <AppButton v-if="canAllocate" variant="primary" size="sm" @click="receiptModalOpen = true">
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
        <template #cell-amount="{ row }">
          <span class="font-mono-num">{{ formatRupiah(asReceipt(row).amount) }}</span>
        </template>
        <template #cell-unallocated_amount="{ row }">
          <span class="font-mono-num font-semibold text-[var(--credit-text)]">
            {{ formatRupiah(asReceipt(row).unallocated_amount) }}
          </span>
        </template>
        <template #cell-status="{ row }">
          <StatusPill :tone="asReceipt(row).status === 'fully_allocated' ? 'good' : 'warn'">
            {{ asReceipt(row).status }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <AppButton
            v-if="canAllocate && asReceipt(row).status !== 'fully_allocated'"
            variant="primary"
            size="sm"
            @click="openAllocateModal(asReceipt(row))"
          >
            <ArrowRightLeft :size="14" />
            Alokasikan
          </AppButton>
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
              {{ asAlloc(row).payment_receipt?.receipt_number ?? 'Dari Saldo Kredit' }}
            </p>
          </div>
        </template>
        <template #cell-allocated_amount="{ row }">
          <span class="font-mono-num font-semibold">{{ formatRupiah(asAlloc(row).allocated_amount) }}</span>
        </template>
        <template #cell-status="{ row }">
          <StatusPill :tone="asAlloc(row).status === 'reversed' ? 'neutral' : 'good'">
            {{ asAlloc(row).status }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <AppButton
            v-if="canReverse && asAlloc(row).status !== 'reversed'"
            variant="ghost"
            size="sm"
            @click="handleReverseAlloc(asAlloc(row))"
          >
            <RotateCcw :size="14" />
            Reverse
          </AppButton>
        </template>
      </DataTable>
    </AppCard>

    <AppModal :open="receiptModalOpen" title="Catat Bukti Penerimaan Manual" @close="receiptModalOpen = false">
      <div class="space-y-3.5">
        <div v-if="receiptError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ receiptError }}
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Rekening Bank Penerima" required>
            <select :id="id" v-model="receiptForm.bank_account_id" class="maarif-input">
              <option v-for="b in bankAccounts" :key="b.id" :value="b.id">
                {{ b.account_name }} ({{ b.account_number }})
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Tanggal Penerimaan" required>
            <input :id="id" v-model="receiptForm.receipt_date" type="date" class="maarif-input" />
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Nominal (Rp)" required>
            <input :id="id" v-model="receiptForm.amount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
          </AppField>
          <AppField v-slot="{ id }" label="Madrasah / Pembayar (Opsional)">
            <select :id="id" v-model="receiptForm.counterparty_id" class="maarif-input">
              <option :value="null">-- Belum Teridentifikasi --</option>
              <option v-for="cp in counterparties" :key="cp.id" :value="cp.id">{{ cp.name }}</option>
            </select>
          </AppField>
        </div>
        <AppField v-slot="{ id }" label="Keterangan">
          <input :id="id" v-model="receiptForm.description" type="text" class="maarif-input" placeholder="Setoran iuran madrasah" />
        </AppField>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="receiptSubmitting" @click="submitReceipt">
          Simpan Penerimaan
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
            <option value="overpayment">Kelebihan Bayar (Overpayment ke Saldo Kredit)</option>
            <option value="park_credit">Parkir sebagai Unapplied Cash / Titipan (2200)</option>
          </select>
        </AppField>

        <template v-if="allocMode !== 'park_credit'">
          <AppField v-slot="{ id }" label="Tagihan Tujuan" required>
            <select :id="id" v-model="allocInvoiceId" class="maarif-input">
              <option :value="null">-- Pilih Tagihan --</option>
              <option v-for="inv in allocCandidates" :key="inv.id" :value="inv.id">
                {{ inv.receivable_number }} (Sisa {{ formatRupiah(inv.outstanding_amount) }})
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
  </div>
</template>
