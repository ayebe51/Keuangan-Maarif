<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import {
  AlertTriangle,
  Building2,
  CheckCircle2,
  Copy,
  Link2,
  Printer,
  RefreshCw,
  RotateCcw,
  Search,
  Send,
  ShieldAlert,
  Wallet,
} from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import { fetchBankAccounts, fetchCounterparties } from '@/services/masterDataApi';
import {
  allocateMultiPayment,
  applyCreditBalance,
  approveCreditBalance,
  createPaymentReceipt,
  fetchCounterpartyCreditSummary,
  fetchCreditBalances,
  fetchOpenReceivables,
  fetchPaymentAllocations,
  fetchPaymentReceipts,
  fetchUnlinkedBankTransactionsIn,
  linkReceiptBankTransaction,
  reversePaymentAllocation,
} from '@/services/receivablesApi';
import { useAuthStore } from '@/stores/authStore';
import { useNotificationStore } from '@/stores/notificationStore';
import type { BankAccountRecord, CounterpartyRecord } from '@/types/accounting';
import type {
  AllocateMultiPaymentResult,
  CounterpartyCreditSummary,
  CreditBalanceRecord,
  PaymentAllocationRecord,
  PaymentReceiptRecord,
  ReceivableRecord,
} from '@/types/receivables';
import type { BankTransactionRecord } from '@/types/transactions';
import { formatDateId } from '@/utils/date';
import { resolveInvoiceStatusBadge } from '@/utils/invoiceStatus';

const emit = defineEmits<{
  changed: [];
}>();

const { formatRupiah, parseMoneyToCents, centsToDecimalString } = useMoney();
const { hasAnyPermission, canApproveRecord } = usePermission();
const auth = useAuthStore();
const notify = useNotificationStore();

const loading = ref(false);
const schoolLoading = ref(false);
const schoolSearch = ref('');
const schools = ref<CounterpartyRecord[]>([]);
const selectedSchoolId = ref<number | null>(null);

const bankAccounts = ref<BankAccountRecord[]>([]);
const unlinkedBankTxs = ref<BankTransactionRecord[]>([]);
const openInvoices = ref<ReceivableRecord[]>([]);
const schoolReceipts = ref<PaymentReceiptRecord[]>([]);
const schoolAllocations = ref<PaymentAllocationRecord[]>([]);
const schoolCredits = ref<CreditBalanceRecord[]>([]);
const creditSummary = ref<CounterpartyCreditSummary | null>(null);

// Payment Source Mode (DEC-P214-02)
type SourceMode = 'bank_tx' | 'cash' | 'existing_receipt' | 'unverified_claim';
const sourceMode = ref<SourceMode>('bank_tx');
const selectedBankTxId = ref<number | null>(null);
const activeReceiptId = ref<number | null>(null);
const creatingReceipt = ref(false);
const receiptFormError = ref<string | null>(null);

const cashForm = reactive({
  bank_account_id: null as number | null,
  receipt_date: new Date().toISOString().slice(0, 10),
  amount: '0.00',
  reference_number: '',
  description: '',
});

const claimForm = reactive({
  bank_account_id: null as number | null,
  receipt_date: new Date().toISOString().slice(0, 10),
  amount: '0.00',
  reference_number: '',
  payer_name: '',
  description: '',
});

// Multi-Invoice Allocation Grid state
const selectedInvoiceMap = reactive<Record<number, boolean>>({});
const allocationAmountMap = reactive<Record<number, string>>({});
const allocationDate = ref(new Date().toISOString().slice(0, 10));
const allocationNotes = ref('');
const remainingAction = ref<'keep_unallocated' | 'park_as_credit'>('keep_unallocated');
const submittingBatch = ref(false);
const batchError = ref<string | null>(null);
const lastBatchResult = ref<AllocateMultiPaymentResult | null>(null);
const lastUnverifiedClaim = ref<PaymentReceiptRecord | null>(null);

// C-M1: Component-local stable idempotency key lifecycle per logical batch/draft
const draftIdempotencyKey = ref<string | null>(null);
const draftIdempotencySignature = ref<string | null>(null);

// Link Bank Transaction Modal (for exception queue unverified claims)
const linkModalOpen = ref(false);
const linkTargetReceipt = ref<PaymentReceiptRecord | null>(null);
const linkBankTxId = ref<number | null>(null);
const linkSubmitting = ref(false);
const linkError = ref<string | null>(null);

// Credit Balance Apply Modal (Account 2200 -> Invoice, never creates PaymentReceipt)
const creditApplyOpen = ref(false);
const creditApplyTarget = ref<CreditBalanceRecord | null>(null);
const creditApplyInvoiceId = ref<number | null>(null);
const creditApplyAmount = ref('0.00');
const creditApplyNotes = ref('');
const creditApplySubmitting = ref(false);
const creditApplyError = ref<string | null>(null);

// Reversal ConfirmDialog (minimum 10 characters reason)
const reverseDialogOpen = ref(false);
const reverseTarget = ref<PaymentAllocationRecord | null>(null);
const reverseReason = ref('');
const reverseError = ref<string | null>(null);
const reverseSubmitting = ref(false);

const canOperate = computed(() =>
  hasAnyPermission(['receivable.allocate', 'receivable.create', 'journal.approve', 'journal.post'])
);
const canAllocate = computed(() =>
  hasAnyPermission(['receivable.allocate', 'journal.approve', 'journal.post'])
);
const canApproveCredit = computed(() => hasAnyPermission(['journal.approve', 'journal.post']));
const canReverse = computed(() => hasAnyPermission(['journal.reverse', 'journal.approve']));

const selectedSchool = computed(
  () => schools.value.find((s) => s.id === selectedSchoolId.value) ?? null
);

const cashAccounts = computed(() => bankAccounts.value.filter((b) => b.type === 'cash' && b.is_active !== false));
const nonCashAccounts = computed(() => bankAccounts.value.filter((b) => b.type !== 'cash' && b.is_active !== false));

const filteredSchools = computed(() => {
  const q = schoolSearch.value.trim().toLowerCase();
  if (!q) return schools.value;
  return schools.value.filter((s) => {
    const aliasMatch = (s.aliases ?? []).some((a) => a.alias_name.toLowerCase().includes(q));
    const districtMatch = (s.school_profile?.district_name ?? '').toLowerCase().includes(q);
    const brivaMatch = (s.school_profile?.briva_number ?? '').toLowerCase().includes(q);
    return (
      s.name.toLowerCase().includes(q) ||
      (s.code ?? '').toLowerCase().includes(q) ||
      aliasMatch ||
      districtMatch ||
      brivaMatch
    );
  });
});

// Verified receipts with positive unallocated balance for selected madrasah
const verifiedAllocatableReceipts = computed(() =>
  schoolReceipts.value.filter(
    (r) =>
      r.status !== 'allocated' &&
      r.status !== 'rejected' &&
      parseMoneyToCents(r.unallocated_amount) > 0n &&
      (r.payment_method === 'cash' || !!r.bank_transaction_id)
  )
);

// Unverified transfer claims waiting for Cash-In BankTransaction link
const unverifiedTransferClaims = computed(() =>
  schoolReceipts.value.filter(
    (r) => r.status !== 'rejected' && r.payment_method !== 'cash' && !r.bank_transaction_id
  )
);

const activeReceipt = computed(
  () => verifiedAllocatableReceipts.value.find((r) => r.id === activeReceiptId.value) ?? null
);

