import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import type {
  AccountMappingRecord,
  AccountRecord,
  AccountTreeNode,
  BankAccountRecord,
  CounterpartyAliasRecord,
  CounterpartyRecord,
  FiscalPeriodRecord,
  OpeningBalanceSourceRecord,
  ProgramRecord,
  TransactionCategoryRecord,
} from '@/types/accounting';

export async function fetchAccounts(params?: { account_type?: string; is_postable?: boolean }): Promise<AccountRecord[]> {
  const { data } = await apiClient.get<{ data: AccountRecord[] }>(API_ENDPOINTS.accounts.index, { params });
  return data.data ?? [];
}

export async function fetchAccountTree(): Promise<AccountTreeNode[]> {
  const { data } = await apiClient.get<{ data: AccountTreeNode[] }>(API_ENDPOINTS.accounts.tree);
  return data.data ?? [];
}

export async function createAccount(payload: {
  parent_id?: number | null;
  account_type: string;
  normal_balance?: string;
  code: string;
  name: string;
  description?: string | null;
  is_postable?: boolean;
  sort_order?: number;
}): Promise<AccountRecord> {
  const { data } = await apiClient.post<{ data: AccountRecord }>(API_ENDPOINTS.accounts.store, payload);
  return data.data;
}

export async function updateAccount(
  id: number,
  payload: {
    parent_id?: number | null;
    name?: string;
    description?: string | null;
    is_postable?: boolean;
    is_active?: boolean;
    sort_order?: number;
  }
): Promise<AccountRecord> {
  const { data } = await apiClient.put<{ data: AccountRecord }>(API_ENDPOINTS.accounts.update(id), payload);
  return data.data;
}

export async function fetchAccountMappings(): Promise<AccountMappingRecord[]> {
  const { data } = await apiClient.get<{ data: AccountMappingRecord[] }>(API_ENDPOINTS.accounts.mappings);
  return data.data ?? [];
}

export async function saveAccountMapping(payload: {
  account_id: number;
  mapping_type: string;
  mapping_key: string;
  mapping_value?: string | null;
}): Promise<AccountMappingRecord> {
  const { data } = await apiClient.post<{ data: AccountMappingRecord }>(API_ENDPOINTS.accounts.mappings, payload);
  return data.data;
}

export async function fetchBankAccounts(params?: { type?: string; is_active?: boolean }): Promise<BankAccountRecord[]> {
  const { data } = await apiClient.get<{ data: BankAccountRecord[] }>(API_ENDPOINTS.bankAccounts, { params });
  return data.data ?? [];
}

export async function createBankAccount(payload: {
  bank_name: string;
  account_number: string;
  account_name: string;
  branch?: string | null;
  currency?: string;
  account_id?: number | null;
  type?: string;
  is_active?: boolean;
}): Promise<BankAccountRecord> {
  const { data } = await apiClient.post<{ data: BankAccountRecord }>(API_ENDPOINTS.bankAccounts, payload);
  return data.data;
}

export async function updateBankAccount(
  id: number,
  payload: Partial<{
    bank_name: string;
    account_number: string;
    account_name: string;
    branch: string | null;
    currency: string;
    account_id: number | null;
    type: string;
    is_active: boolean;
  }>
): Promise<BankAccountRecord> {
  const { data } = await apiClient.put<{ data: BankAccountRecord }>(`${API_ENDPOINTS.bankAccounts}/${id}`, payload);
  return data.data;
}

export async function deleteBankAccount(id: number): Promise<void> {
  await apiClient.delete(`${API_ENDPOINTS.bankAccounts}/${id}`);
}

export async function fetchCounterparties(params?: {
  role?: string;
  is_active?: boolean;
  q?: string;
}): Promise<CounterpartyRecord[]> {
  const { data } = await apiClient.get<{ data: CounterpartyRecord[] }>(API_ENDPOINTS.counterparties.index, { params });
  return data.data ?? [];
}

export async function createCounterparty(payload: {
  role: string;
  name: string;
  code?: string | null;
  npwp?: string | null;
  phone?: string | null;
  email?: string | null;
  address?: string | null;
  is_active?: boolean;
  aliases?: string[];
}): Promise<CounterpartyRecord> {
  const { data } = await apiClient.post<{ data: CounterpartyRecord }>(API_ENDPOINTS.counterparties.index, payload);
  return data.data;
}

export async function updateCounterparty(
  id: number,
  payload: Partial<{
    role: string;
    name: string;
    code: string | null;
    npwp: string | null;
    phone: string | null;
    email: string | null;
    address: string | null;
    is_active: boolean;
  }>
): Promise<CounterpartyRecord> {
  const { data } = await apiClient.put<{ data: CounterpartyRecord }>(
    `${API_ENDPOINTS.counterparties.index}/${id}`,
    payload
  );
  return data.data;
}

export async function deleteCounterparty(id: number): Promise<void> {
  await apiClient.delete(`${API_ENDPOINTS.counterparties.index}/${id}`);
}

export async function addCounterpartyAlias(
  counterpartyId: number,
  payload: { alias_name: string; source?: string }
): Promise<CounterpartyAliasRecord> {
  const { data } = await apiClient.post<{ data: CounterpartyAliasRecord }>(
    API_ENDPOINTS.counterparties.aliases(counterpartyId),
    payload
  );
  return data.data;
}

