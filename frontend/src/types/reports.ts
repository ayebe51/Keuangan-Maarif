export type OfficialReportType =
  | 'dashboard'
  | 'bank-book'
  | 'general-journal'
  | 'general-ledger'
  | 'trial-balance'
  | 'receivables'
  | 'receivable-aging'
  | 'fund-allocations'
  | 'bank-reconciliations'
  | 'balance-sheet'
  | 'activity-statement'
  | 'cash-flow'
  | 'real-cash-breakdown';

export type DrillDownTargetType =
  | 'account'
  | 'journal_entry'
  | 'journal_line'
  | 'bank_transaction'
  | 'fund'
  | 'receivable';

export interface OfficialReportMeta {
  type: OfficialReportType;
  label: string;
  category: 'Ringkasan' | 'Buku & Jurnal' | 'Subledger' | 'Laporan Utama';
  description: string;
  usesAsOfDate?: boolean;
  usesBankFilter?: boolean;
  usesAccountFilter?: boolean;
  usesFundFilter?: boolean;
  usesProgramFilter?: boolean;
  usesCounterpartyFilter?: boolean;
  usesIncludeZeroBalance?: boolean;
  /** False when backend endpoint only accepts as_of_date + dimension filters (e.g. Phase 8 receivable-aging). */
  usesPeriodRangeFilters?: boolean;
}

export const OFFICIAL_REPORTS_CATALOG: OfficialReportMeta[] = [
  {
    type: 'balance-sheet',
    label: 'Neraca (Laporan Posisi Keuangan)',
    category: 'Laporan Utama',
    description: 'Posisi Aset, Liabilitas & Dana Terikat, serta Aset Neto (ISAK 35) per tanggal.',
    usesAsOfDate: true,
    usesBankFilter: true,
    usesFundFilter: true,
    usesProgramFilter: true,
    usesCounterpartyFilter: true,
    usesIncludeZeroBalance: true,
  },
  {
    type: 'activity-statement',
    label: 'Laporan Aktivitas Yayasan (ISAK 35)',
    category: 'Laporan Utama',
    description: 'Rincian Pendapatan (4xxx), Beban (5xxx), Surplus/(Defisit), serta Perubahan Aset Neto.',
    usesBankFilter: true,
    usesFundFilter: true,
    usesProgramFilter: true,
    usesCounterpartyFilter: true,
    usesIncludeZeroBalance: true,
  },
  {
    type: 'cash-flow',
    label: 'Laporan Arus Kas',
    category: 'Laporan Utama',
    description: 'Arus kas masuk dan keluar aktivitas operasi, program, serta transfer internal.',
    usesBankFilter: true,
  },
  {
    type: 'real-cash-breakdown',
    label: 'Rincian Kas Riil',
    category: 'Laporan Utama',
    description: 'Rincian kas per rekening BRI dan alokasi dana riil sesuai kebijakan AD-P04.',
    usesAsOfDate: true,
    usesBankFilter: true,
    usesFundFilter: true,
    usesProgramFilter: true,
  },
  {
    type: 'trial-balance',
    label: 'Neraca Saldo (Trial Balance)',
    category: 'Buku & Jurnal',
    description: 'Saldo awal, mutasi debit/kredit periode berjalan, dan saldo akhir per akun COA.',
    usesBankFilter: true,
    usesFundFilter: true,
    usesProgramFilter: true,
    usesCounterpartyFilter: true,
    usesIncludeZeroBalance: true,
  },
  {
    type: 'general-journal',
    label: 'Laporan Jurnal Umum',
    category: 'Buku & Jurnal',
    description: 'Daftar lengkap jurnal posted terfilter periode, akun, dan jenis entri.',
    usesBankFilter: true,
    usesAccountFilter: true,
    usesFundFilter: true,
    usesProgramFilter: true,
    usesCounterpartyFilter: true,
  },
  {
    type: 'general-ledger',
    label: 'Laporan Buku Besar',
    category: 'Buku & Jurnal',
    description: 'Mutasi dan saldo berjalan akun COA dengan tautan drill-down forensik.',
    usesBankFilter: true,
    usesAccountFilter: true,
    usesFundFilter: true,
    usesProgramFilter: true,
    usesCounterpartyFilter: true,
    usesIncludeZeroBalance: true,
  },
  {
    type: 'bank-book',
    label: 'Laporan Buku Bank',
    category: 'Buku & Jurnal',
    description: 'Mutasi kas/bank per rekening BRI dengan tie-out terhadap akun GL 11xx.',
    usesBankFilter: true,
  },
  {
    type: 'receivables',
    label: 'Laporan Piutang Madrasah',
    category: 'Subledger',
    description: 'Ringkasan tagihan madrasah, pelunasan, waiver, dan saldo piutang GL 1210.',
    usesAsOfDate: true,
    usesCounterpartyFilter: true,
  },
  {
    type: 'receivable-aging',
    label: 'Laporan Aging Piutang Madrasah',
    category: 'Subledger',
    description: 'Analisis umur piutang 5 bucket (Current hingga >90 hari) per madrasah.',
    usesAsOfDate: true,
    usesCounterpartyFilter: true,
    usesPeriodRangeFilters: false,
  },
  {
    type: 'fund-allocations',
    label: 'Laporan Alokasi & Posisi Dana',
    category: 'Subledger',
    description: 'Alokasi, komitmen, realisasi, pengembalian, dan sisa dana program GL 21xx.',
    usesAsOfDate: true,
    usesBankFilter: true,
    usesFundFilter: true,
    usesProgramFilter: true,
  },
  {
    type: 'bank-reconciliations',
    label: 'Laporan Ringkasan Rekonsiliasi Bank',
    category: 'Subledger',
    description: 'Ringkasan status rekonsiliasi saldo rekening koran terhadap buku bank.',
    usesBankFilter: true,
  },
  {
    type: 'dashboard',
    label: 'Ringkasan Eksekutif Keuangan',
    category: 'Ringkasan',
    description: 'Snapshot KPI kas, piutang, dana terikat, dan arus kas organisasi.',
    usesAsOfDate: true,
    usesBankFilter: true,
    usesFundFilter: true,
    usesProgramFilter: true,
    usesCounterpartyFilter: true,
  },
];