// School KPI summary (BigInt exact)
const schoolSummary = computed(() => {
  let totalOriginal = 0n;
  let totalOutstanding = 0n;
  for (const inv of openInvoices.value) {
    totalOriginal += parseMoneyToCents(inv.original_amount);
    totalOutstanding += parseMoneyToCents(inv.outstanding_amount);
  }
  const totalPaid = totalOriginal > totalOutstanding ? totalOriginal - totalOutstanding : 0n;
  return {
    totalOriginal: centsToDecimalString(totalOriginal),
    totalPaid: centsToDecimalString(totalPaid),
    totalOutstanding: centsToDecimalString(totalOutstanding),
    availableCredit: creditSummary.value?.available_credit_balance ?? '0.00',
    invoiceCount: openInvoices.value.length,
  };
});

// Active budget & multi-invoice live totals (BigInt exact)
const availableReceiptCents = computed(() =>
  activeReceipt.value ? parseMoneyToCents(activeReceipt.value.unallocated_amount) : 0n
);

const selectedAllocationLines = computed(() => {
  const lines: Array<{ invoice: ReceivableRecord; amountStr: string; amountCents: bigint; outstandingCents: bigint }> = [];
  for (const inv of openInvoices.value) {
    if (!selectedInvoiceMap[inv.id]) continue;
    let cents = 0n;
    try {
      cents = parseMoneyToCents(allocationAmountMap[inv.id] ?? '0.00');
    } catch {
      cents = -1n;
    }
    lines.push({
      invoice: inv,
      amountStr: cents >= 0n ? centsToDecimalString(cents) : '0.00',
      amountCents: cents,
      outstandingCents: parseMoneyToCents(inv.outstanding_amount),
    });
  }
  return lines;
});

const totalAllocatedCents = computed(() =>
  selectedAllocationLines.value.reduce((acc, l) => acc + (l.amountCents > 0n ? l.amountCents : 0n), 0n)
);

const remainingReceiptCents = computed(() => availableReceiptCents.value - totalAllocatedCents.value);

// Strict Maker-Checker DEC-002 check (zero SuperAdmin bypass)
const makerCheckerViolation = computed(() => {
  if (!activeReceipt.value || auth.user?.id === undefined) return false;
  return activeReceipt.value.created_by !== null && Number(activeReceipt.value.created_by) === Number(auth.user.id);
});

const allocationValidationError = computed<string | null>(() => {
  if (!activeReceipt.value) return 'Pilih atau catat bukti penerimaan terverifikasi terlebih dahulu.';
  if (makerCheckerViolation.value) {
    return 'Segregation of Duties (DEC-002): Anda mencatat bukti penerimaan ini sehingga alokasi harus dikonfirmasi oleh Checker yang berbeda.';
  }
  if (selectedAllocationLines.value.length === 0) {
    return 'Pilih minimal satu tagihan terbuka untuk dialokasikan.';
  }
  for (const line of selectedAllocationLines.value) {
    if (line.amountCents <= 0n) {
      return `Nominal alokasi untuk ${line.invoice.receivable_number} harus lebih besar dari Rp 0,00.`;
    }
    if (line.amountCents > line.outstandingCents) {
      return `Alokasi ${line.invoice.receivable_number} (${formatRupiah(line.amountStr)}) melebihi sisa tagihan (${formatRupiah(line.invoice.outstanding_amount)}).`;
    }
  }
  if (totalAllocatedCents.value > availableReceiptCents.value) {
    return `Total alokasi (${formatRupiah(centsToDecimalString(totalAllocatedCents.value))}) melebihi dana penerimaan tersedia (${formatRupiah(centsToDecimalString(availableReceiptCents.value))}).`;
  }
  return null;
});

function invoiceDisplayProduct(inv: ReceivableRecord): string {
  const first = inv.items?.[0];
  if (first?.item_name) return first.item_name;
  if (first?.billing_type?.name) return first.billing_type.name;
  return inv.receivable_type || 'Tagihan Madrasah';
}

function invoiceStatusBadge(inv: ReceivableRecord) {
  return resolveInvoiceStatusBadge(inv);
}

const batchDraftSignature = computed(() => {
  const sortedLines = [...selectedAllocationLines.value]
    .sort((a, b) => a.invoice.id - b.invoice.id)
    .map((l) => `${l.invoice.id}:${l.amountStr}`)
    .join(',');
  const effectiveRemainingAction =
    remainingReceiptCents.value > 0n ? remainingAction.value : 'keep_unallocated';
  return `${selectedSchoolId.value ?? 'none'}|${activeReceiptId.value ?? 'none'}|${allocationDate.value}|${effectiveRemainingAction}|${sortedLines}`;
});

function clearDraftIdempotencyKey() {
  draftIdempotencyKey.value = null;
  draftIdempotencySignature.value = null;
}

function generateFreshBatchIdempotencyKey(receiptId: number): string {
  const randomPart =
    typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
      ? crypto.randomUUID().replace(/-/g, '').slice(0, 16)
      : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
  return `p214-mc-${receiptId}-${randomPart}`;
}

function getOrCreateBatchIdempotencyKey(receiptId: number): string {
  const currentSig = batchDraftSignature.value;
  if (draftIdempotencyKey.value && draftIdempotencySignature.value === currentSig) {
    return draftIdempotencyKey.value;
  }
  const freshKey = generateFreshBatchIdempotencyKey(receiptId);
  draftIdempotencyKey.value = freshKey;
  draftIdempotencySignature.value = currentSig;
  return freshKey;
}

function paidAmountForInvoice(inv: ReceivableRecord): string {
  if (inv.paid_amount !== undefined) return inv.paid_amount;
  const diff = parseMoneyToCents(inv.original_amount) - parseMoneyToCents(inv.outstanding_amount);
  return centsToDecimalString(diff > 0n ? diff : 0n);
}

function afterBalanceForInvoice(inv: ReceivableRecord): string {
  const out = parseMoneyToCents(inv.outstanding_amount);
  if (!selectedInvoiceMap[inv.id]) return inv.outstanding_amount;
  try {
    const alloc = parseMoneyToCents(allocationAmountMap[inv.id] ?? '0.00');
    const rem = out - alloc;
    return centsToDecimalString(rem > 0n ? rem : 0n);
  } catch {
    return inv.outstanding_amount;
  }
}

function fillFullRemaining(inv: ReceivableRecord) {
  selectedInvoiceMap[inv.id] = true;
  const outCents = parseMoneyToCents(inv.outstanding_amount);
  let otherSelected = 0n;
  for (const other of openInvoices.value) {
    if (other.id === inv.id || !selectedInvoiceMap[other.id]) continue;
    try {
      otherSelected += parseMoneyToCents(allocationAmountMap[other.id] ?? '0.00');
    } catch {
      // ignore invalid
    }
  }
  const budgetLeft = availableReceiptCents.value > otherSelected ? availableReceiptCents.value - otherSelected : 0n;
  const target = budgetLeft > 0n && budgetLeft < outCents ? budgetLeft : outCents;
  allocationAmountMap[inv.id] = centsToDecimalString(target);
}

function toggleInvoiceSelection(inv: ReceivableRecord, checked: boolean) {
  selectedInvoiceMap[inv.id] = checked;
  if (checked && (!allocationAmountMap[inv.id] || parseMoneyToCents(allocationAmountMap[inv.id]) <= 0n)) {
    fillFullRemaining(inv);
  }
}

