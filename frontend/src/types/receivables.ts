import type { AccountRecord, BankAccountRecord, CounterpartyRecord, ProgramRecord } from '@/types/accounting';
import type { PaginatedResponse } from '@/types/transactions';

export type BillingCategory = 'routine' | 'tuition' | 'mandatory_contribution' | 'incidental';
export type BillingCycle = 'monthly' | 'semester' | 'annual' | 'one_time';
export type SchoolLevel = 'RA' | 'MI' | 'SD' | 'MTS' | 'SMP' | 'MA' | 'SMA' | 'SMK' | 'MTs' | 'ALL';
export type UnitMeasureCode = 'per_siswa' | 'per_eksemplar' | 'per_dokumen' | 'flat_per_madrasah';
export type GradeBandCode = 'ALL' | 'I_III' | 'IV_VI' | 'IV_V' | 'VI' | 'IV' | 'V' | 'VII' | 'VIII' | 'IX' | 'X' | 'XI' | 'XII';
export type TariffStatus = 'draft' | 'pending_approval' | 'approved' | 'active' | 'expired' | 'cancelled';
export type InvoiceStatus =
  | 'draft'
  | 'pending_approval'
  | 'approved'
  | 'issued'
  | 'partially_paid'
  | 'paid'
  | 'cancelled'
  | string;

export interface CatalogProductRecord {
  id: number;
  organization_id: number;
  billing_type_id: number;
  default_program_id: number | null;
  code: string;
  name: string;
  unit_measure: UnitMeasureCode | string;
  school_level_scope: string;
  product_group: 'group_1' | 'group_2' | string;
  description: string | null;
  is_active: boolean;
  billing_type?: BillingTypeRecord | null;
  default_program?: ProgramRecord | null;
}

export interface TariffComponentRecord {
  id?: number;
  organization_id?: number;
  tariff_version_id?: number;
  component_code: string;
  component_name: string;
  recipient_label?: string | null;
  layer_visibility: 'public_layer1' | 'internal_layer2' | string;
  amount: string;
  sort_order?: number;
}

export interface BillingTypeRecord {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  category: BillingCategory | string;
  billing_cycle: BillingCycle | string;
  target_account_id: number;
  receivable_account_id: number;
  default_program_id?: number | null;
  revenue_recognition_mode?: string;
  description: string | null;
  is_active: boolean;
  target_account?: AccountRecord | null;
  receivable_account?: AccountRecord | null;
  default_program?: ProgramRecord | null;
}

export interface TariffVersionRecord {
  id: number;
  organization_id: number;
  billing_type_id: number;
  catalog_product_id?: number | null;
  unit_measure?: UnitMeasureCode | string;
  school_level: string | null;
  affiliation_status?: string | null;
  grade_band?: GradeBandCode | string;
  counterparty_id?: number | null;
  program_id?: number | null;
  amount: string;
  effective_from: string;
  effective_to: string | null;
  version: number;
  sk_reference: string | null;
  description: string | null;
  status: TariffStatus | string;
  created_by: number | null;
  approved_by: number | null;
  activated_by: number | null;
  billing_type?: BillingTypeRecord | null;
  catalog_product?: CatalogProductRecord | null;
  counterparty?: CounterpartyRecord | null;
  program?: ProgramRecord | null;
  components?: TariffComponentRecord[];
}

export interface ReceivableItemRecord {
  id?: number;
  billing_type_id: number;
  tariff_version_id?: number | null;
  catalog_product_id?: number | null;
  program_id?: number | null;
  item_name: string;
  quantity: number;
  unit_price: string;
  amount?: string;
  notes?: string | null;
  billing_type?: BillingTypeRecord | null;
  catalog_product?: CatalogProductRecord | null;
  program?: ProgramRecord | null;
}

export interface ReceivableRecord {
  id: number;
  organization_id: number;
  counterparty_id: number;
  program_id?: number | null;
  receivable_number: string;
  receivable_type: string;
  billing_period: string | null;
  issue_date: string;
  due_date: string;
  subtotal_amount: string;
  discount_amount: string;
  original_amount: string;
  paid_amount?: string;
  waived_amount?: string;
  outstanding_amount: string;
  status: InvoiceStatus;
  description: string | null;
  created_by: number | null;
  approved_by: number | null;
  posted_journal_entry_id?: number | null;
  counterparty?: CounterpartyRecord | null;
  program?: ProgramRecord | null;
  items?: ReceivableItemRecord[];
}

