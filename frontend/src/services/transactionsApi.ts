import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import type {
  BankImportRecord,
  BankRawSourceRecord,
  BankTransactionRecord,
  BankTransactionSplitRecord,
  BusinessTransactionSummary,
  ClassificationRuleRecord,
  ClassificationSuggestionRecord,
  PaginatedResponse,
} from '@/types/transactions';

export async function uploadBankImport(
  payload: {
    file: File;
    bank_account_id: number;
    sheet_name?: string;
    allow_duplicate_file?: boolean;
  },
  onProgress?: (percent: number) => void
): Promise<BankImportRecord> {
  const form = new FormData();
  form.append('file', payload.file);
  form.append('bank_account_id', String(payload.bank_account_id));
  if (payload.sheet_name?.trim()) {
    form.append('sheet_name', payload.sheet_name.trim());
  }
  if (payload.allow_duplicate_file) {
    form.append('allow_duplicate_file', '1');
  }

  const { data } = await apiClient.post<{ data: BankImportRecord }>(API_ENDPOINTS.bankImports.index, form, {
    headers: { 'Content-Type': 'multipart/form-data' },
    onUploadProgress: (evt) => {
      if (onProgress && evt.total && evt.total > 0) {
        onProgress(Math.min(100, Math.round((evt.loaded * 100) / evt.total)));
      }
    },
  });
  return data.data;
}

export async function fetchBankImports(params?: {
  bank_account_id?: number;
  status?: string;
  page?: number;
  per_page?: number;
}): Promise<PaginatedResponse<BankImportRecord>> {
  const { data } = await apiClient.get<PaginatedResponse<BankImportRecord>>(API_ENDPOINTS.bankImports.index, {
    params,
  });
  return data;
}

export async function fetchBankImportRawSources(
  importId: number,
  params?: { status?: string; page?: number; per_page?: number }
): Promise<PaginatedResponse<BankRawSourceRecord>> {
  const { data } = await apiClient.get<PaginatedResponse<BankRawSourceRecord>>(
    API_ENDPOINTS.bankImports.rawSources(importId),
    { params }
  );
  return data;
}

export async function fetchBankImportExceptions(
  importId: number,
  params?: { page?: number; per_page?: number }
): Promise<PaginatedResponse<BankRawSourceRecord>> {
  const { data } = await apiClient.get<PaginatedResponse<BankRawSourceRecord>>(
    API_ENDPOINTS.bankImports.exceptions(importId),
    { params }
  );
  return data;
}

export async function fetchBankTransactions(params?: {
  bank_account_id?: number;
  direction?: 'IN' | 'OUT';
  status?: string;
  reconciliation_status?: string;
  search?: string;
  date_from?: string;
  date_to?: string;
  page?: number;
  per_page?: number;
}): Promise<PaginatedResponse<BankTransactionRecord>> {
  const { data } = await apiClient.get<PaginatedResponse<BankTransactionRecord>>(API_ENDPOINTS.bankTransactions, {
    params,
  });
  return data;
}

export async function fetchBankTransactionDetail(id: number): Promise<BankTransactionRecord> {
  const { data } = await apiClient.get<{ data: BankTransactionRecord }>(`${API_ENDPOINTS.bankTransactions}/${id}`);
  return data.data;
}

export async function fetchUnclassifiedTransactions(params?: {
  bank_account_id?: number;
  direction?: 'IN' | 'OUT';
  page?: number;
  per_page?: number;
}): Promise<PaginatedResponse<BankTransactionRecord>> {
  const { data } = await apiClient.get<PaginatedResponse<BankTransactionRecord>>(
    API_ENDPOINTS.transactions.unclassified,
    { params }
  );
  return data;
}

export async function fetchClassificationSuggestions(params?: {
  page?: number;
  per_page?: number;
}): Promise<PaginatedResponse<ClassificationSuggestionRecord>> {
  const { data } = await apiClient.get<PaginatedResponse<ClassificationSuggestionRecord>>(
    API_ENDPOINTS.transactions.suggestions,
    { params }
  );
  return data;
}

export async function classifyBatchTransactions(
  bankTransactionIds: number[]
): Promise<{ total_processed: number; data: BusinessTransactionSummary[] }> {
  const { data } = await apiClient.post<{ total_processed: number; data: BusinessTransactionSummary[] }>(
    API_ENDPOINTS.transactions.classifyBatch,
    { bank_transaction_ids: bankTransactionIds }
  );
  return data;
}

export async function classifySingleTransaction(id: number): Promise<BusinessTransactionSummary> {
  const { data } = await apiClient.post<{ data: BusinessTransactionSummary }>(API_ENDPOINTS.transactions.classify(id));
  return data.data;
}