export interface ReportFilterParams {
  fiscal_period_id?: number;
  date_from?: string;
  date_to?: string;
  as_of_date?: string;
  account_id?: number;
  bank_account_id?: number;
  fund_id?: number;
  program_id?: number;
  counterparty_id?: number;
  include_zero_balance?: boolean;
}

export interface DrillDownTrigger {
  targetType: DrillDownTargetType;
  targetId: number;
}

/**
 * #10 Balance Sheet Report Payload (`BalanceSheetReportService::generate()`).
 * All monetary amounts are canonical 2-decimal BCMath strings ("123456.78").
 */
export interface BalanceSheetAccountItem {
  account_id: number;
  account_code: string;
  account_name: string;
  report_group: string | null;
  balance: string;
}

export interface BalanceSheetSectionGroup {
  items: BalanceSheetAccountItem[];
  subtotal: string;
}

export interface BalanceSheetSummary {
  total_assets?: string | null;
  total_liabilities?: string | null;
  total_equity?: string | null;
  total_liabilities_and_equity?: string | null;
  variance?: string | null;
  is_balanced?: boolean | null;
}

export interface BalanceSheetReportPayload {
  report_type?: 'balance-sheet';
  as_of_date?: string | null;
  filters?: Record<string, unknown>;
  assets?: {
    cash_and_bank?: BalanceSheetSectionGroup;
    receivables?: BalanceSheetSectionGroup;
    other_assets?: BalanceSheetSectionGroup;
    total_assets?: string | null;
  };
  liabilities?: {
    restricted_funds?: BalanceSheetSectionGroup;
    unapplied_cash?: BalanceSheetSectionGroup;
    other_liabilities?: BalanceSheetSectionGroup;
    total_liabilities?: string | null;
  };
  equity?: {
    items?: BalanceSheetAccountItem[];
    base_equity_total?: string | null;
    current_period_revenue?: string | null;
    current_period_expense?: string | null;
    current_period_surplus_deficit?: string | null;
    total_equity?: string | null;
  };
  summary?: BalanceSheetSummary;
}

