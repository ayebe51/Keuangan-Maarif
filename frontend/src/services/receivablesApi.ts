import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import type {
  AgingReportResponse,
  AllocateMultiPaymentPayload,
  AllocateMultiPaymentResult,
  BillingTypeRecord,
  CatalogProductRecord,
  CounterpartyCreditSummary,
  CreditBalancePage,
  CreditBalanceRecord,
  PaymentAllocationPage,
  PaymentAllocationRecord,
  PaymentReceiptPage,
  PaymentReceiptRecord,
  ReceivablePage,
  ReceivableReconciliationReport,
  ReceivableRecord,
  ReceivableWaiverRecord,
  TariffComponentRecord,
  TariffVersionRecord,
} from '@/types/receivables';
import type { BankTransactionRecord, PaginatedResponse } from '@/types/transactions';

export async function fetchCatalogProducts(params?: {
  billing_type_id?: number;
  unit_measure?: string;
  product_group?: string;
  is_active?: boolean;
  search?: string;
}): Promise<CatalogProductRecord[]> {
  const { data } = await apiClient.get<{ data: CatalogProductRecord[] }>(API_ENDPOINTS.catalogProducts.index, {
    params,
  });
  return data.data ?? [];
}

export async function createCatalogProduct(payload: {
  code: string;
  name: string;
  billing_type_id: number;
  default_program_id?: number | null;
  unit_measure: string;
  school_level_scope?: string;
  product_group?: string;
  description?: string | null;
  is_active?: boolean;
}): Promise<{ message: string; data: CatalogProductRecord }> {
  const { data } = await apiClient.post<{ message: string; data: CatalogProductRecord }>(
    API_ENDPOINTS.catalogProducts.store,
    payload
  );
  return data;
}

export async function updateCatalogProduct(
  id: number,
  payload: Partial<{
    code: string;
    name: string;
    billing_type_id: number;
    default_program_id: number | null;
    unit_measure: string;
    school_level_scope: string;
    product_group: string;
    description: string | null;
    is_active: boolean;
  }>
): Promise<{ message: string; data: CatalogProductRecord }> {
  const { data } = await apiClient.put<{ message: string; data: CatalogProductRecord }>(
    API_ENDPOINTS.catalogProducts.update(id),
    payload
  );
  return data;
}

export async function toggleCatalogProductActive(
  id: number
): Promise<{ message: string; data: CatalogProductRecord }> {
  const { data } = await apiClient.post<{ message: string; data: CatalogProductRecord }>(
    API_ENDPOINTS.catalogProducts.toggleActive(id),
    {}
  );
  return data;
}

export async function fetchBillingTypes(params?: { is_active?: boolean }): Promise<BillingTypeRecord[]> {
  const { data } = await apiClient.get<{ data: BillingTypeRecord[] }>(API_ENDPOINTS.billingTypes.index, {
    params,
  });
  return data.data ?? [];
}

export async function createBillingType(payload: {
  code: string;
  name: string;
  category: string;
  billing_cycle: string;
  target_account_id: number;
  receivable_account_id: number;
  default_program_id?: number | null;
  description?: string | null;
}): Promise<{ message: string; data: BillingTypeRecord }> {
  const { data } = await apiClient.post<{ message: string; data: BillingTypeRecord }>(
    API_ENDPOINTS.billingTypes.store,
    payload
  );
  return data;
}

export async function toggleBillingTypeActive(id: number): Promise<{ message: string; data: BillingTypeRecord }> {
  const { data } = await apiClient.post<{ message: string; data: BillingTypeRecord }>(
    API_ENDPOINTS.billingTypes.toggleActive(id),
    {}
  );
  return data;
}

export async function fetchTariffs(params?: {
  billing_type_id?: number;
  catalog_product_id?: number;
  grade_band?: string;
  counterparty_id?: number;
  status?: string;
}): Promise<TariffVersionRecord[]> {
  const { data } = await apiClient.get<{ data: TariffVersionRecord[] | { data: TariffVersionRecord[] } }>(
    API_ENDPOINTS.tariffs.index,
    { params }
  );
  return Array.isArray(data.data) ? data.data : data.data?.data ?? [];
}

