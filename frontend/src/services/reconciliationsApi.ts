import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import type {
  ReconciliationPage,
  ReconciliationRecord,
  UnmatchedDataPayload,
} from '@/types/reconciliations';

export async function fetchReconciliations(params?: {
  page?: number;
  bank_account_id?: number;
  fiscal_period_id?: number;
  status?: string;
}): Promise<ReconciliationPage> {
  const { data } = await apiClient.get<ReconciliationPage>(API_ENDPOINTS.reconciliations.index, {
    params,
  });
  return data;
}

export async function fetchReconciliationDetail(id: number): Promise<ReconciliationRecord> {
  const { data } = await apiClient.get<{ data: ReconciliationRecord }>(
    API_ENDPOINTS.reconciliations.show(id)
  );
  return data.data;
}

export async function createReconciliation(payload: {
  bank_account_id: number;
  fiscal_period_id: number;
  reconciliation_date?: string | null;
  statement_opening_balance?: string | null;
  statement_ending_balance?: string | null;
  notes?: string | null;
}): Promise<{ message: string; data: ReconciliationRecord }> {
  const { data } = await apiClient.post<{ message: string; data: ReconciliationRecord }>(
    API_ENDPOINTS.reconciliations.store,
    payload
  );
  return data;
}

export async function refreshReconciliationBalances(
  id: number
): Promise<{ message: string; data: ReconciliationRecord }> {
  const { data } = await apiClient.post<{ message: string; data: ReconciliationRecord }>(
    API_ENDPOINTS.reconciliations.refreshBalances(id),
    {}
  );
  return data;
}

export async function autoMatchReconciliation(
  id: number,
  l2WindowDays = 3
): Promise<{ message: string; data: Record<string, unknown> }> {
  const { data } = await apiClient.post<{ message: string; data: Record<string, unknown> }>(
    API_ENDPOINTS.reconciliations.autoMatch(id),
    { l2_window_days: l2WindowDays }
  );
  return data;
}

export async function fetchReconciliationUnmatched(id: number): Promise<UnmatchedDataPayload> {
  const { data } = await apiClient.get<{ data: UnmatchedDataPayload }>(
    API_ENDPOINTS.reconciliations.unmatched(id)
  );
  return data.data;
}

export async function manualMatchReconciliationItem(
  id: number,
  payload: {
    bank_transaction_id: number;
    journal_line_id: number;
    evidence?: string | null;
  }
): Promise<{ message: string }> {
  const { data } = await apiClient.post<{ message: string }>(
    API_ENDPOINTS.reconciliations.manualMatch(id),
    payload
  );
  return data;
}

export async function aggregateMatchReconciliationItems(
  id: number,
  payload: {
    bank_transaction_ids: number[];
    journal_line_ids: number[];
    evidence?: string | null;
  }
): Promise<{ message: string }> {
  const { data } = await apiClient.post<{ message: string }>(
    API_ENDPOINTS.reconciliations.aggregateMatch(id),
    payload
  );
  return data;
}

export async function unmatchReconciliationItem(
  id: number,
  itemId: number,
  reason = 'Dilepas oleh operator rekonsiliasi'
): Promise<{ message: string }> {
  const { data } = await apiClient.delete<{ message: string }>(
    API_ENDPOINTS.reconciliations.unmatchItem(id, itemId),
    { params: { reason } }
  );
  return data;
}

export async function storeReconciliationException(
  id: number,
  payload: {
    item_type: string;
    bank_transaction_id?: number | null;
    journal_line_id?: number | null;
    amount?: string | null;
    reconciliation_side?: 'bank' | 'book';
    reason?: string | null;
    notes?: string | null;
  }
): Promise<{ message: string }> {
  const { data } = await apiClient.post<{ message: string }>(
    API_ENDPOINTS.reconciliations.storeException(id),
    payload
  );
  return data;
}

export async function transitionReconciliationException(
  id: number,
  itemId: number,
  action: 'approveException' | 'rejectException' | 'postAdjustment',
  body?: Record<string, unknown>
): Promise<{ message: string }> {
  const { data } = await apiClient.post<{ message: string }>(
    API_ENDPOINTS.reconciliations[action](id, itemId),
    body ?? {}
  );
  return data;
}

export async function transitionReconciliationSession(
  id: number,
  action: 'submit' | 'approve' | 'reject' | 'reopen' | 'cancel',
  body?: Record<string, unknown>
): Promise<{ message: string; data: ReconciliationRecord }> {
  const { data } = await apiClient.post<{ message: string; data: ReconciliationRecord }>(
    API_ENDPOINTS.reconciliations[action](id),
    body ?? {}
  );
  return data;
}

export async function fetchReconciliationReport(id: number): Promise<Record<string, unknown>> {
  const { data } = await apiClient.get<Record<string, unknown>>(
    API_ENDPOINTS.reconciliations.report(id)
  );
  return data;
}