/**
 * #13 Non-Profit Statement of Activities Payload (`ActivityStatementReportService::generate()`).
 */
export interface ActivityStatementItem {
  section: string;
  account_id: number;
  account_code: string;
  account_name: string;
  report_group: string | null;
  debit: string;
  credit: string;
  amount: string;
  line_count: number;
}

export interface ActivityStatementSummary {
  total_revenue?: string | null;
  total_expense?: string | null;
  surplus_deficit?: string | null;
  opening_net_assets?: string | null;
  ending_net_assets?: string | null;
}

export interface ActivityStatementNetAssets {
  opening_unrestricted_net_assets?: string | null;
  period_surplus_deficit?: string | null;
  ending_unrestricted_net_assets?: string | null;
}

export interface ActivityStatementReportPayload {
  report_type?: 'activity-statement';
  standard?: string | null;
  filters?: Record<string, unknown>;
  summary?: ActivityStatementSummary;
  revenues?: {
    items?: ActivityStatementItem[];
    total?: string | null;
  };
  expenses?: {
    items?: ActivityStatementItem[];
    total?: string | null;
  };
  net_assets?: ActivityStatementNetAssets;
  rows?: ActivityStatementItem[];
}

/**
 * #11 Cash Flow Statement Payload (`CashFlowReportService::generate()`).
 */
export interface CashFlowItem {
  journal_entry_id: number;
  entry_number: string;
  entry_date: string | null;
  entry_type: string;
  description: string | null;
  contra_accounts: string[];
  cash_in: string;
  cash_out: string;
  net_amount: string;
}

export interface CashFlowSectionBucket {
  items?: CashFlowItem[];
  total?: string | null;
}

export interface CashFlowTransferSection extends CashFlowSectionBucket {
  gross_transfer_volume?: string | null;
}

export interface CashFlowSummary {
  opening_cash_balance?: string | null;
  total_inflows?: string | null;
  total_outflows?: string | null;
  operating_net?: string | null;
  restricted_fund_net?: string | null;
  transfer_net?: string | null;
  net_cash_change?: string | null;
  computed_ending_cash_balance?: string | null;
  gl_ending_cash_balance?: string | null;
  variance?: string | null;
  is_reconciled_to_gl?: boolean | null;
}

export interface CashFlowReportPayload {
  report_type?: 'cash-flow';
  filters?: Record<string, unknown>;
  sections?: {
    operating_inflows?: CashFlowSectionBucket;
    operating_outflows?: CashFlowSectionBucket;
    operating_net?: string | null;
    restricted_fund_flows?: CashFlowSectionBucket;
    inter_account_transfers?: CashFlowTransferSection;
  };
  summary?: CashFlowSummary;
}

/**
 * #12 Real Cash Breakdown Payload (`RealCashBreakdownReportService::generate()` + `FundPositionService`).
 */
export interface RealCashPinkBlockCompartment1 {
  total_accrual_liability_21xx?: string | null;
  active_program_restricted_funds_21xx?: string | null;
  historical_restricted_funds_21xx?: string | null;
  total_committed?: string | null;
  total_available_obligation?: string | null;
  note?: string | null;
}

export interface RealCashProgramPoolRow {
  program_id: number | null;
  program_code: string | null;
  program_name: string;
  funds_count: number;
  allocated: string;
  committed: string;
  net_realized: string;
  gl_carrying_balance: string;
  available_balance: string;
}

export interface RealCashPinkBlockCompartment3 {
  is_bank_filtered?: boolean | null;
  gl_cash_and_bank_11xx?: string | null;
  spendable_free_cash?: string | null;
  cash_after_active_programs?: string | null;
  receivables_1210_backing_21xx?: string | null;
  employee_advances_1220_kasbon?: string | null;
  unapplied_cash_2200?: string | null;
  net_unrestricted_cash_after_full_21xx?: string | null;
  economic_cash_plus_receivables_less_21xx_2200?: string | null;
  net_economic_liquidity_with_ar_and_bon?: string | null;
}

