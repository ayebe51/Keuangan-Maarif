export type AccountType = 'asset' | 'liability' | 'equity' | 'revenue' | 'expense';
export type NormalBalance = 'debit' | 'credit';

export interface AccountRecord {
  id: number;
  organization_id: number;
  parent_id: number | null;
  account_type: AccountType;
  normal_balance: NormalBalance;
  code: string;
  name: string;
  description: string | null;
  is_postable: boolean;
  is_active: boolean;
  sort_order: number;
}

export interface AccountTreeNode extends AccountRecord {
  children: AccountTreeNode[];
}

export interface AccountMappingRecord {
  id: number;
  organization_id: number;
  account_id: number;
  mapping_type: string;
  mapping_key: string;
  mapping_value: string | null;
  is_active: boolean;
  account?: AccountRecord | null;
}

export type BankAccountType = 'giro' | 'savings' | 'current' | 'cash';

export interface BankAccountRecord {
  id: number;
  organization_id: number;
  account_id: number | null;
  bank_name: string;
  account_number: string;
  account_name: string;
  branch: string | null;
  currency: string;
  type: BankAccountType;
  is_active: boolean;
  account?: AccountRecord | null;
}

export type CounterpartyRole =
  | 'school'
  | 'payer'
  | 'payee'
  | 'bank'
  | 'vendor'
  | 'donor'
  | 'government'
  | 'internal';

export interface CounterpartyAliasRecord {
  id: number;
  organization_id: number;
  counterparty_id: number;
  alias_name: string;
  source: 'manual' | 'system' | 'learned' | string;
}

export interface SchoolProfileSummary {
  id: number;
  school_level?: string | null;
  district_name?: string | null;
  headmaster_name?: string | null;
  headmaster_phone?: string | null;
  briva_customer_id?: string | null;
  briva_number?: string | null;
  affiliation_status?: string | null;
}

export interface CounterpartyRecord {
  id: number;
  organization_id: number;
  role: CounterpartyRole;
  code: string | null;
  name: string;
  npwp: string | null;
  phone: string | null;
  email: string | null;
  address: string | null;
  is_active: boolean;
  aliases?: CounterpartyAliasRecord[];
  school_profile?: SchoolProfileSummary | null;
}

export type TransactionDirection = 'IN' | 'OUT' | 'TRANSFER';

export interface TransactionCategoryRecord {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  direction: TransactionDirection;
  default_debit_account_id: number | null;
  default_credit_account_id: number | null;
  description: string | null;
  is_active: boolean;
  debit_account?: AccountRecord | null;
  credit_account?: AccountRecord | null;
}

export interface ProgramRecord {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  description: string | null;
  is_active: boolean;
  allocations?: Array<{ id: number; fund_id?: number; allocated_amount?: string }>;
}

export interface FiscalPeriodRecord {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  period_type: 'annual' | 'quarterly' | 'monthly' | string;
  start_date: string;
  end_date: string;
  status: 'open' | 'soft_close' | 'closed' | string;
  is_current: boolean;
  closed_at?: string | null;
  closed_by?: number | null;
  reopen_reason?: string | null;
}

export interface OpeningBalanceSourceRecord {
  id: number;
  organization_id: number;
  fiscal_period_id: number;
  bank_account_id: number | null;
  journal_entry_id: number | null;
  effective_date: string;
  amount: string;
  direction: 'debit' | 'credit';
  description: string | null;
  status: 'pending' | 'posted' | string;
  is_fixture: boolean;
  fixture_note: string | null;
  created_by: number | null;
  fiscal_period?: FiscalPeriodRecord | null;
  journal_entry?: { id: number; entry_number: string; status: string } | null;
  created_by_user?: { id: number; name: string } | null;
}

export interface DashboardCashAccountItem {
  account_id: number;
  account_code: string;
  account_name: string;
  bank_account_id: number | null;
  bank_name: string | null;
  bank_account_number: string | null;
  gl_cash_balance: string;
  restricted_fund_balance: string;
  net_unrestricted_cash: string;
}