export interface PaymentReceiptRecord {
  id: number;
  organization_id: number;
  bank_account_id: number;
  bank_transaction_id?: number | null;
  business_transaction_id?: number | null;
  counterparty_id: number | null;
  receipt_number: string;
  receipt_date: string;
  amount: string;
  allocated_amount: string;
  overpayment_amount?: string;
  unallocated_amount: string;
  payment_method: string;
  reference_number: string | null;
  payer_name: string | null;
  status: string;
  review_reason?: string | null;
  description: string | null;
  created_by: number | null;
  confirmed_by?: number | null;
  bank_account?: BankAccountRecord | null;
  counterparty?: CounterpartyRecord | null;
  bank_transaction?: {
    id: number;
    transaction_date: string;
    amount: string;
    reference_number?: string | null;
    description?: string | null;
  } | null;
}

export interface PaymentAllocationRecord {
  id: number;
  allocation_number?: string;
  payment_receipt_id: number | null;
  receivable_id: number;
  credit_balance_id: number | null;
  amount: string;
  overpayment_amount?: string;
  allocated_amount?: string;
  allocation_date: string;
  allocation_type?: string;
  status: string;
  notes: string | null;
  created_by?: number | null;
  receivable?: Pick<
    ReceivableRecord,
    'id' | 'receivable_number' | 'original_amount' | 'outstanding_amount' | 'status'
  > | null;
  payment_receipt?: Pick<
    PaymentReceiptRecord,
    'id' | 'receipt_number' | 'receipt_date' | 'amount' | 'payment_method' | 'bank_transaction_id'
  > | null;
}

export interface AllocateMultiPaymentLine {
  receivable_id: number;
  amount: string;
}

export interface AllocateMultiPaymentPayload {
  payment_receipt_id: number;
  counterparty_id?: number | null;
  allocation_date?: string | null;
  remaining_action?: 'keep_unallocated' | 'park_as_credit';
  notes?: string | null;
  idempotency_key?: string | null;
  allocations: AllocateMultiPaymentLine[];
}

export interface AllocateMultiPaymentResult {
  payment_receipt: PaymentReceiptRecord;
  allocations: PaymentAllocationRecord[];
  credit_balance: CreditBalanceRecord | null;
  allocated_count: number;
  total_allocated_amount: string;
  parked_credit_amount: string;
  remaining_unallocated_amount: string;
  remaining_action: 'keep_unallocated' | 'park_as_credit';
  replayed: boolean;
}

export interface CounterpartyCreditSummary {
  counterparty_id: number;
  unapplied_cash_amount: string;
  overpayment_credit_amount: string;
  available_credit_balance: string;
  refundable_balance: string;
  refund_execution_status: string;
}

export interface CreditBalanceRecord {
  id: number;
  organization_id: number;
  counterparty_id: number;
  source_payment_receipt_id: number | null;
  credit_type: string;
  original_amount: string;
  remaining_amount?: string;
  available_amount?: string;
  status: string;
  created_by: number | null;
  approved_by: number | null;
  counterparty?: CounterpartyRecord | null;
}

export interface ReceivableWaiverRecord {
  id: number;
  receivable_id: number;
  waiver_number: string;
  waiver_amount: string;
  waiver_reason: string;
  legal_basis_document: string;
  waiver_date: string;
  status: 'pending' | 'approved' | 'rejected' | string;
  proposed_by: number | null;
  approved_by: number | null;
}

export interface AgingBucketSummary {
  current: string;
  days_1_30: string;
  days_31_60: string;
  days_61_90: string;
  days_over_90: string;
  total_outstanding: string;
  invoice_count: number;
}

export interface AgingCounterpartyRow extends AgingBucketSummary {
  counterparty_id: number;
  counterparty_code: string | null;
  counterparty_name: string;
}

export interface AgingReportResponse {
  as_of_date: string;
  summary: AgingBucketSummary;
  by_counterparty: AgingCounterpartyRow[];
}

export interface ReceivableReconciliationReport {
  is_reconciled?: boolean;
  reconciliation_status?: 'BALANCED' | 'DISCREPANCY_DETECTED' | string;
  receivable_reconciliation?: {
    general_ledger_1210_balance?: string;
    subledger_outstanding_balance?: string;
    variance?: string;
    [key: string]: unknown;
  };
  subledger_total?: string;
  gl_1210_balance?: string;
  variance?: string;
  [key: string]: unknown;
}

export type ReceivablePage = PaginatedResponse<ReceivableRecord>;
export type PaymentReceiptPage = PaginatedResponse<PaymentReceiptRecord>;
export type PaymentAllocationPage = PaginatedResponse<PaymentAllocationRecord>;
export type CreditBalancePage = PaginatedResponse<CreditBalanceRecord>;