export async function createTariff(payload: {
  billing_type_id: number;
  catalog_product_id?: number | null;
  unit_measure?: string | null;
  school_level?: string | null;
  affiliation_status?: string | null;
  grade_band?: string | null;
  counterparty_id?: number | null;
  program_id?: number | null;
  amount: string;
  effective_from: string;
  effective_to?: string | null;
  sk_reference?: string | null;
  description?: string | null;
  components?: TariffComponentRecord[];
}): Promise<{ message: string; data: TariffVersionRecord }> {
  const { data } = await apiClient.post<{ message: string; data: TariffVersionRecord }>(
    API_ENDPOINTS.tariffs.store,
    payload
  );
  return data;
}

export async function resolveApplicableTariff(params: {
  billing_type_id: number;
  school_level: string;
  date: string;
  affiliation_status?: string;
  catalog_product_id?: number;
  grade_band?: string;
  counterparty_id?: number;
  unit_measure?: string;
}): Promise<TariffVersionRecord> {
  const { data } = await apiClient.get<{ data: TariffVersionRecord }>(API_ENDPOINTS.tariffs.resolve, { params });
  return data.data;
}

export async function transitionTariff(
  id: number,
  action: 'submit' | 'approve' | 'activate' | 'expire' | 'cancel',
  body?: Record<string, unknown>
): Promise<{ message: string; data: TariffVersionRecord }> {
  const endpointFn = API_ENDPOINTS.tariffs[action];
  const { data } = await apiClient.post<{ message: string; data: TariffVersionRecord }>(
    endpointFn(id),
    body ?? {}
  );
  return data;
}

export async function fetchReceivables(params?: {
  page?: number;
  per_page?: number;
  status?: string;
  statuses?: string;
  open_only?: boolean;
  counterparty_id?: number;
  search?: string;
}): Promise<ReceivablePage> {
  const { data } = await apiClient.get<{ data: ReceivablePage | ReceivableRecord[] }>(
    API_ENDPOINTS.receivables.index,
    { params: { per_page: 20, ...params } }
  );
  if (Array.isArray(data.data)) {
    return {
      data: data.data,
      current_page: 1,
      last_page: 1,
      per_page: data.data.length || 20,
      total: data.data.length,
    };
  }
  return data.data;
}

export async function fetchOpenReceivables(params?: {
  counterparty_id?: number;
  search?: string;
  per_page?: number;
}): Promise<ReceivableRecord[]> {
  const page = await fetchReceivables({ open_only: true, per_page: 100, ...params });
  return page.data ?? [];
}

export async function fetchReceivableDetail(id: number): Promise<ReceivableRecord> {
  const { data } = await apiClient.get<{ data: ReceivableRecord }>(API_ENDPOINTS.receivables.show(id));
  return data.data;
}

export async function createReceivable(payload: {
  counterparty_id: number;
  receivable_type?: string;
  billing_period?: string | null;
  issue_date: string;
  due_date: string;
  description?: string | null;
  discount_amount?: string | null;
  items: Array<{
    billing_type_id: number;
    tariff_version_id?: number | null;
    item_name: string;
    quantity: number;
    unit_price: string;
  }>;
}): Promise<{ message: string; data: ReceivableRecord }> {
  const { data } = await apiClient.post<{ message: string; data: ReceivableRecord }>(
    API_ENDPOINTS.receivables.store,
    payload
  );
  return data;
}

export async function transitionReceivable(
  id: number,
  action: 'submit' | 'approve' | 'issue' | 'cancel',
  body?: Record<string, unknown>
): Promise<{ message: string; data: ReceivableRecord }> {
  const { data } = await apiClient.post<{ message: string; data: ReceivableRecord }>(
    API_ENDPOINTS.receivables[action](id),
    body ?? {}
  );
  return data;
}

export async function fetchReceivableWaivers(receivableId: number): Promise<ReceivableWaiverRecord[]> {
  const { data } = await apiClient.get<{ data: ReceivableWaiverRecord[] }>(
    API_ENDPOINTS.receivables.waivers(receivableId)
  );
  return data.data ?? [];
}

