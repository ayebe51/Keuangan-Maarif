import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import type {
  AutoPostBatchResult,
  BusinessTransactionPage,
  BusinessTransactionRecord,
  CreateManualJournalPayload,
  DetectTransferPairsResult,
  FundOptionRecord,
  JournalEntryPage,
  JournalEntryRecord,
  PostingActionResponse,
  ResolveUnappliedCashPayload,
} from '@/types/journals';

export async function fetchBusinessTransactions(params?: {
  page?: number;
  per_page?: number;
  status?: string;
  transaction_type?: string;
  direction?: string;
  classification_status?: string;
}): Promise<BusinessTransactionPage> {
  const { data } = await apiClient.get<BusinessTransactionPage>(API_ENDPOINTS.businessTransactions.index, {
    params,
  });
  return data;
}

export async function fetchBusinessTransactionDetail(id: number): Promise<BusinessTransactionRecord> {
  const { data } = await apiClient.get<{ data: BusinessTransactionRecord }>(
    API_ENDPOINTS.businessTransactions.show(id)
  );
  return data.data;
}

export async function fetchPendingPostingQueue(params?: {
  page?: number;
  per_page?: number;
}): Promise<BusinessTransactionPage> {
  const { data } = await apiClient.get<BusinessTransactionPage>(
    API_ENDPOINTS.businessTransactions.pendingPosting,
    { params }
  );
  return data;
}

export async function fetchPostingExceptionsQueue(params?: {
  page?: number;
  per_page?: number;
}): Promise<BusinessTransactionPage> {
  const { data } = await apiClient.get<BusinessTransactionPage>(
    API_ENDPOINTS.businessTransactions.postingExceptions,
    { params }
  );
  return data;
}

export async function executeAutoPostBatch(limit = 50): Promise<{
  message: string;
  data: AutoPostBatchResult;
}> {
  const { data } = await apiClient.post<{ message: string; data: AutoPostBatchResult }>(
    API_ENDPOINTS.businessTransactions.autoPostBatch,
    { limit }
  );
  return data;
}

export async function approveAndPostBusinessTransaction(id: number): Promise<PostingActionResponse> {
  const { data } = await apiClient.post<PostingActionResponse>(
    API_ENDPOINTS.businessTransactions.approveAndPost(id),
    {}
  );
  return data;
}

export async function rejectBusinessTransaction(id: number, reason: string): Promise<PostingActionResponse> {
  const { data } = await apiClient.post<PostingActionResponse>(
    API_ENDPOINTS.businessTransactions.reject(id),
    { reason }
  );
  return data;
}

export async function reverseBusinessTransaction(
  id: number,
  payload: { reason: string; reversal_date?: string | null }
): Promise<PostingActionResponse> {
  const { data } = await apiClient.post<PostingActionResponse>(
    API_ENDPOINTS.businessTransactions.reverse(id),
    payload
  );
  return data;
}

export async function fetchTransferReviewQueue(params?: {
  page?: number;
  per_page?: number;
}): Promise<BusinessTransactionPage> {
  const { data } = await apiClient.get<BusinessTransactionPage>(
    API_ENDPOINTS.businessTransactions.transferQueue,
    { params }
  );
  return data;
}

export async function detectTransferPairs(): Promise<{
  message: string;
  data: DetectTransferPairsResult;
}> {
  const { data } = await apiClient.post<{ message: string; data: DetectTransferPairsResult }>(
    API_ENDPOINTS.businessTransactions.detectTransferPairs,
    {}
  );
  return data;
}

export async function pairTransferTransaction(
  id: number,
  pairedTransactionId: number
): Promise<PostingActionResponse> {
  const { data } = await apiClient.post<PostingActionResponse>(
    API_ENDPOINTS.businessTransactions.pairTransfer(id),
    { paired_transaction_id: pairedTransactionId }
  );
  return data;
}

export async function unpairTransferTransaction(id: number): Promise<{ message: string }> {
  const { data } = await apiClient.post<{ message: string }>(
    API_ENDPOINTS.businessTransactions.unpairTransfer(id),
    {}
  );
  return data;
}

export async function fetchUnappliedCashQueue(params?: {
  page?: number;
  per_page?: number;
}): Promise<BusinessTransactionPage> {
  const { data } = await apiClient.get<BusinessTransactionPage>(
    API_ENDPOINTS.businessTransactions.unappliedCashQueue,
    { params }
  );
  return data;
}

export async function resolveUnappliedCash(
  id: number,
  payload: ResolveUnappliedCashPayload
): Promise<{ message: string; data: BusinessTransactionRecord }> {
  const { data } = await apiClient.post<{ message: string; data: BusinessTransactionRecord }>(
    API_ENDPOINTS.businessTransactions.resolveUnappliedCash(id),
    payload
  );
  return data;
}

export async function fetchJournalEntries(params?: {
  page?: number;
  status?: string;
  entry_type?: string;
  fiscal_period_id?: number;
}): Promise<JournalEntryPage> {
  const { data } = await apiClient.get<JournalEntryPage>(API_ENDPOINTS.journalEntries.index, {
    params,
  });
  return data;
}

export async function fetchJournalEntryDetail(id: number): Promise<JournalEntryRecord> {
  const { data } = await apiClient.get<{ data: JournalEntryRecord }>(
    API_ENDPOINTS.journalEntries.show(id)
  );
  return data.data;
}

export async function createManualJournal(
  payload: CreateManualJournalPayload
): Promise<{ message: string; data: JournalEntryRecord }> {
  const { data } = await apiClient.post<{ message: string; data: JournalEntryRecord }>(
    API_ENDPOINTS.journalEntries.store,
    payload
  );
  return data;
}

export async function postJournalEntry(
  id: number
): Promise<{ message: string; data: JournalEntryRecord }> {
  const { data } = await apiClient.post<{ message: string; data: JournalEntryRecord }>(
    API_ENDPOINTS.journalEntries.post(id),
    {}
  );
  return data;
}

export async function reverseJournalEntry(
  id: number,
  payload: { reason: string; reversal_date?: string | null }
): Promise<{ message: string; data: JournalEntryRecord }> {
  const { data } = await apiClient.post<{ message: string; data: JournalEntryRecord }>(
    API_ENDPOINTS.journalEntries.reverse(id),
    payload
  );
  return data;
}

export async function fetchFundOptions(): Promise<FundOptionRecord[]> {
  try {
    const { data } = await apiClient.get<{ data: FundOptionRecord[] }>(API_ENDPOINTS.funds.index, {
      params: { is_active: true },
    });
    return data.data ?? [];
  } catch {
    // Users with journal.create who lack fund.view fall back cleanly to 21xx prefix guard
    return [];
  }
}