export interface DashboardRecentJournalItem {
  id: number;
  entry_number: string;
  entry_date: string | null;
  entry_type: string;
  status: string;
  description: string;
  total_amount: string;
}

export interface DashboardReportResponse {
  report_type: 'dashboard';
  as_of_date: string;
  filters: Record<string, unknown>;
  cash_position: {
    is_bank_filtered?: boolean;
    total_cash_and_bank_gl: string;
    total_restricted_funds_21xx: string;
    active_program_restricted_funds_21xx?: string;
    historical_restricted_funds_21xx?: string;
    total_fund_committed: string;
    total_fund_available: string;
    total_unapplied_cash_2200: string;
    total_unrestricted_cash: string;
    spendable_free_cash?: string;
    cash_after_active_programs?: string;
    receivables_1210_backing_21xx?: string | null;
    employee_advances_1220_kasbon?: string | null;
    net_economic_liquidity_with_ar_and_bon?: string | null;
    liquidity_status?: 'SURPLUS_AVAILABLE' | 'COVERED_ACTIVE_ONLY' | 'TIGHT_DEFICIT' | 'BANK_FILTERED';
    gl_tie_out_variance: string;
    is_tied_to_gl: boolean;
    by_cash_account: DashboardCashAccountItem[];
  };
  financial_position: {
    total_assets: string;
    total_liabilities: string;
    total_equity: string;
    cumulative_revenue: string;
    cumulative_expense: string;
    cumulative_surplus_deficit: string;
    balance_sheet_variance: string;
    is_balanced: boolean;
  };
  period_performance: {
    date_from: string | null;
    date_to: string;
    period_revenue: string;
    period_expense: string;
    period_surplus_deficit: string;
  };
  receivables_kpi: {
    total_receivables_count: number;
    outstanding_invoices_count: number;
    total_original_amount: string;
    total_paid_amount: string;
    total_outstanding_amount: string;
    total_overdue_amount: string;
    reconciliation_status: string;
  };
  reconciliation_kpi: {
    session_count: number;
    completed_count: number;
    balanced_count: number;
    unreconciled_bank_transactions_count: number;
  };
  operational_queues: {
    unclassified_bank_transactions_count: number;
    unreconciled_bank_transactions_count: number;
    draft_journal_entries_count: number;
    pending_fund_allocations_count: number;
  };
  integrity_status: {
    balance_sheet_balanced: boolean;
    real_cash_tied_to_gl: boolean;
    receivable_subledger_status: string;
    fund_subledger_status: string;
    all_ledgers_healthy: boolean;
  };
  recent_posted_journals: DashboardRecentJournalItem[];
}

export interface CashFlowReportResponse {
  report_type: 'cash-flow';
  as_of_date?: string;
  summary: {
    opening_cash?: string;
    opening_cash_balance?: string;
    total_inflows: string;
    total_outflows: string;
    net_cash_change: string;
    ending_cash?: string;
    computed_ending_cash_balance?: string;
    gl_ending_cash?: string;
    gl_ending_cash_balance?: string;
    variance: string;
    is_tied_to_gl?: boolean;
    is_reconciled_to_gl?: boolean;
  };
  sections: Record<
    string,
    {
      items: Array<{ description?: string; amount?: string; entry_date?: string }>;
      total: string;
      gross_transfer_volume?: string;
    }
  >;
}

export interface PeriodCloseDiscrepancyPayload {
  message: string;
  error_code?: string;
  error?: string;
  reconciliation?: {
    receivable_reconciliation?: {
      subledger_total?: string;
      gl_balance?: string;
      discrepancy?: string;
      status?: string;
    };
    fund_reconciliation?: {
      subledger_total?: string;
      gl_balance?: string;
      discrepancy?: string;
      status?: string;
    };
  };
  blocking_details?: {
    is_ready?: boolean;
    blocking_reasons?: Array<{ code?: string; message?: string }>;
  };
}
