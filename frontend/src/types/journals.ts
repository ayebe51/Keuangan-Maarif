import type { AccountRecord, BankAccountRecord, CounterpartyRecord, FiscalPeriodRecord, TransactionCategoryRecord } from '@/types/accounting';
import type { BankTransactionRecord, PaginatedResponse } from '@/types/transactions';

export type JournalEntryStatus = 'draft' | 'posted' | 'reversed';
export type JournalEntryType = 'opening_balance' | 'payment' | 'receipt' | 'adjustment' | 'reversal';
export type BusinessTransactionWorkflowStatus = 'draft' | 'approved' | 'posted' | 'rejected' | 'reversed';
export type TransferPairingStatus = 'NONE' | 'PENDING_PAIRING' | 'PAIRING_AMBIGUOUS' | 'PAIRED' | string;

export interface UserSummary {
  id: number;
  name: string;
  email?: string;
}

export interface FundOptionRecord {
  id: number;
  code: string;
  name: string;
  fund_type?: string;
  account_id: number | null;
  is_active: boolean;
}

export interface JournalLineRecord {
  id: number;
  journal_entry_id: number;
  account_id: number;
  line_number: number;
  description: string | null;
  debit: string;
  credit: string;
  bank_account_id: number | null;
  counterparty_id: number | null;
  fund_id: number | null;
  receivable_id: number | null;
  account?: AccountRecord | null;
}

export interface JournalEntryRecord {
  id: number;
  organization_id: number;
  fiscal_period_id: number;
  business_transaction_id: number | null;
  entry_number: string;
  entry_date: string;
  entry_type: JournalEntryType | string;
  reference: string | null;
  description: string;
  status: JournalEntryStatus | string;
  posted_at: string | null;
  posted_by: number | null;
  posted_by_rule_id: number | null;
  reversed_entry_id: number | null;
  created_by: number | null;
  created_at?: string;
  lines?: JournalLineRecord[];
  fiscal_period?: FiscalPeriodRecord | null;
  created_by_user?: UserSummary | null;
  posted_by_user?: UserSummary | null;
  // Laravel serializes camelCase relations in snake_case JSON keys:
  createdBy?: UserSummary | null;
  postedBy?: UserSummary | null;
  reversed_entry?: Pick<JournalEntryRecord, 'id' | 'entry_number' | 'entry_date' | 'status'> | null;
}

export interface PostingErrorPayload {
  error_code?: string;
  message?: string;
  [key: string]: unknown;
}

export interface BusinessTransactionRecord {
  id: number;
  organization_id: number;
  transaction_number: string;
  bank_transaction_id: number | null;
  fiscal_period_id: number | null;
  transaction_date: string;
  value_date: string | null;
  transaction_type: string;
  direction: 'IN' | 'OUT' | 'TRANSFER' | string;
  amount: string;
  counterparty_id: number | null;
  target_account_id: number | null;
  transaction_category_id: number | null;
  fund_id: number | null;
  paired_business_transaction_id: number | null;
  transfer_pairing_status: TransferPairingStatus | null;
  classification_status: string;
  classification_method: string | null;
  classification_confidence: number | null;
  auto_post_eligible: boolean;
  description: string;
  notes: string | null;
  status: BusinessTransactionWorkflowStatus | string;
  posted_journal_entry_id: number | null;
  posted_at: string | null;
  posted_by: number | null;
  posting_error: PostingErrorPayload | null;
  bank_transaction?: (BankTransactionRecord & { bank_account?: BankAccountRecord | null }) | null;
  counterparty?: CounterpartyRecord | null;
  target_account?: AccountRecord | null;
  transaction_category?: TransactionCategoryRecord | null;
  fund?: FundOptionRecord | null;
  journal_entries?: JournalEntryRecord[];
  paired_transaction?: BusinessTransactionRecord | null;
}

export interface PostingActionResponse {
  success?: boolean;
  is_duplicate?: boolean;
  message: string;
  data?: Record<string, unknown>;
  transaction?: BusinessTransactionRecord;
  journal_entry?: JournalEntryRecord | null;
  reversal_journal?: JournalEntryRecord | null;
}

export interface AutoPostBatchResult {
  processed_count?: number;
  posted_count?: number;
  skipped_count?: number;
  exception_count?: number;
  [key: string]: unknown;
}

export interface DetectTransferPairsResult {
  total_checked: number;
  paired_count: number;
  ambiguous_count: number;
  pending_count: number;
}

export interface CreateManualJournalLinePayload {
  account_id: number;
  debit: string;
  credit: string;
  description?: string | null;
  bank_account_id?: number | null;
  counterparty_id?: number | null;
  fund_id?: number | null;
}

export interface CreateManualJournalPayload {
  entry_date: string;
  entry_type: JournalEntryType;
  reference?: string | null;
  description: string;
  lines: CreateManualJournalLinePayload[];
}

export interface ResolveUnappliedCashPayload {
  target_account_id?: number | null;
  counterparty_id?: number | null;
  transaction_type?: string | null;
  notes?: string | null;
}

export type BusinessTransactionPage = PaginatedResponse<BusinessTransactionRecord>;
export type JournalEntryPage = PaginatedResponse<JournalEntryRecord>;

/**
 * Resolves the normalized maker (creator) user ID on a journal entry,
 * supporting both direct `created_by` integer and nested relation payloads.
 */
export function resolveJournalCreatorId(entry: Partial<JournalEntryRecord> | null | undefined): number | null {
  if (!entry) return null;
  if (typeof entry.created_by === 'number') return entry.created_by;
  if (entry.createdBy?.id) return entry.createdBy.id;
  if (entry.created_by_user?.id) return entry.created_by_user.id;
  return null;
}

