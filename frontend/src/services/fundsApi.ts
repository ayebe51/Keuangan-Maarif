import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import type {
  AllocationCalculationPreview,
  AllocationEntitlementRecord,
  AllocationPolicyRecord,
  FundAllocationRecord,
  FundCommitmentRecord,
  FundGlReconciliationReport,
  FundPositionReport,
  FundRealizationRecord,
  FundRecord,
  FundReturnRecord,
  FundSummaryMetrics,
} from '@/types/funds';

export async function fetchFunds(params?: { fund_type?: string; status?: string }): Promise<FundRecord[]> {
  const { data } = await apiClient.get<{ data: FundRecord[] }>(API_ENDPOINTS.funds.index, { params });
  return data.data ?? [];
}

export async function fetchFundDetail(id: number): Promise<{ data: FundRecord; summary: FundSummaryMetrics }> {
  const { data } = await apiClient.get<{ data: FundRecord; summary: FundSummaryMetrics }>(
    API_ENDPOINTS.funds.show(id)
  );
  return data;
}

export async function createFund(payload: {
  code: string;
  name: string;
  fund_type: string;
  account_id: number;
  program_id?: number | null;
  academic_year?: string | null;
  budget_amount?: string | null;
  description?: string | null;
}): Promise<{ message: string; data: FundRecord }> {
  const { data } = await apiClient.post<{ message: string; data: FundRecord }>(API_ENDPOINTS.funds.store, payload);
  return data;
}

export async function closeFund(id: number, reason?: string | null): Promise<{ message: string; data: FundRecord }> {
  const { data } = await apiClient.post<{ message: string; data: FundRecord }>(
    API_ENDPOINTS.funds.close(id),
    { reason: reason || null }
  );
  return data;
}

export async function fetchFundPosition(asOfDate?: string): Promise<FundPositionReport> {
  const { data } = await apiClient.get<FundPositionReport>('/reports/fund-position', {
    params: asOfDate ? { as_of_date: asOfDate } : undefined,
  });
  return data;
}

export async function fetchFundGlReconciliation(): Promise<FundGlReconciliationReport> {
  const { data } = await apiClient.get<FundGlReconciliationReport>('/reports/fund-gl-reconciliation');
  return data;
}

export async function fetchFundAllocations(params?: {
  fund_id?: number;
  status?: string;
}): Promise<FundAllocationRecord[]> {
  const { data } = await apiClient.get<{ data: FundAllocationRecord[] }>(
    API_ENDPOINTS.fundAllocations.index,
    { params }
  );
  return data.data ?? [];
}

export async function createFundAllocation(payload: {
  fund_id: number;
  fiscal_period_id?: number | null;
  allocation_date: string;
  source_type: string;
  source_account_id?: number | null;
  bank_account_id?: number | null;
  allocated_amount: string;
  description?: string | null;
}): Promise<{ message: string; data: FundAllocationRecord }> {
  const { data } = await apiClient.post<{ message: string; data: FundAllocationRecord }>(
    API_ENDPOINTS.fundAllocations.store,
    payload
  );
  return data;
}

export async function transitionFundAllocation(
  id: number,
  action: 'submit' | 'approve' | 'reject' | 'cancel' | 'reverse',
  body?: Record<string, unknown>
): Promise<{ message: string; data: FundAllocationRecord }> {
  const { data } = await apiClient.post<{ message: string; data: FundAllocationRecord }>(
    API_ENDPOINTS.fundAllocations[action](id),
    body ?? {}
  );
  return data;
}

export async function fetchFundCommitments(params?: { status?: string }): Promise<FundCommitmentRecord[]> {
  const { data } = await apiClient.get<{ data: FundCommitmentRecord[] }>(
    API_ENDPOINTS.fundCommitments.index,
    { params }
  );
  return data.data ?? [];
}

export async function createFundCommitment(payload: {
  fund_allocation_id: number;
  commitment_date: string;
  expires_at?: string | null;
  counterparty_id?: number | null;
  committed_amount: string;
  description: string;
}): Promise<{ message: string; data: FundCommitmentRecord }> {
  const { data } = await apiClient.post<{ message: string; data: FundCommitmentRecord }>(
    API_ENDPOINTS.fundCommitments.store,
    payload
  );
  return data;
}

export async function transitionFundCommitment(
  id: number,
  action: 'approve' | 'release' | 'cancel',
  body?: Record<string, unknown>
): Promise<{ message: string; data: FundCommitmentRecord }> {
  const { data } = await apiClient.post<{ message: string; data: FundCommitmentRecord }>(
    API_ENDPOINTS.fundCommitments[action](id),
    body ?? {}
  );
  return data;
}

export async function fetchFundRealizations(params?: { status?: string }): Promise<FundRealizationRecord[]> {
  const { data } = await apiClient.get<{ data: FundRealizationRecord[] }>(
    API_ENDPOINTS.fundRealizations.index,
    { params }
  );
  return data.data ?? [];
}

export async function createFundRealization(payload: {
  fund_allocation_id: number;
  fund_commitment_id?: number | null;
  allocation_entitlement_id?: number | null;
  gate_override_reason?: string | null;
  from_committed?: boolean;
  realization_date: string;
  bank_account_id: number;
  counterparty_id?: number | null;
  amount: string;
  description: string;
}): Promise<{ message: string; data: FundRealizationRecord }> {
  const { data } = await apiClient.post<{ message: string; data: FundRealizationRecord }>(
    API_ENDPOINTS.fundRealizations.store,
    payload
  );
  return data;
}

