import type { BankAccountRecord, FiscalPeriodRecord } from '@/types/accounting';
import type { PaginatedResponse } from '@/types/transactions';

export type ReconciliationSessionStatus =
  | 'draft'
  | 'in_progress'
  | 'pending_approval'
  | 'completed'
  | 'rejected'
  | 'cancelled'
  | string;

export interface ReconciliationItemRecord {
  id: number;
  reconciliation_id: number;
  bank_transaction_id: number | null;
  journal_line_id: number | null;
  item_type: string;
  match_level?: string | null;
  match_status: string;
  statement_amount?: string | null;
  book_amount?: string | null;
  variance_amount?: string | null;
  amount?: string | null;
  reason?: string | null;
  evidence?: string | null;
  notes?: string | null;
  created_by: number | null;
  approved_by?: number | null;
}

export interface ReconciliationRecord {
  id: number;
  organization_id: number;
  bank_account_id: number;
  fiscal_period_id: number;
  reconciliation_number?: string;
  reconciliation_date: string;
  period_start: string;
  period_end: string;
  statement_opening_balance: string | null;
  statement_ending_balance?: string | null;
  bank_balance?: string | null;
  book_opening_balance?: string | null;
  book_ending_balance?: string | null;
  book_balance?: string | null;
  adjusted_bank_balance?: string | null;
  adjusted_book_balance?: string | null;
  difference?: string | null;
  unexplained_difference?: string | null;
  variance_amount?: string | null;
  status: ReconciliationSessionStatus;
  notes?: string | null;
  created_by: number | null;
  submitted_by?: number | null;
  completed_by?: number | null;
  bank_account?: BankAccountRecord | null;
  fiscal_period?: FiscalPeriodRecord | null;
  items?: ReconciliationItemRecord[];
}

export interface UnmatchedBankTxRow {
  id: number;
  transaction_date: string;
  description: string;
  reference_number: string | null;
  direction: 'IN' | 'OUT' | string;
  amount: string;
}

export interface UnmatchedJournalLineRow {
  id: number;
  journal_entry_id: number;
  entry_number: string;
  entry_date: string;
  reference: string | null;
  entry_description: string;
  debit: string;
  credit: string;
}

export interface UnmatchedDataPayload {
  unmatched_bank_transactions: UnmatchedBankTxRow[];
  unmatched_journal_lines: UnmatchedJournalLineRow[];
}

export type ReconciliationPage = PaginatedResponse<ReconciliationRecord>;