function resetAllocationGrid() {
  for (const key of Object.keys(selectedInvoiceMap)) {
    delete selectedInvoiceMap[Number(key)];
  }
  for (const key of Object.keys(allocationAmountMap)) {
    delete allocationAmountMap[Number(key)];
  }
  remainingAction.value = 'keep_unallocated';
  batchError.value = null;
  clearDraftIdempotencyKey();
}

async function loadInitialMasterData() {
  loading.value = true;
  try {
    const [schoolList, bankList, unlinkedTxs] = await Promise.all([
      fetchCounterparties({ role: 'school', is_active: true }),
      fetchBankAccounts({ is_active: true }),
      fetchUnlinkedBankTransactionsIn().catch(() => [] as BankTransactionRecord[]),
    ]);
    schools.value = schoolList;
    bankAccounts.value = bankList;
    unlinkedBankTxs.value = unlinkedTxs;

    if (!cashForm.bank_account_id && cashAccounts.value.length > 0) {
      cashForm.bank_account_id = cashAccounts.value[0].id;
    }
    if (!claimForm.bank_account_id && nonCashAccounts.value.length > 0) {
      claimForm.bank_account_id = nonCashAccounts.value[0].id;
    }
    if (!selectedSchoolId.value && schoolList.length > 0) {
      selectedSchoolId.value = schoolList[0].id;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function loadSchoolContext(schoolId: number) {
  schoolLoading.value = true;
  batchError.value = null;
  receiptFormError.value = null;
  resetAllocationGrid();
  try {
    const [invs, rcpPage, cbPage, cbSum, unlinkedTxs, allocPage] = await Promise.all([
      fetchOpenReceivables({ counterparty_id: schoolId }),
      fetchPaymentReceipts({ counterparty_id: schoolId, per_page: 50 }),
      fetchCreditBalances({ counterparty_id: schoolId, per_page: 50 }).catch(() => ({
        data: [],
        current_page: 1,
        last_page: 1,
        per_page: 50,
        total: 0,
      })),
      fetchCounterpartyCreditSummary(schoolId).catch(() => null),
      fetchUnlinkedBankTransactionsIn().catch(() => [] as BankTransactionRecord[]),
      fetchPaymentAllocations({ page: 1, per_page: 20 }).catch(() => ({
        data: [],
        current_page: 1,
        last_page: 1,
        per_page: 20,
        total: 0,
      })),
    ]);

    openInvoices.value = invs;
    schoolReceipts.value = rcpPage.data ?? [];
    schoolCredits.value = cbPage.data ?? [];
    creditSummary.value = cbSum;
    unlinkedBankTxs.value = unlinkedTxs;
    schoolAllocations.value = (allocPage.data ?? []).filter(
      (a) =>
        invs.some((i) => i.id === a.receivable_id) ||
        schoolReceipts.value.some((r) => r.id === a.payment_receipt_id)
    );

    const previousReceiptId = activeReceiptId.value;
    if (verifiedAllocatableReceipts.value.length > 0) {
      const stillValid = verifiedAllocatableReceipts.value.find((r) => r.id === previousReceiptId);
      const chosen = stillValid ?? verifiedAllocatableReceipts.value[0];
      activeReceiptId.value = chosen.id;
      allocationDate.value = chosen.receipt_date;
      if (sourceMode.value !== 'unverified_claim') {
        sourceMode.value = 'existing_receipt';
      }
    } else {
      activeReceiptId.value = null;
      if (sourceMode.value === 'existing_receipt') {
        sourceMode.value = 'bank_tx';
      }
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    schoolLoading.value = false;
  }
}

watch(selectedSchoolId, (id) => {
  lastBatchResult.value = null;
  lastUnverifiedClaim.value = null;
  if (id) {
    loadSchoolContext(id);
  }
});

watch(activeReceipt, (rcp) => {
  if (rcp) {
    allocationDate.value = rcp.receipt_date;
  }
});

async function handleCreateReceiptFromBankTx() {
  if (!selectedSchoolId.value || !selectedBankTxId.value) {
    receiptFormError.value = 'Pilih madrasah dan mutasi bank Cash-In terverifikasi.';
    return;
  }
  creatingReceipt.value = true;
  receiptFormError.value = null;
  try {
    const res = await createPaymentReceipt({
      bank_transaction_id: selectedBankTxId.value,
      counterparty_id: selectedSchoolId.value,
    });
    notify.push(res.message, 'good');
    selectedBankTxId.value = null;
    await loadSchoolContext(selectedSchoolId.value);
    activeReceiptId.value = res.data.id;
    sourceMode.value = 'existing_receipt';
    emit('changed');
  } catch (err) {
    receiptFormError.value = extractApiError(err).message;
  } finally {
    creatingReceipt.value = false;
  }
}

async function handleCreateCashReceipt() {
  if (!selectedSchoolId.value || !cashForm.bank_account_id) {
    receiptFormError.value = 'Pilih rekening Kas Tunai (1110) dan isi nominal tunai.';
    return;
  }
  creatingReceipt.value = true;
  receiptFormError.value = null;
  try {
    const res = await createPaymentReceipt({
      bank_account_id: cashForm.bank_account_id,
      receipt_date: cashForm.receipt_date,
      amount: cashForm.amount,
      counterparty_id: selectedSchoolId.value,
      payment_method: 'cash',
      reference_number: cashForm.reference_number.trim() || null,
      description: cashForm.description.trim() || null,
    });
    notify.push(res.message, 'good');
    cashForm.amount = '0.00';
    cashForm.reference_number = '';
    cashForm.description = '';
    await loadSchoolContext(selectedSchoolId.value);
    activeReceiptId.value = res.data.id;
    sourceMode.value = 'existing_receipt';
    emit('changed');
  } catch (err) {
    receiptFormError.value = extractApiError(err).message;
  } finally {
    creatingReceipt.value = false;
  }
}

async function handleRecordUnverifiedClaim() {
  if (!selectedSchoolId.value || !claimForm.bank_account_id) {
    receiptFormError.value = 'Pilih rekening tujuan dan lengkapi nominal klaim transfer.';
    return;
  }
  creatingReceipt.value = true;
  receiptFormError.value = null;
  try {
    const res = await createPaymentReceipt({
      bank_account_id: claimForm.bank_account_id,
      receipt_date: claimForm.receipt_date,
      amount: claimForm.amount,
      counterparty_id: selectedSchoolId.value,
      payment_method: 'bank_transfer',
      reference_number: claimForm.reference_number.trim() || null,
      payer_name: claimForm.payer_name.trim() || selectedSchool.value?.name || null,
      description: claimForm.description.trim() || 'Klaim transfer menunggu verifikasi mutasi bank',
    });
    lastUnverifiedClaim.value = res.data;
    notify.push('Klaim transfer sementara dicatat (Menunggu Verifikasi Mutasi Bank).', 'good');
    claimForm.amount = '0.00';
    claimForm.reference_number = '';
    claimForm.description = '';
    await loadSchoolContext(selectedSchoolId.value);
    emit('changed');
  } catch (err) {
    receiptFormError.value = extractApiError(err).message;
  } finally {
    creatingReceipt.value = false;
  }
}

async function submitMultiAllocation() {
  if (submittingBatch.value) {
    return;
  }
  batchError.value = null;
  if (allocationValidationError.value || !activeReceipt.value || !selectedSchoolId.value) {
    batchError.value = allocationValidationError.value;
    return;
  }

  submittingBatch.value = true;
  const idempotencyKey = getOrCreateBatchIdempotencyKey(activeReceipt.value.id);
  try {
    const res = await allocateMultiPayment(
      {
        payment_receipt_id: activeReceipt.value.id,
        counterparty_id: selectedSchoolId.value,
        allocation_date: allocationDate.value,
        remaining_action: remainingReceiptCents.value > 0n ? remainingAction.value : 'keep_unallocated',
        notes: allocationNotes.value.trim() || null,
        allocations: selectedAllocationLines.value.map((l) => ({
          receivable_id: l.invoice.id,
          amount: l.amountStr,
        })),
      },
      idempotencyKey
    );
    clearDraftIdempotencyKey();
    lastBatchResult.value = res.data;
    lastUnverifiedClaim.value = null;
    notify.push(res.message, 'good');
    allocationNotes.value = '';
    await loadSchoolContext(selectedSchoolId.value);
    emit('changed');
  } catch (err) {
    batchError.value = extractApiError(err).message;
  } finally {
    submittingBatch.value = false;
  }
}

function openLinkBankModal(claim: PaymentReceiptRecord) {
  linkTargetReceipt.value = claim;
  linkBankTxId.value = null;
  linkError.value = null;
  linkModalOpen.value = true;
}

async function submitLinkBankTransaction() {
  if (!linkTargetReceipt.value || !linkBankTxId.value || !selectedSchoolId.value) {
    linkError.value = 'Pilih mutasi bank Cash-In yang cocok.';
    return;
  }
  linkSubmitting.value = true;
  linkError.value = null;
  try {
    const res = await linkReceiptBankTransaction(linkTargetReceipt.value.id, linkBankTxId.value);
    notify.push(res.message, 'good');
    linkModalOpen.value = false;
    await loadSchoolContext(selectedSchoolId.value);
    activeReceiptId.value = res.data.id;
    sourceMode.value = 'existing_receipt';
    emit('changed');
  } catch (err) {
    linkError.value = extractApiError(err).message;
  } finally {
    linkSubmitting.value = false;
  }
}

async function handleApproveCredit(cb: CreditBalanceRecord) {
  try {
    const res = await approveCreditBalance(cb.id);
    notify.push(res.message, 'good');
    if (selectedSchoolId.value) await loadSchoolContext(selectedSchoolId.value);
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  }
}

function openCreditApplyModal(cb: CreditBalanceRecord) {
  creditApplyTarget.value = cb;
  creditApplyInvoiceId.value = openInvoices.value[0]?.id ?? null;
  creditApplyAmount.value = cb.available_amount ?? cb.remaining_amount ?? cb.original_amount;
  creditApplyNotes.value = '';
  creditApplyError.value = null;
  creditApplyOpen.value = true;
}

async function submitCreditApply() {
  if (!creditApplyTarget.value || !creditApplyInvoiceId.value || !selectedSchoolId.value) {
    creditApplyError.value = 'Pilih tagihan terbuka madrasah untuk aplikasi saldo kredit.';
    return;
  }
  creditApplySubmitting.value = true;
  creditApplyError.value = null;
  try {
    const res = await applyCreditBalance({
      credit_balance_id: creditApplyTarget.value.id,
      invoice_id: creditApplyInvoiceId.value,
      amount: creditApplyAmount.value,
      notes: creditApplyNotes.value.trim() || null,
    });
    notify.push(res.message, 'good');
    creditApplyOpen.value = false;
    await loadSchoolContext(selectedSchoolId.value);
    emit('changed');
  } catch (err) {
    creditApplyError.value = extractApiError(err).message;
  } finally {
    creditApplySubmitting.value = false;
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
    if (selectedSchoolId.value) await loadSchoolContext(selectedSchoolId.value);
    emit('changed');
  } catch (err) {
    reverseError.value = extractApiError(err).message;
  } finally {
    reverseSubmitting.value = false;
  }
}

function printReceipt() {
  if (typeof window !== 'undefined' && typeof window.print === 'function') {
    window.print();
  }
}

async function copyReceiptSummary() {
  if (!lastBatchResult.value) return;
  const r = lastBatchResult.value;
  const lines = [
    'BUKTI PEMBAYARAN TERKONFIRMASI — LP MA\'ARIF NU PCNU CILACAP',
    `No. Penerimaan : ${r.payment_receipt.receipt_number}`,
    `Madrasah       : ${selectedSchool.value?.name ?? '-'}`,
    `Tanggal        : ${formatDateId(r.payment_receipt.receipt_date)}`,
    `Total Dialokasi: ${formatRupiah(r.total_allocated_amount)}`,
    ...r.allocations.map(
      (a) =>
        `- ${a.receivable?.receivable_number ?? '#' + a.receivable_id}: ${formatRupiah(a.amount)} (${a.receivable?.status === 'paid' ? 'LUNAS' : 'DIBAYAR SEBAGIAN'})`
    ),
    `Sisa Kredit 2200: ${formatRupiah(r.parked_credit_amount)}`,
    `Sisa Belum Dialokasi: ${formatRupiah(r.remaining_unallocated_amount)}`,
  ].join('\n');
  try {
    await navigator.clipboard?.writeText(lines);
    notify.push('Ringkasan bukti pembayaran disalin ke clipboard.', 'good');
  } catch {
    notify.push('Gagal menyalin otomatis. Gunakan tombol Cetak Bukti.', 'warn');
  }
}

onMounted(() => {
  loadInitialMasterData();
});
</script>

<template>
  <div class="space-y-5">
    <!-- STEP 1: SELECT MADRASAH & SUMMARY KPIs -->
    <AppCard>
      <div class="flex flex-wrap items-start justify-between gap-4 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)] flex items-center gap-2">
            <Building2 :size="18" class="text-[var(--accent)]" />
            Pusat Penerimaan Pembayaran Madrasah
          </h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Pilih madrasah, verifikasi sumber pembayaran (Mutasi Bank Cash-In atau Kas Tunai 1110), lalu alokasikan ke satu atau beberapa tagihan terbuka secara atomik.
          </p>
        </div>
        <AppButton
          variant="secondary"
          size="sm"
          :loading="loading || schoolLoading"
          @click="selectedSchoolId ? loadSchoolContext(selectedSchoolId) : loadInitialMasterData()"
        >
          <RefreshCw :size="14" />
          Segarkan
        </AppButton>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mb-4">
        <AppField v-slot="{ id }" label="Cari Madrasah (Nama / Kode / Kecamatan / BRIVA)">
          <div class="relative">
            <Search :size="15" class="absolute left-3 top-1/2 -translate-y-1/2 text-[var(--muted)]" />
            <input
              :id="id"
              v-model="schoolSearch"
              type="text"
              class="maarif-input !pl-9"
              placeholder="Ketik nama madrasah, kode, kecamatan, atau nomor BRIVA..."
            />
          </div>
        </AppField>
        <AppField v-slot="{ id }" label="Madrasah Aktif" required>
          <select :id="id" v-model="selectedSchoolId" class="maarif-input">
            <option :value="null">-- Pilih Madrasah --</option>
            <option v-for="s in filteredSchools" :key="s.id" :value="s.id">
              {{ s.name }}{{ s.code ? ` (${s.code})` : '' }}{{ s.school_profile?.district_name ? ` — ${s.school_profile.district_name}` : '' }}
            </option>
          </select>
        </AppField>
      </div>

      <div v-if="selectedSchool" class="grid grid-cols-2 md:grid-cols-4 gap-3">
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
          <p class="text-xs text-[var(--muted)]">Tagihan Terbuka ({{ schoolSummary.invoiceCount }})</p>
          <p class="font-mono-num text-sm font-bold text-[var(--ink)] mt-1">
            {{ formatRupiah(schoolSummary.totalOriginal) }}
          </p>
        </div>
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
          <p class="text-xs text-[var(--muted)]">Sudah Dibayar</p>
          <p class="font-mono-num text-sm font-bold text-[var(--good)] mt-1">
            {{ formatRupiah(schoolSummary.totalPaid) }}
          </p>
        </div>
        <div class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3">
          <p class="text-xs font-semibold text-[var(--accent)]">Sisa Piutang Terbuka</p>
          <p class="font-mono-num text-sm font-bold text-[var(--ink)] mt-1">
            {{ formatRupiah(schoolSummary.totalOutstanding) }}
          </p>
        </div>
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
          <p class="text-xs text-[var(--muted)]">Saldo Kredit / Titipan (2200)</p>
          <p class="font-mono-num text-sm font-bold text-[var(--credit-text)] mt-1">
            {{ formatRupiah(schoolSummary.availableCredit) }}
          </p>
        </div>
      </div>
    </AppCard>

    <template v-if="selectedSchool">
      <!-- CONFIRMATION RECEIPT BANNER (Confirmed vs Temporary Claim) -->
      <AppCard
        v-if="lastBatchResult"
        class="border-[var(--good)]/40 bg-[var(--good-soft)]/30"
      >
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <div class="flex items-center gap-2">
              <CheckCircle2 :size="18" class="text-[var(--good)]" />
              <h3 class="text-sm font-bold text-[var(--ink)]">
                Bukti Pembayaran Terkonfirmasi — {{ lastBatchResult.payment_receipt.receipt_number }}
              </h3>
              <StatusPill tone="good">TERKONFIRMASI</StatusPill>
            </div>
            <p class="text-xs text-[var(--ink-2)] mt-1">
              {{ selectedSchool.name }} · {{ formatDateId(lastBatchResult.payment_receipt.receipt_date) }} ·
              Total dialokasikan: <strong class="font-mono-num">{{ formatRupiah(lastBatchResult.total_allocated_amount) }}</strong>
              <span v-if="parseMoneyToCents(lastBatchResult.parked_credit_amount) > 0n">
                · Saldo Kredit 2200: <strong class="font-mono-num">{{ formatRupiah(lastBatchResult.parked_credit_amount) }}</strong>
              </span>
              <span v-if="parseMoneyToCents(lastBatchResult.remaining_unallocated_amount) > 0n">
                · Sisa Belum Dialokasi: <strong class="font-mono-num">{{ formatRupiah(lastBatchResult.remaining_unallocated_amount) }}</strong>
              </span>
            </p>
            <ul class="mt-2 space-y-1 text-xs">
              <li v-for="alloc in lastBatchResult.allocations" :key="alloc.id" class="font-mono-num">
                {{ alloc.receivable?.receivable_number ?? `Invoice #${alloc.receivable_id}` }}:
                <strong>{{ formatRupiah(alloc.amount) }}</strong>
                —
                <span class="font-sans font-semibold">
                  {{ alloc.receivable?.status === 'paid' ? 'LUNAS' : 'DIBAYAR SEBAGIAN' }}
                </span>
              </li>
            </ul>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <AppButton variant="secondary" size="sm" @click="copyReceiptSummary">
              <Copy :size="14" />
              Salin Ringkasan
            </AppButton>
            <AppButton variant="primary" size="sm" @click="printReceipt">
              <Printer :size="14" />
              Cetak Bukti
            </AppButton>
            <AppButton
              variant="ghost"
              size="sm"
              @click="
                lastBatchResult = null;
                resetAllocationGrid();
              "
            >
              Transaksi Baru
            </AppButton>
          </div>
        </div>
      </AppCard>

      <AppCard
        v-if="lastUnverifiedClaim"
        class="border-[var(--warn)]/40 bg-[var(--warn-soft)]/30"
      >
        <div class="flex items-start gap-2.5 text-xs">
          <AlertTriangle :size="18" class="text-[var(--warn)] shrink-0 mt-0.5" />
          <div>
            <p class="font-bold text-[var(--ink)]">
              Bukti Penerimaan Sementara (BELUM TERKONFIRMASI) — {{ lastUnverifiedClaim.receipt_number }}
            </p>
            <p class="text-[var(--ink-2)] mt-0.5">
              Klaim transfer sebesar <strong class="font-mono-num">{{ formatRupiah(lastUnverifiedClaim.amount) }}</strong>
              telah masuk antrean <strong>Menunggu Verifikasi Mutasi</strong>. Tagihan belum berstatus LUNAS sampai mutasi bank Cash-In yang sah dihubungkan.
            </p>
          </div>
        </div>
      </AppCard>

      <!-- STEP 2: PAYMENT SOURCE & RECEIPT SELECTION (DEC-P214-02) -->
      <AppCard v-if="canOperate">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
          <div>
            <h3 class="text-sm font-semibold text-[var(--ink)] flex items-center gap-2">
              <Wallet :size="16" class="text-[var(--accent)]" />
              Langkah 2 — Sumber Dana Penerimaan Pembayaran
            </h3>
            <p class="text-xs text-[var(--muted)] mt-0.5">
              Transfer bank wajib berasal dari mutasi bank Cash-In terverifikasi. Pembayaran tunai dicatat pada Kas Tunai (1110).
            </p>
          </div>
        </div>

        <div class="flex flex-wrap gap-2 mb-4">
          <AppButton
            size="sm"
            :variant="sourceMode === 'existing_receipt' ? 'primary' : 'secondary'"
            @click="sourceMode = 'existing_receipt'"
          >
            Bukti Siap Alokasi ({{ verifiedAllocatableReceipts.length }})
          </AppButton>
          <AppButton
            size="sm"
            :variant="sourceMode === 'bank_tx' ? 'primary' : 'secondary'"
            @click="sourceMode = 'bank_tx'"
          >
            Dari Mutasi Bank Cash-In ({{ unlinkedBankTxs.length }})
          </AppButton>
          <AppButton
            size="sm"
            :variant="sourceMode === 'cash' ? 'primary' : 'secondary'"
            @click="sourceMode = 'cash'"
          >
            Pembayaran Tunai (Kas 1110)
          </AppButton>
          <AppButton
            size="sm"
            :variant="sourceMode === 'unverified_claim' ? 'gold' : 'ghost'"
            @click="sourceMode = 'unverified_claim'"
          >
            Catat Klaim Transfer Sementara
          </AppButton>
        </div>

        <div v-if="receiptFormError" role="alert" class="mb-3 rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ receiptFormError }}
        </div>

        <!-- Mode A: Existing Verified Unallocated Receipt -->
        <div v-if="sourceMode === 'existing_receipt'" class="space-y-3">
          <div v-if="verifiedAllocatableReceipts.length === 0" class="rounded-xl border border-dashed border-[var(--line)] p-4 text-xs text-[var(--muted)]">
            Belum ada bukti penerimaan terverifikasi yang memiliki sisa dana untuk madrasah ini. Pilih tab <strong>Dari Mutasi Bank Cash-In</strong> atau <strong>Pembayaran Tunai (Kas 1110)</strong>.
          </div>
          <AppField v-else v-slot="{ id }" label="Pilih Bukti Penerimaan Terverifikasi" required>
            <select :id="id" v-model="activeReceiptId" class="maarif-input">
              <option :value="null">-- Pilih Bukti Penerimaan --</option>
              <option v-for="r in verifiedAllocatableReceipts" :key="r.id" :value="r.id">
                {{ r.receipt_number }} | {{ formatDateId(r.receipt_date) }} | {{ r.payment_method === 'cash' ? 'Tunai' : 'Transfer Bank' }} | Sisa {{ formatRupiah(r.unallocated_amount) }}
              </option>
            </select>
          </AppField>
        </div>

        <!-- Mode B: Link Verified Cash-In BankTransaction -->
        <div v-else-if="sourceMode === 'bank_tx'" class="space-y-3">
          <AppField v-slot="{ id }" label="Pilih Mutasi Bank Cash-In Belum Terpakai" required>
            <select :id="id" v-model="selectedBankTxId" class="maarif-input">
              <option :value="null">-- Pilih Mutasi Bank Masuk Terverifikasi --</option>
              <option v-for="tx in unlinkedBankTxs" :key="tx.id" :value="tx.id">
                {{ formatDateId(tx.transaction_date) }} | {{ formatRupiah(tx.amount) }} | {{ tx.reference_number ?? tx.description }}
              </option>
            </select>
          </AppField>
          <div class="flex justify-end">
            <AppButton
              variant="primary"
              size="sm"
              :loading="creatingReceipt"
              :disabled="!selectedBankTxId"
              @click="handleCreateReceiptFromBankTx"
            >
              Gunakan Mutasi Bank Ini untuk Alokasi
            </AppButton>
          </div>
        </div>

        <!-- Mode C: Cash Payment (Kas Tunai 1110) -->
        <div v-else-if="sourceMode === 'cash'" class="space-y-3">
          <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
            <AppField v-slot="{ id }" label="Rekening Kas Tunai (1110)" required>
              <select :id="id" v-model="cashForm.bank_account_id" class="maarif-input">
                <option v-for="b in cashAccounts" :key="b.id" :value="b.id">
                  {{ b.account_name }} ({{ b.account_number }})
                </option>
              </select>
            </AppField>
            <AppField v-slot="{ id }" label="Tanggal Terima Tunai" required>
              <input :id="id" v-model="cashForm.receipt_date" type="date" class="maarif-input" />
            </AppField>
            <AppField v-slot="{ id }" label="Nominal Tunai (Rp)" required>
              <input :id="id" v-model="cashForm.amount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
            </AppField>
          </div>
          <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
            <AppField v-slot="{ id }" label="Nomor Kuitansi Kas">
              <input :id="id" v-model="cashForm.reference_number" type="text" class="maarif-input" placeholder="KWT-2026-..." />
            </AppField>
            <AppField v-slot="{ id }" label="Keterangan">
              <input :id="id" v-model="cashForm.description" type="text" class="maarif-input" placeholder="Setoran tunai di kantor" />
            </AppField>
          </div>
          <div class="flex justify-end">
            <AppButton variant="primary" size="sm" :loading="creatingReceipt" @click="handleCreateCashReceipt">
              Catat Penerimaan Tunai &amp; Siapkan Alokasi
            </AppButton>
          </div>
        </div>

        <!-- Mode D: Unverified Bank Transfer Claim (DEC-P214-02) -->
        <div v-else class="space-y-3">
          <div class="rounded-xl border border-[var(--warn)]/40 bg-[var(--warn-soft)]/30 p-3 text-xs text-[var(--ink-2)] flex items-start gap-2">
            <ShieldAlert :size="16" class="text-[var(--warn)] shrink-0 mt-0.5" />
            <span>
              <strong>Aturan Verifikasi Bank (DEC-P214-02):</strong> Bukti transfer yang belum cocok dengan mutasi bank akan disimpan dengan status
              <strong>Menunggu Verifikasi Mutasi</strong> dan <strong>tidak dapat mengalokasikan atau melunasi tagihan</strong> sampai dihubungkan ke mutasi bank Cash-In resmi.
            </span>
          </div>
          <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
            <AppField v-slot="{ id }" label="Rekening Tujuan" required>
              <select :id="id" v-model="claimForm.bank_account_id" class="maarif-input">
                <option v-for="b in nonCashAccounts" :key="b.id" :value="b.id">
                  {{ b.account_name }} ({{ b.account_number }})
                </option>
              </select>
            </AppField>
            <AppField v-slot="{ id }" label="Tanggal Klaim Transfer" required>
              <input :id="id" v-model="claimForm.receipt_date" type="date" class="maarif-input" />
            </AppField>
            <AppField v-slot="{ id }" label="Nominal Klaim (Rp)" required>
              <input :id="id" v-model="claimForm.amount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
            </AppField>
          </div>
          <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
            <AppField v-slot="{ id }" label="Nomor Referensi Bukti Transfer">
              <input :id="id" v-model="claimForm.reference_number" type="text" class="maarif-input" placeholder="No. ref dari struk/WA madrasah" />
            </AppField>
            <AppField v-slot="{ id }" label="Catatan Klaim">
              <input :id="id" v-model="claimForm.description" type="text" class="maarif-input" placeholder="Menunggu mutasi rekening koran" />
            </AppField>
          </div>
          <div class="flex justify-end">
            <AppButton variant="gold" size="sm" :loading="creatingReceipt" @click="handleRecordUnverifiedClaim">
              Simpan Klaim Sementara (Menunggu Verifikasi)
            </AppButton>
          </div>
        </div>
      </AppCard>

      <!-- STEP 3: MULTI-INVOICE ALLOCATION GRID & STEP 4: CONFIRMATION -->
      <AppCard>
        <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
          <div>
            <h3 class="text-sm font-semibold text-[var(--ink)]">
              Langkah 3 — Alokasi Multi-Tagihan Terbuka (Termasuk Dibayar Sebagian)
            </h3>
            <p class="text-xs text-[var(--muted)] mt-0.5">
              Centang satu atau beberapa tagihan dan tentukan nominal alokasi masing-masing secara eksplisit. Semua tagihan dalam satu batch diposting atomik (all-or-nothing).
            </p>
          </div>
          <div v-if="activeReceipt" class="text-xs rounded-lg border border-[var(--accent)]/30 bg-[var(--accent-soft)] px-3 py-1.5">
            Sumber Aktif: <strong class="font-mono-num">{{ activeReceipt.receipt_number }}</strong> ·
            Dana Tersedia: <strong class="font-mono-num">{{ formatRupiah(activeReceipt.unallocated_amount) }}</strong>
          </div>
        </div>

        <div v-if="openInvoices.length === 0" class="rounded-xl border border-dashed border-[var(--line)] p-5 text-center text-xs text-[var(--muted)]">
          Seluruh tagihan untuk {{ selectedSchool.name }} sudah lunas atau belum ada tagihan terbuka.
        </div>

        <div v-else class="overflow-x-auto">
          <table class="w-full text-xs border-collapse" aria-label="Tabel alokasi multi-tagihan madrasah">
            <thead>
              <tr class="border-b border-[var(--line)] text-left text-[var(--muted)]">
                <th class="py-2 pr-2 w-8">Pilih</th>
                <th class="py-2 pr-3">Tagihan &amp; Program</th>
                <th class="py-2 pr-3">Jatuh Tempo</th>
                <th class="py-2 pr-3 text-right">Nilai Awal</th>
                <th class="py-2 pr-3 text-right">Sudah Dibayar</th>
                <th class="py-2 pr-3 text-right">Sisa Tagihan</th>
                <th class="py-2 pr-3">Status</th>
                <th class="py-2 pr-3 text-right w-44">Alokasi (Rp)</th>
                <th class="py-2 text-right">Sisa Sesudah</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="inv in openInvoices"
                :key="inv.id"
                class="border-b border-[var(--line)]/60 hover:bg-[var(--card-2)]/60"
              >
                <td class="py-2.5 pr-2">
                  <input
                    :checked="!!selectedInvoiceMap[inv.id]"
                    type="checkbox"
                    :aria-label="`Pilih tagihan ${inv.receivable_number}`"
                    @change="toggleInvoiceSelection(inv, ($event.target as HTMLInputElement).checked)"
                  />
                </td>
                <td class="py-2.5 pr-3">
                  <p class="font-mono-num font-semibold text-[var(--ink)]">{{ inv.receivable_number }}</p>
                  <p class="text-[var(--ink-2)]">{{ invoiceDisplayProduct(inv) }}</p>
                  <p v-if="inv.billing_period" class="text-[11px] text-[var(--muted)]">Periode {{ inv.billing_period }}</p>
                </td>
                <td class="py-2.5 pr-3 whitespace-nowrap">{{ formatDateId(inv.due_date) }}</td>
                <td class="py-2.5 pr-3 text-right font-mono-num">{{ formatRupiah(inv.original_amount) }}</td>
                <td class="py-2.5 pr-3 text-right font-mono-num text-[var(--good)]">{{ formatRupiah(paidAmountForInvoice(inv)) }}</td>
                <td class="py-2.5 pr-3 text-right font-mono-num font-semibold text-[var(--ink)]">
                  {{ formatRupiah(inv.outstanding_amount) }}
                </td>
                <td class="py-2.5 pr-3">
                  <StatusPill :tone="invoiceStatusBadge(inv).tone">{{ invoiceStatusBadge(inv).label }}</StatusPill>
                </td>
                <td class="py-2.5 pr-3">
                  <div class="flex items-center justify-end gap-1">
                    <input
                      v-model="allocationAmountMap[inv.id]"
                      type="text"
                      inputmode="decimal"
                      :disabled="!selectedInvoiceMap[inv.id]"
                      :aria-label="`Nominal alokasi ${inv.receivable_number}`"
                      class="maarif-input !py-1 !px-2 font-mono-num text-right w-28"
                      placeholder="0.00"
                    />
                    <AppButton
                      type="button"
                      variant="ghost"
                      size="sm"
                      :disabled="!activeReceipt"
                      @click="fillFullRemaining(inv)"
                    >
                      Lunasi Sisa
                    </AppButton>
                  </div>
                </td>
                <td class="py-2.5 text-right font-mono-num font-semibold">
                  {{ formatRupiah(afterBalanceForInvoice(inv)) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- LIVE SUMMARY & REMAINING EXCLUSIVITY -->
        <div v-if="openInvoices.length > 0" class="mt-4 rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-4 space-y-3">
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
            <div>
              <p class="text-[var(--muted)]">Dana Penerimaan Tersedia</p>
              <p class="font-mono-num text-sm font-bold text-[var(--ink)]">
                {{ formatRupiah(centsToDecimalString(availableReceiptCents)) }}
              </p>
            </div>
            <div>
              <p class="text-[var(--muted)]">Total Dialokasikan ({{ selectedAllocationLines.length }} Tagihan)</p>
              <p class="font-mono-num text-sm font-bold text-[var(--accent)]">
                {{ formatRupiah(centsToDecimalString(totalAllocatedCents)) }}
              </p>
            </div>
            <div>
              <p class="text-[var(--muted)]">Sisa Dana Setelah Alokasi</p>
              <p
                class="font-mono-num text-sm font-bold"
                :class="remainingReceiptCents < 0n ? 'text-[var(--bad)]' : 'text-[var(--good)]'"
              >
                {{ formatRupiah(centsToDecimalString(remainingReceiptCents)) }}
              </p>
            </div>
          </div>

          <div
            v-if="activeReceipt && remainingReceiptCents > 0n && selectedAllocationLines.length > 0"
            class="rounded-xl border border-[var(--line)] bg-[var(--card)] p-3 space-y-2 text-xs"
          >
            <p class="font-semibold text-[var(--ink)]">
              Penanganan Sisa Dana {{ formatRupiah(centsToDecimalString(remainingReceiptCents)) }} (Eksklusif — Tidak Ganda)
            </p>
            <div class="flex flex-col sm:flex-row gap-3">
              <label class="flex items-center gap-2 cursor-pointer">
                <input v-model="remainingAction" type="radio" value="keep_unallocated" />
                <span>Biarkan di Bukti Penerimaan (Belum Dialokasikan)</span>
              </label>
              <label class="flex items-center gap-2 cursor-pointer">
                <input v-model="remainingAction" type="radio" value="park_as_credit" />
                <span>Parkir ke Saldo Kredit / Titipan Madrasah (Akun 2200)</span>
              </label>
            </div>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
            <AppField v-slot="{ id }" label="Tanggal Alokasi" required>
              <input :id="id" v-model="allocationDate" type="date" class="maarif-input" />
            </AppField>
            <AppField v-slot="{ id }" label="Catatan Alokasi">
              <input :id="id" v-model="allocationNotes" type="text" class="maarif-input" placeholder="Pembayaran tagihan madrasah..." />
            </AppField>
          </div>

          <div
            v-if="makerCheckerViolation"
            role="alert"
            class="rounded-xl bg-[var(--warn-soft)] p-3 text-xs text-[var(--ink)] flex items-start gap-2"
          >
            <ShieldAlert :size="16" class="text-[var(--warn)] shrink-0 mt-0.5" />
            <span>
              <strong>Maker-Checker (DEC-002):</strong> Bukti penerimaan ini dicatat oleh akun Anda sendiri.
              Minta Checker / Approver lain untuk melakukan konfirmasi &amp; posting alokasi.
            </span>
          </div>

          <div v-if="batchError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
            {{ batchError }}
          </div>

          <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
            <p v-if="allocationValidationError && !makerCheckerViolation" class="text-xs text-[var(--muted)]">
              {{ allocationValidationError }}
            </p>
            <span v-else class="text-xs text-[var(--good)] font-medium">
              Siap diposting secara atomik melalui Single Accounting Core.
            </span>
            <AppButton
              v-if="canAllocate"
              variant="primary"
              :loading="submittingBatch"
              :disabled="!!allocationValidationError"
              @click="submitMultiAllocation"
            >
              <CheckCircle2 :size="15" />
              Konfirmasi &amp; Posting Alokasi
            </AppButton>
          </div>
        </div>
      </AppCard>

      <!-- SEPARATE SECTION: CREDIT BALANCE (ACCOUNT 2200) — NEVER CREATES PAYMENT RECEIPT -->
      <AppCard v-if="schoolCredits.length > 0">
        <h3 class="text-sm font-semibold text-[var(--ink)] mb-1">
          Saldo Kredit / Titipan Madrasah (Akun 2200)
        </h3>
        <p class="text-xs text-[var(--muted)] mb-3">
          Penggunaan saldo kredit memposting reklasifikasi <code>Dr 2200 / Cr 1210</code> tanpa mendebit kas/bank ulang dan tanpa membuat bukti penerimaan baru.
        </p>
        <div class="space-y-2">
          <div
            v-for="cb in schoolCredits"
            :key="cb.id"
            class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 flex flex-wrap items-center justify-between gap-3 text-xs"
          >
            <div>
              <p class="font-semibold text-[var(--ink)]">
                {{ cb.credit_type }} · Tersedia <span class="font-mono-num">{{ formatRupiah(cb.available_amount ?? cb.original_amount) }}</span>
              </p>
              <p class="text-[var(--muted)]">
                {{ cb.approved_by ? 'Sudah disetujui Checker' : 'Menunggu persetujuan Checker (DEC-002)' }}
              </p>
            </div>
            <div class="flex items-center gap-2">
              <AppButton
                v-if="canApproveCredit && cb.approved_by == null && cb.status === 'available'"
                variant="primary"
                size="sm"
                :disabled="!canApproveRecord('journal.approve', cb.created_by).allowed"
                :title="canApproveRecord('journal.approve', cb.created_by).reason ?? undefined"
                @click="handleApproveCredit(cb)"
              >
                Setujui Kredit
              </AppButton>
              <AppButton
                v-if="canApproveCredit && cb.approved_by != null && (cb.status === 'available' || cb.status === 'partially_applied')"
                variant="secondary"
                size="sm"
                :disabled="openInvoices.length === 0"
                @click="openCreditApplyModal(cb)"
              >
                <Send :size="14" />
                Gunakan ke Tagihan
              </AppButton>
            </div>
          </div>
        </div>
      </AppCard>

      <!-- EXCEPTION QUEUE: UNVERIFIED TRANSFER CLAIMS + RECENT ALLOCATION HISTORY -->
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <AppCard v-if="unverifiedTransferClaims.length > 0">
          <h3 class="text-sm font-semibold text-[var(--ink)] mb-1">
            Antrean Klaim Transfer Menunggu Verifikasi Mutasi
          </h3>
          <p class="text-xs text-[var(--muted)] mb-3">
            Hubungkan ke mutasi bank Cash-In yang sah sebelum dapat digunakan untuk melunasi tagihan.
          </p>
          <div class="space-y-2">
            <div
              v-for="claim in unverifiedTransferClaims"
              :key="claim.id"
              class="rounded-xl border border-[var(--warn)]/40 bg-[var(--warn-soft)]/20 p-3 flex flex-wrap items-center justify-between gap-2 text-xs"
            >
              <div>
                <p class="font-mono-num font-semibold">{{ claim.receipt_number }} · {{ formatRupiah(claim.amount) }}</p>
                <p class="text-[var(--muted)]">{{ formatDateId(claim.receipt_date) }} · Ref: {{ claim.reference_number ?? '-' }}</p>
              </div>
              <AppButton v-if="canOperate" variant="gold" size="sm" @click="openLinkBankModal(claim)">
                <Link2 :size="14" />
                Hubungkan Mutasi Bank
              </AppButton>
            </div>
          </div>
        </AppCard>

        <AppCard v-if="schoolAllocations.length > 0">
          <h3 class="text-sm font-semibold text-[var(--ink)] mb-2">Riwayat Alokasi Terbaru Madrasah</h3>
          <div class="space-y-2">
            <div
              v-for="alloc in schoolAllocations.slice(0, 6)"
              :key="alloc.id"
              class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 flex flex-wrap items-center justify-between gap-2 text-xs"
            >
              <div>
                <p class="font-mono-num font-semibold">
                  {{ alloc.receivable?.receivable_number ?? `Invoice #${alloc.receivable_id}` }} · {{ formatRupiah(alloc.amount ?? alloc.allocated_amount ?? '0.00') }}
                </p>
                <p class="text-[var(--muted)]">
                  {{ formatDateId(alloc.allocation_date) }} · {{ alloc.payment_receipt?.receipt_number ?? 'Saldo Kredit 2200' }}
                </p>
              </div>
              <div class="flex items-center gap-2">
                <StatusPill :tone="alloc.status === 'reversed' ? 'neutral' : 'good'">
                  {{ alloc.status === 'reversed' ? 'Reversed' : 'Teralokasi' }}
                </StatusPill>
                <AppButton
                  v-if="canReverse && alloc.status !== 'reversed'"
                  variant="ghost"
                  size="sm"
                  @click="openReverseDialog(alloc)"
                >
                  <RotateCcw :size="14" />
                  Reverse
                </AppButton>
              </div>
            </div>
          </div>
        </AppCard>
      </div>
    </template>

    <!-- MODAL: LINK UNVERIFIED TRANSFER CLAIM TO VERIFIED BANK TRANSACTION -->
    <AppModal
      :open="linkModalOpen"
      title="Hubungkan Klaim Transfer ke Mutasi Bank Cash-In"
      :subtitle="linkTargetReceipt ? `${linkTargetReceipt.receipt_number} (${formatRupiah(linkTargetReceipt.amount)})` : undefined"
      @close="linkModalOpen = false"
    >
      <div class="space-y-3">
        <div v-if="linkError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ linkError }}
        </div>
        <p class="text-xs text-[var(--muted)]">
          Mutasi bank Cash-In yang dipilih harus milik madrasah, rekening, dan nominal yang persis sama dengan klaim transfer (DEC-P214R-01 &amp; DEC-P214R-02).
        </p>
        <AppField v-slot="{ id }" label="Pilih Mutasi Bank Cash-In Terverifikasi" required>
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
        <AppButton variant="primary" :loading="linkSubmitting" @click="submitLinkBankTransaction">
          Verifikasi &amp; Hubungkan
        </AppButton>
      </template>
    </AppModal>

    <!-- MODAL: APPLY CREDIT BALANCE (ACCOUNT 2200) TO SAME-MADRASAH OPEN INVOICE -->
    <AppModal
      :open="creditApplyOpen"
      title="Gunakan Saldo Kredit (Akun 2200) ke Tagihan"
      @close="creditApplyOpen = false"
    >
      <div class="space-y-3">
        <div v-if="creditApplyError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ creditApplyError }}
        </div>
        <AppField v-slot="{ id }" label="Tagihan Terbuka Madrasah" required>
          <select :id="id" v-model="creditApplyInvoiceId" class="maarif-input">
            <option :value="null">-- Pilih Tagihan --</option>
            <option v-for="inv in openInvoices" :key="inv.id" :value="inv.id">
              {{ inv.receivable_number }} — Sisa {{ formatRupiah(inv.outstanding_amount) }}
            </option>
          </select>
        </AppField>
        <AppField v-slot="{ id }" label="Nominal Aplikasi Kredit (Rp)" required>
          <input :id="id" v-model="creditApplyAmount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
        </AppField>
        <AppField v-slot="{ id }" label="Catatan">
          <input :id="id" v-model="creditApplyNotes" type="text" class="maarif-input" />
        </AppField>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="creditApplySubmitting" @click="submitCreditApply">
          Terapkan Saldo Kredit
        </AppButton>
      </template>
    </AppModal>

    <!-- MANDATORY CONFIRM DIALOG FOR REVERSAL (>= 10 CHARS REASON) -->
    <ConfirmDialog
      :open="reverseDialogOpen"
      title="Konfirmasi Pembalikan (Reversal) Alokasi Pembayaran"
      :message="reverseTarget ? `Anda akan membalik alokasi ${reverseTarget.receivable?.receivable_number ?? '#' + reverseTarget.receivable_id} sebesar ${formatRupiah(reverseTarget.amount ?? reverseTarget.allocated_amount ?? '0.00')}. Jurnal pembalik akan diposting, sisa piutang tagihan akan terbuka kembali, dan hak alokasi belum cair akan terkunci kembali.` : ''"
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