export async function removeCounterpartyAlias(counterpartyId: number, aliasId: number): Promise<void> {
  await apiClient.delete(`${API_ENDPOINTS.counterparties.aliases(counterpartyId)}/${aliasId}`);
}

export async function resolveCounterparty(name: string): Promise<CounterpartyRecord> {
  const { data } = await apiClient.post<{ data: CounterpartyRecord }>(API_ENDPOINTS.counterparties.resolve, { name });
  return data.data;
}

export async function fetchTransactionCategories(params?: {
  direction?: string;
  is_active?: boolean;
}): Promise<TransactionCategoryRecord[]> {
  const { data } = await apiClient.get<{ data: TransactionCategoryRecord[] }>(API_ENDPOINTS.transactionCategories, {
    params,
  });
  return data.data ?? [];
}

export async function createTransactionCategory(payload: {
  code: string;
  name: string;
  direction: string;
  default_debit_account_id?: number | null;
  default_credit_account_id?: number | null;
  description?: string | null;
  is_active?: boolean;
}): Promise<TransactionCategoryRecord> {
  const { data } = await apiClient.post<{ data: TransactionCategoryRecord }>(
    API_ENDPOINTS.transactionCategories,
    payload
  );
  return data.data;
}

export async function updateTransactionCategory(
  id: number,
  payload: Partial<{
    code: string;
    name: string;
    direction: string;
    default_debit_account_id: number | null;
    default_credit_account_id: number | null;
    description: string | null;
    is_active: boolean;
  }>
): Promise<TransactionCategoryRecord> {
  const { data } = await apiClient.put<{ data: TransactionCategoryRecord }>(
    `${API_ENDPOINTS.transactionCategories}/${id}`,
    payload
  );
  return data.data;
}

export async function deleteTransactionCategory(id: number): Promise<void> {
  await apiClient.delete(`${API_ENDPOINTS.transactionCategories}/${id}`);
}

export async function fetchPrograms(params?: { is_active?: boolean; q?: string }): Promise<ProgramRecord[]> {
  const { data } = await apiClient.get<{ data: ProgramRecord[] }>(API_ENDPOINTS.programs, { params });
  return data.data ?? [];
}

export async function createProgram(payload: {
  code: string;
  name: string;
  description?: string | null;
  is_active?: boolean;
}): Promise<ProgramRecord> {
  const { data } = await apiClient.post<{ data: ProgramRecord }>(API_ENDPOINTS.programs, payload);
  return data.data;
}

export async function updateProgram(
  id: number,
  payload: Partial<{
    code: string;
    name: string;
    description: string | null;
    is_active: boolean;
  }>
): Promise<ProgramRecord> {
  const { data } = await apiClient.put<{ data: ProgramRecord }>(`${API_ENDPOINTS.programs}/${id}`, payload);
  return data.data;
}

export async function deleteProgram(id: number): Promise<void> {
  await apiClient.delete(`${API_ENDPOINTS.programs}/${id}`);
}

export async function fetchFiscalPeriods(): Promise<FiscalPeriodRecord[]> {
  const { data } = await apiClient.get<{ data: FiscalPeriodRecord[] }>(API_ENDPOINTS.fiscalPeriods.index);
  return data.data ?? [];
}

export async function createFiscalPeriod(payload: {
  code: string;
  name: string;
  period_type?: string;
  start_date: string;
  end_date: string;
  is_current?: boolean;
}): Promise<FiscalPeriodRecord> {
  const { data } = await apiClient.post<{ data: FiscalPeriodRecord }>(API_ENDPOINTS.fiscalPeriods.store, payload);
  return data.data;
}

export async function closeFiscalPeriod(id: number): Promise<FiscalPeriodRecord> {
  const { data } = await apiClient.post<{ data: FiscalPeriodRecord }>(API_ENDPOINTS.fiscalPeriods.close(id));
  return data.data;
}

export async function reopenFiscalPeriod(id: number, reason: string): Promise<FiscalPeriodRecord> {
  const { data } = await apiClient.post<{ data: FiscalPeriodRecord }>(API_ENDPOINTS.fiscalPeriods.reopen(id), {
    reason,
  });
  return data.data;
}

export async function fetchOpeningBalances(): Promise<OpeningBalanceSourceRecord[]> {
  const { data } = await apiClient.get<{ data: OpeningBalanceSourceRecord[] }>(API_ENDPOINTS.openingBalances);
  return data.data ?? [];
}

export async function createOpeningBalance(payload: {
  bank_account_id?: number | null;
  effective_date: string;
  amount: string;
  direction: 'debit' | 'credit';
  description?: string | null;
}): Promise<OpeningBalanceSourceRecord> {
  const { data } = await apiClient.post<{ data: OpeningBalanceSourceRecord }>(API_ENDPOINTS.openingBalances, payload);
  return data.data;
}

export async function processOpeningBalance(
  id: number,
  accountId?: number | null
): Promise<{ source: OpeningBalanceSourceRecord; journal: { id: number; entry_number: string } }> {
  const { data } = await apiClient.post<{
    data: { source: OpeningBalanceSourceRecord; journal: { id: number; entry_number: string } };
  }>(`${API_ENDPOINTS.openingBalances}/${id}/process`, accountId ? { account_id: accountId } : {});
  return data.data;
}
