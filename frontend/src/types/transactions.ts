import type {
  AccountRecord,
  BankAccountRecord,
  CounterpartyRecord,
  TransactionCategoryRecord,
} from '@/types/accounting';

export type BusinessTransactionTypeCode =
  | 'RECEIVABLE_PAYMENT'
  | 'DIRECT_INCOME'
  | 'BANK_INTEREST'
  | 'BANK_FEE_TAX'
  | 'OPERATING_EXPENSE'
  | 'ALLOCATION_DISBURSEMENT'
  | 'BANK_TRANSFER'
  | 'CASH_TRANSACTION';

export type BankDirection = 'IN' | 'OUT';
export type ClassificationStatusCode =
  | 'unclassified'
  | 'suggested'
  | 'classified'
  | 'reviewed'
  | 'approved'
  | 'rejected';

export interface PaginatedResponse<T> {
  data: T[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface BankImportRecord {
  id: number;
  organization_id: number;
  bank_account_id: number;
  filename: string;
  file_hash: string;
  format: string;
  mapping_version: string | null;
  total_rows: number;
  imported_rows: number;
  skipped_rows: number;
  error_rows: number;
  has_discrepancies: boolean;
  period_start: string | null;
  period_end: string | null;
  status: string;
  created_at: string;
  bank_account?: Pick<BankAccountRecord, 'id' | 'bank_name' | 'account_number' | 'account_name'> | null;
  imported_by?: { id: number; name: string } | null;
}

export interface BankRawSourceRecord {
  id: number;
  bank_import_id: number;
  source_file: string;
  source_sheet: string | null;
  source_row: number;
  raw_data: Record<string, unknown>;
  status: 'pending' | 'normalized' | 'duplicate' | 'error' | string;
  error_code: string | null;
  error_message: string | null;
}

export interface BankTransactionSplitRecord {
  id: number;
  organization_id?: number;
  bank_transaction_id: number;
  split_sequence: number;
  amount: string;
  counterparty_id: number | null;
  target_account_id: number;
  fund_id?: number | null;
  receivable_id?: number | null;
  classification_type: string;
  description: string;
  status: 'draft' | 'posted' | 'cancelled' | string;
  created_by: number;
  approved_by: number | null;
  posted_journal_entry_id: number | null;
  target_account?: Pick<AccountRecord, 'id' | 'code' | 'name'> | null;
  counterparty?: Pick<CounterpartyRecord, 'id' | 'code' | 'name'> | null;
}

export interface BankTransactionRecord {
  id: number;
  organization_id: number;
  bank_account_id: number;
  bank_import_id: number | null;
  raw_source_id: number | null;
  transaction_date: string;
  value_date: string | null;
  direction: BankDirection;
  amount: string;
  balance_after: string | null;
  description: string;
  reference_number: string | null;
  raw_counterparty_name: string | null;
  counterparty_id: number | null;
  status: string;
  reconciliation_status: string;
  classification_status: ClassificationStatusCode | null;
  business_transaction_id: number | null;
  notes: string | null;
  bank_account?: BankAccountRecord | null;
  counterparty?: CounterpartyRecord | null;
  raw_source?: BankRawSourceRecord | null;
  bank_import?: Pick<BankImportRecord, 'id' | 'filename' | 'format' | 'created_at'> | null;
  splits_count?: number;
  splits?: BankTransactionSplitRecord[];
}

export interface BusinessTransactionSummary {
  id: number;
  transaction_number: string;
  transaction_date: string;
  transaction_type: BusinessTransactionTypeCode | string;
  direction: string;
  amount: string;
  classification_status: string;
  classification_method: string | null;
  auto_post_eligible: boolean;
  status: string;
}

export interface ClassificationSuggestionRecord {
  id: number;
  bank_transaction_id: number;
  business_transaction_id: number | null;
  suggested_type: BusinessTransactionTypeCode | string;
  suggested_account_id: number | null;
  suggested_category_id: number | null;
  suggested_counterparty_id: number | null;
  confidence: number;
  evidence: string | null;
  explanation: string | null;
  status: 'pending' | 'accepted' | 'rejected' | string;
  bank_transaction?: BankTransactionRecord | null;
  business_transaction?: BusinessTransactionSummary | null;
  suggested_account?: AccountRecord | null;
  suggested_category?: TransactionCategoryRecord | null;
  suggested_counterparty?: CounterpartyRecord | null;
}

export interface ClassificationRuleRecord {
  id: number;
  organization_id: number;
  name: string;
  priority: number;
  is_active: boolean;
  rule_type: 'KEYWORD' | 'REGEX' | 'EXACT_REFERENCE' | 'COUNTERPARTY' | string;
  direction: 'IN' | 'OUT' | 'TRANSFER' | null;
  bank_account_id: number | null;
  pattern: string;
  pattern_type: 'contains' | 'exact' | 'regex' | 'starts_with' | 'ends_with' | string;
  min_amount: string | null;
  max_amount: string | null;
  transaction_type: BusinessTransactionTypeCode | string;
  transaction_category_id: number | null;
  target_account_id: number | null;
  counterparty_id: number | null;
  fund_id: number | null;
  auto_post: boolean;
  confidence: number | null;
  description: string | null;
  target_account?: AccountRecord | null;
  transaction_category?: TransactionCategoryRecord | null;
  counterparty?: CounterpartyRecord | null;
  bank_account?: BankAccountRecord | null;
}

export const BUSINESS_TRANSACTION_TYPE_OPTIONS: Array<{
  value: BusinessTransactionTypeCode;
  label: string;
  allowedDirections: Array<'IN' | 'OUT' | 'TRANSFER'>;
}> = [
  { value: 'RECEIVABLE_PAYMENT', label: 'Pembayaran Piutang Madrasah', allowedDirections: ['IN'] },
  { value: 'DIRECT_INCOME', label: 'Pendapatan Langsung', allowedDirections: ['IN'] },
  { value: 'BANK_INTEREST', label: 'Bunga / Jasa Giro Bank', allowedDirections: ['IN'] },
  { value: 'OPERATING_EXPENSE', label: 'Beban Operasional', allowedDirections: ['OUT'] },
  { value: 'BANK_FEE_TAX', label: 'Biaya Admin & Pajak Bank', allowedDirections: ['OUT'] },
  { value: 'ALLOCATION_DISBURSEMENT', label: 'Pencairan / Realisasi Dana', allowedDirections: ['OUT'] },
  { value: 'BANK_TRANSFER', label: 'Transfer Antar Rekening', allowedDirections: ['IN', 'OUT', 'TRANSFER'] },
  { value: 'CASH_TRANSACTION', label: 'Transaksi Kas', allowedDirections: ['IN', 'OUT', 'TRANSFER'] },
];