/**
 * Resolves the human maker name on a journal entry if available.
 */
export function resolveJournalUserName(
  entry: JournalEntryRecord | null | undefined,
  role: 'creator' | 'poster'
): string | null {
  if (!entry) return null;
  if (role === 'creator') {
    const raw = (entry as unknown as { created_by?: unknown; createdBy?: UserSummary | null }).createdBy
      ?? entry.created_by_user;
    if (raw?.name) return raw.name;
    // Laravel snake_case serialization for createdBy relation can overwrite or sit under created_by if not cautious;
    // Check if created_by itself is an object
    const maybeObj = (entry as unknown as { created_by?: unknown }).created_by;
    if (maybeObj && typeof maybeObj === 'object' && 'name' in maybeObj) {
      return String((maybeObj as { name: string }).name);
    }
    return null;
  }
  const rawPoster = (entry as unknown as { postedBy?: UserSummary | null }).postedBy
    ?? entry.posted_by_user;
  if (rawPoster?.name) return rawPoster.name;
  const maybePosterObj = (entry as unknown as { posted_by?: unknown }).posted_by;
  if (maybePosterObj && typeof maybePosterObj === 'object' && 'name' in maybePosterObj) {
    return String((maybePosterObj as { name: string }).name);
  }
  return null;
}

export type ProtectedControlAccountCategory = 'fund' | 'receivable' | 'unapplied_cash' | 'payroll';

export interface ProtectedControlAccountInfo {
  category: ProtectedControlAccountCategory;
  badge: string;
  moduleLabel: string;
  reason: string;
}

/**
 * Single source of truth on the frontend for COA control accounts blocked from
 * direct manual journal creation (mirrors JournalEntryController::assertNoDirectControlAccountPosting).
 */
export const PROTECTED_CONTROL_ACCOUNT_CODES = {
  RECEIVABLE: '1210',
  UNAPPLIED_CASH: '2200',
  PAYROLL: '2300',
} as const;

/**
 * Returns protection metadata if the given account is an isolated subledger control
 * account blocked from direct manual journal posting (1210, 21xx/fund-bound, 2200, 2300).
 */
export function getProtectedControlAccountInfo(
  account: Pick<AccountRecord, 'id' | 'code' | 'is_postable'>,
  fundBoundAccountIds: ReadonlySet<number> | number[] = []
): ProtectedControlAccountInfo | null {
  const bound =
    fundBoundAccountIds instanceof Set
      ? fundBoundAccountIds.has(account.id)
      : (fundBoundAccountIds as number[]).includes(account.id);
  const code = String(account.code ?? '').trim();

  if (bound || (Boolean(account.is_postable) && code.startsWith('21') && code !== PROTECTED_CONTROL_ACCOUNT_CODES.UNAPPLIED_CASH)) {
    return {
      category: 'fund',
      badge: '[Diblokir AD-F05]',
      moduleLabel: 'Modul Dana & Alokasi',
      reason: `Akun kontrol dana ${code} diblokir pada jurnal manual (AD-F05). Gunakan Modul Dana & Alokasi agar saldo GL dan Fund Subledger tetap sinkron.`,
    };
  }

  if (code === PROTECTED_CONTROL_ACCOUNT_CODES.RECEIVABLE) {
    return {
      category: 'receivable',
      badge: '[Diblokir Subledger Piutang]',
      moduleLabel: 'Modul Tagihan & Piutang',
      reason: `Akun kontrol ${code} (Piutang Madrasah) diblokir pada jurnal manual. Gunakan Modul Tagihan & Piutang (Receivable Subledger) agar GL dan Subledger Piutang tetap sinkron.`,
    };
  }

  if (code === PROTECTED_CONTROL_ACCOUNT_CODES.UNAPPLIED_CASH) {
    return {
      category: 'unapplied_cash',
      badge: '[Diblokir Subledger Titipan]',
      moduleLabel: 'Modul Penerimaan & Saldo Kredit',
      reason: `Akun kontrol ${code} (Titipan / Unapplied Cash) diblokir pada jurnal manual. Gunakan Modul Penerimaan Pembayaran & Saldo Kredit agar GL dan Subledger Titipan tetap sinkron.`,
    };
  }

  if (code === PROTECTED_CONTROL_ACCOUNT_CODES.PAYROLL) {
    return {
      category: 'payroll',
      badge: '[Diblokir Subledger Honor]',
      moduleLabel: 'Modul Absensi & Honor Staff',
      reason: `Akun kontrol ${code} (Utang Honor & Gaji Staff) diblokir pada jurnal manual. Gunakan Modul Absensi & Honor Staff.`,
    };
  }

  return null;
}

/**
 * Checks whether an account is blocked from direct manual journal entry (1210, 21xx/fund-bound, 2200, 2300).
 */
export function isProtectedManualJournalAccount(
  account: Pick<AccountRecord, 'id' | 'code' | 'is_postable'>,
  fundBoundAccountIds: ReadonlySet<number> | number[] = []
): boolean {
  return getProtectedControlAccountInfo(account, fundBoundAccountIds) !== null;
}

/**
 * Checks whether an account is a protected Fund Control account under AD-F05
 * (21xx except 2200, or any account explicitly bound to a Fund).
 */
export function isProtectedFundControlAccount(
  account: Pick<AccountRecord, 'id' | 'code' | 'is_postable'>,
  fundBoundAccountIds: ReadonlySet<number> | number[] = []
): boolean {
  return getProtectedControlAccountInfo(account, fundBoundAccountIds)?.category === 'fund';
}