export interface RealCashPinkBlockBreakdown {
  guideline_reference?: string | null;
  compartment_1_restricted_funds_21xx?: RealCashPinkBlockCompartment1;
  compartment_2_program_pools?: RealCashProgramPoolRow[];
  compartment_3_cash_and_non_cash_bridge?: RealCashPinkBlockCompartment3;
}

export interface RealCashAccountRow {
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

export interface RealCashFundRow {
  fund_id: number;
  fund_code: string;
  fund_name: string;
  fund_type: string;
  status: string;
  control_account_id: number | null;
  control_account_code: string | null;
  program_id: number | null;
  program_code: string | null;
  program_name: string | null;
  academic_year: string | null;
  legacy_code: string | null;
  allocated: string;
  committed: string;
  disbursed: string;
  returned: string;
  net_realized: string;
  gl_carrying_balance: string;
  available_balance: string;
}

export interface RealCashFundBankMatrixRow {
  fund_id: number;
  fund_code: string;
  fund_name: string;
  bank_account_id: number | null;
  bank_name: string;
  account_number: string | null;
  inflow: string;
  outflow: string;
  net_balance: string;
}

export interface RealCashBreakdownSummary {
  is_bank_filtered?: boolean | null;
  total_cash_and_bank_gl?: string | null;
  total_restricted_funds_21xx?: string | null;
  active_program_restricted_funds_21xx?: string | null;
  historical_restricted_funds_21xx?: string | null;
  total_fund_committed?: string | null;
  total_fund_available?: string | null;
  total_unapplied_cash_2200?: string | null;
  total_unrestricted_cash?: string | null;
  spendable_free_cash?: string | null;
  cash_after_active_programs?: string | null;
  receivables_1210_backing_21xx?: string | null;
  employee_advances_1220_kasbon?: string | null;
  net_economic_liquidity_with_ar_and_bon?: string | null;
  reconstructed_total?: string | null;
  gl_tie_out_variance?: string | null;
  is_tied_to_gl?: boolean | null;
  fund_subledger_gl_status?: string | null;
}

export interface RealCashBreakdownReportPayload {
  report_type?: 'real-cash-breakdown';
  as_of_date?: string | null;
  filters?: Record<string, unknown>;
  summary?: RealCashBreakdownSummary;
  pink_block_breakdown?: RealCashPinkBlockBreakdown;
  by_cash_account?: RealCashAccountRow[];
  by_fund?: RealCashFundRow[];
  fund_x_bank_matrix?: RealCashFundBankMatrixRow[];
  by_program?: RealCashProgramPoolRow[];
}

/**
 * #5 Trial Balance Payload (`TrialBalanceReportService::generate()`).
 */
export interface TrialBalanceRow {
  account_id: number;
  account_code: string;
  account_name: string;
  account_type: string;
  normal_balance: string;
  opening_debit: string;
  opening_credit: string;
  period_debit: string;
  period_credit: string;
  ending_debit: string;
  ending_credit: string;
  ending_normal_balance: string;
}

export interface TrialBalanceSummary {
  account_count?: number;
  total_opening_debit?: string | null;
  total_opening_credit?: string | null;
  total_period_debit?: string | null;
  total_period_credit?: string | null;
  total_ending_debit?: string | null;
  total_ending_credit?: string | null;
  opening_variance?: string | null;
  period_variance?: string | null;
  ending_variance?: string | null;
  is_opening_balanced?: boolean | null;
  is_period_balanced?: boolean | null;
  is_ending_balanced?: boolean | null;
  is_balanced?: boolean | null;
}

export interface TrialBalanceReportPayload {
  report_type?: 'trial-balance';
  filters?: Record<string, unknown>;
  summary?: TrialBalanceSummary;
  rows?: TrialBalanceRow[];
}

/**
 * #3 General Journal Payload (`GeneralJournalReportService::generate()`).
 */
export interface GeneralJournalLine {
  id: number;
  line_number: number;
  account_id: number;
  account_code: string | null;
  account_name: string | null;
  debit: string;
  credit: string;
  description: string | null;
  bank_account_id: number | null;
  counterparty_id: number | null;
  fund_id: number | null;
  program_id: number | null;
  program_code: string | null;
}

export interface GeneralJournalEntry {
  id: number;
  entry_number: string;
  entry_date: string | null;
  entry_type: string;
  reference: string | null;
  description: string | null;
  status: string;
  fiscal_period: { id: number; code: string; name: string } | null;
  business_transaction_id: number | null;
  reversed_entry_id: number | null;
  posted_at: string | null;
  posted_by: { id: number; name: string } | null;
  source_types: string[];
  entry_total_debit: string;
  entry_total_credit: string;
  lines: GeneralJournalLine[];
}

export interface GeneralJournalSummary {
  entry_count?: number;
  line_count?: number;
  total_debit?: string | null;
  total_credit?: string | null;
  variance?: string | null;
  is_balanced?: boolean | null;
}

export interface GeneralJournalReportPayload {
  report_type?: 'general-journal';
  filters?: Record<string, unknown>;
  summary?: GeneralJournalSummary;
  entries?: GeneralJournalEntry[];
}

/**
 * #4 General Ledger Payload (`GeneralLedgerReportService::generate()`).
 */
export interface GeneralLedgerMovement {
  journal_line_id: number;
  journal_entry_id: number;
  entry_number: string;
  entry_date: string | null;
  entry_type: string;
  entry_status: string;
  reference: string | null;
  description: string | null;
  debit: string;
  credit: string;
  running_balance: string;
  bank_account_id: number | null;
  counterparty_id: number | null;
  fund_id: number | null;
  program_id: number | null;
  business_transaction_id: number | null;
}

export interface GeneralLedgerAccount {
  account_id: number;
  account_code: string;
  account_name: string;
  account_type: string;
  normal_balance: string;
  opening_balance: string;
  period_debit: string;
  period_credit: string;
  closing_balance: string;
  movement_count: number;
  movements: GeneralLedgerMovement[];
}

export interface GeneralLedgerSummary {
  account_count?: number;
  movement_count?: number;
  total_period_debit?: string | null;
  total_period_credit?: string | null;
  is_balanced?: boolean | null;
}

export interface GeneralLedgerReportPayload {
  report_type?: 'general-ledger';
  filters?: Record<string, unknown>;
  summary?: GeneralLedgerSummary;
  accounts?: GeneralLedgerAccount[];
}

/**
 * #2 Bank Book Payload (`BankBookReportService::generate()`).
 */
export interface BankBookAccountInfo {
  id: number;
  bank_name: string;
  account_number: string | null;
  account_name: string | null;
  type: string | null;
  coa_account_id: number;
  coa_code: string;
  coa_name: string;
}

export interface BankBookGlSummary {
  opening_balance: string;
  total_debit_in: string;
  total_credit_out: string;
  closing_balance: string;
  movement_count: number;
}

export interface BankBookLatestReconciliation {
  id: number;
  reconciliation_number: string | null;
  status: string;
  unexplained_difference: string;
}

export interface BankBookStatementSummary {
  row_count: number;
  total_in: string;
  total_out: string;
  reconciliation_status_counts: Record<string, number>;
  latest_reconciliation: BankBookLatestReconciliation | null;
}

export interface BankBookMovement {
  journal_line_id: number;
  journal_entry_id: number;
  entry_number: string;
  entry_date: string | null;
  entry_type: string;
  direction: 'IN' | 'OUT' | string;
  reference: string | null;
  description: string | null;
  debit_in: string;
  credit_out: string;
  running_balance: string;
  business_transaction_id: number | null;
}

export interface BankBookEntry {
  bank_account: BankBookAccountInfo;
  gl_summary: BankBookGlSummary;
  statement_summary: BankBookStatementSummary;
  movements: BankBookMovement[];
}

export interface BankBookSummary {
  bank_account_count?: number;
  total_opening_balance?: string | null;
  total_debit_in?: string | null;
  total_credit_out?: string | null;
  total_closing_balance?: string | null;
}

export interface BankBookReportPayload {
  report_type?: 'bank-book';
  filters?: Record<string, unknown>;
  summary?: BankBookSummary;
  bank_books?: BankBookEntry[];
}

/**
 * Shared Aging Bucket Totals (`AgingBucket` enum: not_yet_due, days_1_30, days_31_60, days_61_90, days_over_90).
 */
export interface AgingBucketTotals {
  not_yet_due?: string | null;
  days_1_30?: string | null;
  days_31_60?: string | null;
  days_61_90?: string | null;
  days_over_90?: string | null;
  total_outstanding?: string | null;
  invoice_count?: number;
}

export interface AgingCounterpartyRow extends AgingBucketTotals {
  counterparty_id: number;
  counterparty_code: string | null;
  counterparty_name: string | null;
}

export interface AgingBillingTypeRow extends AgingBucketTotals {
  billing_type_id: number | null;
  billing_type_code: string | null;
  billing_type_name: string | null;
}

export interface AgingBillingPeriodRow extends AgingBucketTotals {
  billing_period: string;
}

export interface AgingAggregationIntegrity {
  bucket_sum?: string | null;
  total_outstanding?: string | null;
  variance?: string | null;
  is_balanced?: boolean | null;
}

/**
 * #6 Receivables Report Payload (`ReceivableSummaryReportService::generateSummary()`).
 */
export interface ReceivableInvoiceReportRow {
  id: number;
  receivable_number: string;
  counterparty_id: number;
  counterparty_code: string | null;
  counterparty_name: string | null;
  billing_period: string | null;
  issue_date: string | null;
  due_date: string | null;
  original_amount: string;
  paid_amount: string;
  waived_amount: string;
  outstanding_amount: string;
  status: string;
  posted_journal_entry_id: number | null;
}

export interface ReceivableSubledgerGlRecon {
  subledger_balance?: string | null;
  gl_balance?: string | null;
  variance?: string | null;
  is_balanced?: boolean | null;
}

export interface ReceivablesReportPayload {
  report_type?: 'receivables';
  as_of_date?: string | null;
  filters?: Record<string, unknown>;
  summary?: AgingBucketTotals;
  by_counterparty?: AgingCounterpartyRow[];
  by_billing_type?: AgingBillingTypeRow[];
  subledger_gl_reconciliation?: ReceivableSubledgerGlRecon | null;
  reconciliation_status?: string | null;
  invoices?: ReceivableInvoiceReportRow[];
}

/**
 * #7 Receivable Aging Report Envelope & Data (`ReceivableAgingController::summary()` / `ReceivableAgingService`).
 */
export interface ReceivableAgingReportData {
  organization_id?: number;
  as_of_date?: string | null;
  timezone?: string | null;
  summary?: AgingBucketTotals;
  aggregation_integrity?: AgingAggregationIntegrity | null;
  by_counterparty?: AgingCounterpartyRow[];
  by_billing_type?: AgingBillingTypeRow[];
  by_billing_period?: AgingBillingPeriodRow[];
}

export interface ReceivableAgingReportEnvelope {
  data: ReceivableAgingReportData;
}

export interface ReceivableAgingDetailItem {
  receivable_id: number;
  receivable_number: string;
  counterparty_id: number;
  counterparty_code: string | null;
  counterparty_name: string | null;
  billing_period: string | null;
  primary_billing_type: { id: number; code: string; name: string } | null;
  billing_types?: Array<{ id: number; code: string; name: string }>;
  issue_date: string | null;
  due_date: string | null;
  days_overdue: number;
  aging_bucket: string;
  aging_bucket_label: string;
  original_amount: string;
  allocated_as_of_date: string;
  reductions_as_of_date: string;
  outstanding_as_of_date: string;
  current_status: string;
}

export interface ReceivableAgingDetailData {
  organization_id?: number;
  as_of_date?: string | null;
  timezone?: string | null;
  summary?: AgingBucketTotals;
  items?: ReceivableAgingDetailItem[];
}

export interface ReceivableAgingDetailEnvelope {
  data: ReceivableAgingDetailData;
}

/**
 * #8 Fund Allocations Report Payload (`FundAllocationReportService::generate()`).
 */
export interface FundAllocationsSummary {
  allocated?: string | null;
  committed?: string | null;
  disbursed?: string | null;
  returned?: string | null;
  net_realized?: string | null;
  gl_carrying_balance?: string | null;
  available_balance?: string | null;
}

export interface FundBankPositionRow {
  bank_account_id: number | null;
  bank_name: string;
  account_number: string | null;
  account_name: string | null;
  total_inflow: string;
  total_outflow: string;
  net_fund_balance: string;
  funds_count: number;
}

export interface FundAllocationReportRow {
  id: number;
  allocation_number: string | null;
  allocation_date: string | null;
  source_type: string;
  fund_id: number;
  fund_code: string | null;
  fund_name: string | null;
  bank_account_id: number | null;
  bank_account_number: string | null;
  allocated_amount: string;
  committed_amount: string;
  disbursed_amount: string;
  returned_amount: string;
  available_amount: string;
  status: string;
  posted_journal_entry_id: number | null;
}

export interface FundAllocationsReportPayload {
  report_type?: 'fund-allocations';
  as_of_date?: string | null;
  filters?: Record<string, unknown>;
  summary?: FundAllocationsSummary;
  reconciliation_status?: string | null;
  gl_reconciliation?: Record<string, unknown> | null;
  by_fund?: RealCashFundRow[];
  by_bank_account?: FundBankPositionRow[];
  by_program?: RealCashProgramPoolRow[];
  allocations?: FundAllocationReportRow[];
}

/**
 * #9 Bank Reconciliation Summary Payload (`BankReconciliationSummaryService::generate()`).
 */
export interface BankReconciliationSessionRow {
  id: number;
  reconciliation_number: string | null;
  reconciliation_date: string | null;
  fiscal_period_code: string | null;
  bank_account_id: number | null;
  bank_name: string | null;
  account_number: string | null;
  statement_opening_balance: string;
  statement_ending_balance: string;
  ledger_ending_balance: string;
  reconciling_items_net: string;
  unexplained_difference: string;
  is_balanced: boolean;
  status: string | null;
}

export interface BankReconciliationsSummary {
  session_count?: number;
  completed_count?: number;
  balanced_count?: number;
}

export interface BankReconciliationsReportPayload {
  report_type?: 'bank-reconciliations';
  filters?: Record<string, unknown>;
  summary?: BankReconciliationsSummary;
  sessions?: BankReconciliationSessionRow[];
}

/**
 * #1 Executive Dashboard Report Payload (`DashboardReportService::generate()`).
 */
export interface DashboardCashPosition {
  is_bank_filtered?: boolean | null;
  total_cash_and_bank_gl?: string | null;
  total_restricted_funds_21xx?: string | null;
  active_program_restricted_funds_21xx?: string | null;
  historical_restricted_funds_21xx?: string | null;
  total_fund_committed?: string | null;
  total_fund_available?: string | null;
  total_unapplied_cash_2200?: string | null;
  total_unrestricted_cash?: string | null;
  spendable_free_cash?: string | null;
  cash_after_active_programs?: string | null;
  receivables_1210_backing_21xx?: string | null;
  employee_advances_1220_kasbon?: string | null;
  net_economic_liquidity_with_ar_and_bon?: string | null;
  liquidity_status?: string | null;
  gl_tie_out_variance?: string | null;
  is_tied_to_gl?: boolean | null;
  by_cash_account?: RealCashAccountRow[];
}

export interface DashboardFinancialPosition {
  total_assets?: string | null;
  total_liabilities?: string | null;
  total_equity?: string | null;
  cumulative_revenue?: string | null;
  cumulative_expense?: string | null;
  cumulative_surplus_deficit?: string | null;
  balance_sheet_variance?: string | null;
  is_balanced?: boolean | null;
}

export interface DashboardPeriodPerformance {
  date_from?: string | null;
  date_to?: string | null;
  period_revenue?: string | null;
  period_expense?: string | null;
  period_surplus_deficit?: string | null;
}

export interface DashboardReceivablesKpi {
  total_receivables_count?: number;
  outstanding_invoices_count?: number;
  total_original_amount?: string | null;
  total_paid_amount?: string | null;
  total_outstanding_amount?: string | null;
  total_overdue_amount?: string | null;
  reconciliation_status?: string | null;
}

export interface DashboardReconciliationKpi {
  session_count?: number;
  completed_count?: number;
  balanced_count?: number;
  unreconciled_bank_transactions_count?: number;
}

export interface DashboardOperationalQueues {
  unclassified_bank_transactions_count?: number;
  unreconciled_bank_transactions_count?: number;
  draft_journal_entries_count?: number;
  pending_fund_allocations_count?: number;
}

export interface DashboardIntegrityStatus {
  balance_sheet_balanced?: boolean | null;
  real_cash_tied_to_gl?: boolean | null;
  receivable_subledger_status?: string | null;
  fund_subledger_status?: string | null;
  all_ledgers_healthy?: boolean | null;
}

export interface DashboardRecentJournal {
  id: number;
  entry_number: string;
  entry_date: string | null;
  entry_type: string;
  status: string;
  description: string | null;
  total_amount: string;
}

export interface DashboardReportPayload {
  report_type?: 'dashboard';
  as_of_date?: string | null;
  filters?: Record<string, unknown>;
  cash_position?: DashboardCashPosition;
  financial_position?: DashboardFinancialPosition;
  period_performance?: DashboardPeriodPerformance;
  receivables_kpi?: DashboardReceivablesKpi;
  reconciliation_kpi?: DashboardReconciliationKpi;
  operational_queues?: DashboardOperationalQueues;
  integrity_status?: DashboardIntegrityStatus;
  recent_posted_journals?: DashboardRecentJournal[];
}

export interface DrillDownResultPayload {
  target_type?: DrillDownTargetType | string;
  target_id?: number;
  target?: {
    type?: string;
    id?: number;
    label?: string;
    [key: string]: unknown;
  };
  account?: {
    id?: number;
    code?: string;
    name?: string;
    account_type?: string;
    opening_balance?: string;
    period_debit?: string;
    period_credit?: string;
    ending_balance?: string;
    [key: string]: unknown;
  };
  fund?: {
    id?: number;
    code?: string;
    name?: string;
    account_code?: string;
    account_name?: string;
    program_name?: string;
    [key: string]: unknown;
  };
  receivable?: {
    id?: number;
    receivable_number?: string;
    outstanding_amount?: string;
    original_amount?: string;
    status?: string;
    counterparty?: { code?: string; name?: string } | null;
    posted_journal_entry_id?: number | null;
    evidence_chain?: Array<Record<string, unknown>>;
    [key: string]: unknown;
  };
  journal_entry?: Record<string, unknown>;
  focused_line?: Record<string, unknown>;
  lines?: Array<Record<string, unknown>>;
  sibling_lines?: Array<Record<string, unknown>>;
  movements?: Array<Record<string, unknown>>;
  allocations?: Array<Record<string, unknown>>;
  evidence_chain?: Array<Record<string, unknown>>;
  business_transaction?: Record<string, unknown> | null;
  bank_transaction?: Record<string, unknown>;
  raw_source?: Record<string, unknown> | null;
  levels?: Record<string, unknown>;
  journal_entries?: Array<Record<string, unknown>>;
  sources?: Array<Record<string, unknown>>;
  bank_transactions?: Array<Record<string, unknown>>;
  raw_sources?: Array<Record<string, unknown>>;
  [key: string]: unknown;
}