export async function proposeReceivableWaiver(
  receivableId: number,
  payload: {
    waiver_amount: string;
    waiver_reason: string;
    legal_basis_document: string;
    waiver_date?: string | null;
  }
): Promise<{ message: string; data: ReceivableWaiverRecord }> {
  const { data } = await apiClient.post<{ message: string; data: ReceivableWaiverRecord }>(
    API_ENDPOINTS.receivables.waivers(receivableId),
    payload
  );
  return data;
}

export async function approveOrRejectWaiver(
  waiverId: number,
  action: 'approve' | 'reject',
  body?: Record<string, unknown>
): Promise<{ message: string; data: ReceivableWaiverRecord }> {
  const { data } = await apiClient.post<{ message: string; data: ReceivableWaiverRecord }>(
    API_ENDPOINTS.receivableWaivers[action](waiverId),
    body ?? {}
  );
  return data;
}

export async function fetchPaymentReceipts(params?: {
  page?: number;
  per_page?: number;
  status?: string;
  counterparty_id?: number;
}): Promise<PaymentReceiptPage> {
  const { data } = await apiClient.get<PaymentReceiptPage>(API_ENDPOINTS.paymentReceipts.index, {
    params,
  });
  return data;
}

export async function fetchUnlinkedBankTransactionsIn(params?: {
  bank_account_id?: number;
  search?: string;
  per_page?: number;
}): Promise<BankTransactionRecord[]> {
  const { data } = await apiClient.get<{ data: PaginatedResponse<BankTransactionRecord> | BankTransactionRecord[] }>(
    API_ENDPOINTS.bankTransactions,
    {
      params: {
        direction: 'IN',
        unlinked_receipt: true,
        per_page: 50,
        ...params,
      },
    }
  );
  if (Array.isArray(data.data)) {
    return data.data;
  }
  return data.data?.data ?? [];
}

export async function createPaymentReceipt(payload: {
  bank_transaction_id?: number | null;
  bank_account_id?: number;
  receipt_date?: string;
  amount?: string;
  counterparty_id?: number | null;
  payment_method?: string;
  reference_number?: string | null;
  payer_name?: string | null;
  description?: string | null;
}): Promise<{ message: string; data: PaymentReceiptRecord }> {
  const { data } = await apiClient.post<{ message: string; data: PaymentReceiptRecord }>(
    API_ENDPOINTS.paymentReceipts.store,
    payload
  );
  return data;
}

export async function linkReceiptBankTransaction(
  receiptId: number,
  bankTransactionId: number
): Promise<{ message: string; data: PaymentReceiptRecord }> {
  const { data } = await apiClient.post<{ message: string; data: PaymentReceiptRecord }>(
    API_ENDPOINTS.paymentReceipts.linkBankTransaction(receiptId),
    { bank_transaction_id: bankTransactionId }
  );
  return data;
}

export async function resolveReceiptCandidates(receiptId: number): Promise<{
  candidates?: ReceivableRecord[];
  data?: ReceivableRecord[];
}> {
  const { data } = await apiClient.get<{ candidates?: ReceivableRecord[]; data?: ReceivableRecord[] }>(
    API_ENDPOINTS.paymentReceipts.resolveCandidates(receiptId)
  );
  return data;
}

export async function resolveUnappliedPaymentReceipt(
  receiptId: number,
  payload: {
    counterparty_id: number;
    park_as_credit?: boolean;
    invoice_id?: number | null;
    allocation_amount?: string | null;
    resolution_date?: string | null;
    allow_partial?: boolean;
    allow_overpayment?: boolean;
    notes?: string | null;
  }
): Promise<{ message: string; data?: Record<string, unknown> }> {
  const { data } = await apiClient.post<{ message: string; data?: Record<string, unknown> }>(
    API_ENDPOINTS.paymentReceipts.resolveUnapplied(receiptId),
    payload
  );
  return data;
}