export async function matchBankFundRealizations(): Promise<{ message: string; data?: Record<string, unknown> }> {
  const { data } = await apiClient.post<{ message: string; data?: Record<string, unknown> }>(
    API_ENDPOINTS.fundRealizations.matchBank,
    {}
  );
  return data;
}

export async function transitionFundRealization(
  id: number,
  action: 'submit' | 'approve' | 'reject' | 'cancel' | 'reverse',
  body?: Record<string, unknown>
): Promise<{ message: string; data: FundRealizationRecord }> {
  const { data } = await apiClient.post<{ message: string; data: FundRealizationRecord }>(
    API_ENDPOINTS.fundRealizations[action](id),
    body ?? {}
  );
  return data;
}

export async function fetchFundReturns(params?: { status?: string }): Promise<FundReturnRecord[]> {
  const { data } = await apiClient.get<{ data: FundReturnRecord[] }>(API_ENDPOINTS.fundReturns.index, {
    params,
  });
  return data.data ?? [];
}

export async function createFundReturn(payload: {
  fund_realization_id: number;
  return_date: string;
  bank_account_id: number;
  amount: string;
  reason: string;
}): Promise<{ message: string; data: FundReturnRecord }> {
  const { data } = await apiClient.post<{ message: string; data: FundReturnRecord }>(
    API_ENDPOINTS.fundReturns.store,
    payload
  );
  return data;
}

export async function transitionFundReturn(
  id: number,
  action: 'submit' | 'approve' | 'reject' | 'cancel' | 'reverse',
  body?: Record<string, unknown>
): Promise<{ message: string; data: FundReturnRecord }> {
  const { data } = await apiClient.post<{ message: string; data: FundReturnRecord }>(
    API_ENDPOINTS.fundReturns[action](id),
    body ?? {}
  );
  return data;
}

export async function fetchAllocationPolicies(params?: {
  academic_year?: string;
  source_type?: string;
  status?: string;
}): Promise<AllocationPolicyRecord[]> {
  const { data } = await apiClient.get<{ data: AllocationPolicyRecord[] }>(API_ENDPOINTS.allocationPolicies.index, {
    params,
  });
  return data.data ?? [];
}

export async function createAllocationPolicy(payload: {
  policy_code: string;
  name: string;
  academic_year: string;
  effective_from: string;
  effective_to?: string | null;
  source_type: string;
  allocation_model: string;
  calculation_basis?: string;
  requires_full_settlement?: boolean;
  allow_supplier_advance?: boolean;
  notes?: string | null;
  rules: Array<{
    layer_level?: number;
    grade_band?: string;
    recipient_code: string;
    recipient_name: string;
    is_supplier_advance_eligible?: boolean;
    rate_mode: string;
    rate_value: string;
    target_fund_id?: number | null;
    target_account_id: number;
  }>;
}): Promise<{ message: string; data: AllocationPolicyRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AllocationPolicyRecord }>(
    API_ENDPOINTS.allocationPolicies.store,
    payload
  );
  return data;
}

export async function transitionAllocationPolicy(
  id: number,
  action: 'submit' | 'approve' | 'reject',
  body?: { reason?: string }
): Promise<{ message: string; data: AllocationPolicyRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AllocationPolicyRecord }>(
    API_ENDPOINTS.allocationPolicies[action](id),
    body ?? {}
  );
  return data;
}

export async function previewAllocationPolicyCalculation(
  id: number,
  input: {
    units_count?: number;
    grade_band?: string;
    gross_revenue?: string;
    cost_of_goods?: string;
    direct_costs?: string;
    pool_amount?: string;
    layer_level?: number | null;
  }
): Promise<AllocationCalculationPreview> {
  const { data } = await apiClient.post<{ data: AllocationCalculationPreview }>(
    API_ENDPOINTS.allocationPolicies.preview(id),
    input
  );
  return data.data;
}

export async function accrueAllocationEntitlements(
  id: number,
  payload: {
    fund_allocation_id: number;
    receivable_id?: number | null;
    counterparty_id?: number | null;
    batch_key: string;
    units_count?: number;
    grade_band?: string;
    gross_revenue?: string;
    cost_of_goods?: string;
    direct_costs?: string;
    pool_amount?: string;
    layer_level?: number | null;
  }
): Promise<{ message: string; data: AllocationEntitlementRecord[] }> {
  const { data } = await apiClient.post<{ message: string; data: AllocationEntitlementRecord[] }>(
    API_ENDPOINTS.allocationPolicies.accrue(id),
    payload
  );
  return data;
}

export async function fetchAllocationEntitlements(params?: {
  settlement_gate_status?: string;
  allocation_policy_id?: number;
  fund_allocation_id?: number;
}): Promise<AllocationEntitlementRecord[]> {
  const { data } = await apiClient.get<{ data: AllocationEntitlementRecord[] }>(
    API_ENDPOINTS.allocationEntitlements.index,
    { params }
  );
  return data.data ?? [];
}