export async function applyClassificationSuggestion(id: number): Promise<BusinessTransactionSummary> {
  const { data } = await apiClient.post<{ data: BusinessTransactionSummary }>(
    API_ENDPOINTS.transactions.applySuggestion(id)
  );
  return data.data;
}

export async function rejectClassificationSuggestion(id: number): Promise<void> {
  await apiClient.post(API_ENDPOINTS.transactions.rejectSuggestion(id));
}

export async function manualClassifyTransaction(
  id: number,
  payload: {
    transaction_type: string;
    target_account_id?: number | null;
    counterparty_id?: number | null;
    transaction_category_id?: number | null;
    description?: string | null;
    notes?: string | null;
    save_as_rule?: boolean;
    rule_pattern?: string | null;
  }
): Promise<BusinessTransactionSummary> {
  const { data } = await apiClient.post<{ data: BusinessTransactionSummary }>(
    API_ENDPOINTS.transactions.manualClassify(id),
    payload
  );
  return data.data;
}

export async function fetchClassificationRules(params?: {
  direction?: string;
  is_active?: boolean;
  q?: string;
}): Promise<ClassificationRuleRecord[]> {
  const { data } = await apiClient.get<{ data: ClassificationRuleRecord[] }>(
    API_ENDPOINTS.classificationRules.index,
    { params }
  );
  return data.data ?? [];
}

export async function createClassificationRule(payload: {
  name: string;
  priority?: number;
  is_active?: boolean;
  rule_type?: string;
  direction?: string | null;
  bank_account_id?: number | null;
  pattern: string;
  pattern_type?: string;
  transaction_type: string;
  transaction_category_id?: number | null;
  target_account_id?: number | null;
  counterparty_id?: number | null;
  auto_post?: boolean;
  description?: string | null;
}): Promise<ClassificationRuleRecord> {
  const { data } = await apiClient.post<{ data: ClassificationRuleRecord }>(
    API_ENDPOINTS.classificationRules.index,
    payload
  );
  return data.data;
}

export async function updateClassificationRule(
  id: number,
  payload: Partial<{
    name: string;
    priority: number;
    is_active: boolean;
    rule_type: string;
    direction: string | null;
    bank_account_id: number | null;
    pattern: string;
    pattern_type: string;
    transaction_type: string;
    transaction_category_id: number | null;
    target_account_id: number | null;
    counterparty_id: number | null;
    auto_post: boolean;
    description: string | null;
  }>
): Promise<ClassificationRuleRecord> {
  const { data } = await apiClient.put<{ data: ClassificationRuleRecord }>(
    `${API_ENDPOINTS.classificationRules.index}/${id}`,
    payload
  );
  return data.data;
}

export async function deleteClassificationRule(id: number): Promise<void> {
  await apiClient.delete(`${API_ENDPOINTS.classificationRules.index}/${id}`);
}

export async function reorderClassificationRules(ruleIds: number[]): Promise<void> {
  await apiClient.post(API_ENDPOINTS.classificationRules.reorder, { rule_ids: ruleIds });
}

export async function fetchBankTransactionSplits(
  bankTransactionId: number
): Promise<{ data: BankTransactionSplitRecord[]; parent_amount: string }> {
  const { data } = await apiClient.get<{ data: BankTransactionSplitRecord[]; parent_amount: string }>(
    API_ENDPOINTS.bankTransactionSplits.index(bankTransactionId)
  );
  return data;
}

export async function saveBankTransactionSplits(
  bankTransactionId: number,
  payload: {
    lines: Array<{
      amount: string;
      target_account_id: number;
      counterparty_id?: number | null;
      classification_type?: string;
      description?: string;
    }>;
    notes?: string;
  }
): Promise<{ message: string; data: BankTransactionSplitRecord[] }> {
  const { data } = await apiClient.post<{ message: string; data: BankTransactionSplitRecord[] }>(
    API_ENDPOINTS.bankTransactionSplits.store(bankTransactionId),
    payload
  );
  return data;
}

export async function approveBankTransactionSplits(bankTransactionId: number): Promise<{
  message: string;
  data: { journal_entry: { id: number; entry_number: string; status: string } };
}> {
  const { data } = await apiClient.post<{
    message: string;
    data: { journal_entry: { id: number; entry_number: string; status: string } };
  }>(API_ENDPOINTS.bankTransactionSplits.approvePost(bankTransactionId));
  return data;
}

export async function cancelBankTransactionSplits(
  bankTransactionId: number
): Promise<{ message: string; deleted_count: number }> {
  const { data } = await apiClient.delete<{ message: string; deleted_count: number }>(
    API_ENDPOINTS.bankTransactionSplits.cancel(bankTransactionId)
  );
  return data;
}