export async function fetchPaymentAllocations(params?: {
  page?: number;
  per_page?: number;
  receivable_id?: number;
  payment_receipt_id?: number;
}): Promise<PaymentAllocationPage> {
  const { data } = await apiClient.get<PaymentAllocationPage>(API_ENDPOINTS.receivableAllocations.index, {
    params,
  });
  return data;
}

export async function allocateMultiPayment(
  payload: AllocateMultiPaymentPayload,
  idempotencyKey?: string
): Promise<{ message: string; data: AllocateMultiPaymentResult }> {
  const headers = idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : undefined;
  const { data } = await apiClient.post<{ message: string; data: AllocateMultiPaymentResult }>(
    API_ENDPOINTS.receivableAllocations.multi,
    payload,
    { headers }
  );
  return data;
}

export async function autoMatchAllocations(): Promise<{ message: string; data?: Record<string, unknown> }> {
  const { data } = await apiClient.post<{ message: string; data?: Record<string, unknown> }>(
    API_ENDPOINTS.receivableAllocations.autoMatch,
    {}
  );
  return data;
}

export async function allocatePayment(
  mode: 'exact' | 'partial' | 'overpayment',
  payload: {
    payment_receipt_id: number;
    invoice_id: number;
    amount?: string;
    allocation_amount?: string;
    notes?: string | null;
  }
): Promise<{ message: string; data: PaymentAllocationRecord }> {
  const endpoint =
    mode === 'partial'
      ? API_ENDPOINTS.receivableAllocations.partial
      : mode === 'overpayment'
        ? API_ENDPOINTS.receivableAllocations.overpayment
        : API_ENDPOINTS.receivableAllocations.store;
  const { data } = await apiClient.post<{ message: string; data: PaymentAllocationRecord }>(endpoint, payload);
  return data;
}

export async function reversePaymentAllocation(
  allocationId: number,
  reason: string
): Promise<{ message: string }> {
  const { data } = await apiClient.post<{ message: string }>(
    API_ENDPOINTS.receivableAllocations.reverse(allocationId),
    { reason }
  );
  return data;
}

export async function fetchCreditBalances(params?: {
  page?: number;
  per_page?: number;
  counterparty_id?: number;
  only_available?: boolean;
}): Promise<CreditBalancePage> {
  const { data } = await apiClient.get<CreditBalancePage>(API_ENDPOINTS.creditBalances.index, { params });
  return data;
}

export async function fetchCounterpartyCreditSummary(counterpartyId: number): Promise<CounterpartyCreditSummary> {
  const { data } = await apiClient.get<{ data: CounterpartyCreditSummary }>(
    API_ENDPOINTS.creditBalances.counterpartySummary(counterpartyId)
  );
  return data.data;
}

export async function approveCreditBalance(id: number): Promise<{ message: string; data: CreditBalanceRecord }> {
  const { data } = await apiClient.post<{ message: string; data: CreditBalanceRecord }>(
    API_ENDPOINTS.creditBalances.approve(id),
    {}
  );
  return data;
}

export async function applyCreditBalance(payload: {
  credit_balance_id: number;
  invoice_id: number;
  amount: string;
  notes?: string | null;
}): Promise<{ message: string }> {
  const { data } = await apiClient.post<{ message: string }>(API_ENDPOINTS.creditBalances.apply, payload);
  return data;
}

export async function reverseCreditBalance(id: number, reason: string): Promise<{ message: string }> {
  const { data } = await apiClient.post<{ message: string }>(API_ENDPOINTS.creditBalances.reverse(id), {
    reason,
  });
  return data;
}

export async function fetchReceivableAging(asOfDate?: string): Promise<AgingReportResponse> {
  const { data } = await apiClient.get<{ data: AgingReportResponse }>(API_ENDPOINTS.reports.receivableAging, {
    params: asOfDate ? { as_of_date: asOfDate } : undefined,
  });
  return data.data;
}

export async function fetchReceivableReconciliation(): Promise<ReceivableReconciliationReport> {
  const { data } = await apiClient.get<{ data: ReceivableReconciliationReport }>(
    '/reports/subledger-reconciliation'
  );
  return data.data;
}
