import type { AccountRecord, BankAccountRecord, CounterpartyRecord, FiscalPeriodRecord, ProgramRecord } from '@/types/accounting';

export type FundType = 'restricted' | 'unrestricted' | 'temporarily_restricted';
export type FundWorkflowStatus = 'draft' | 'submitted' | 'approved' | 'rejected' | 'cancelled' | 'reversed' | 'active' | 'released' | string;

export interface FundSummaryMetrics {
  allocated_amount?: string;
  committed_amount?: string;
  disbursed_amount?: string;
  returned_amount?: string;
  available_amount?: string;
  gl_carrying_balance?: string;
}

export interface FundRecord {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  fund_type: FundType | string;
  account_id: number;
  program_id: number | null;
  academic_year: string | null;
  budget_amount: string;
  status: string;
  is_active: boolean;
  description: string | null;
  account?: AccountRecord | null;
  program?: ProgramRecord | null;
  allocations?: FundAllocationRecord[];
}

export interface FundAllocationRecord {
  id: number;
  organization_id: number;
  fund_id: number;
  fiscal_period_id: number | null;
  allocation_number: string;
  allocation_date: string;
  source_type: string;
  allocated_amount: string;
  committed_amount: string;
  disbursed_amount: string;
  returned_amount: string;
  status: FundWorkflowStatus;
  description: string | null;
  created_by: number | null;
  approved_by: number | null;
  fund?: Pick<FundRecord, 'id' | 'code' | 'name' | 'account'> | null;
  fiscal_period?: FiscalPeriodRecord | null;
  bank_account?: BankAccountRecord | null;
}

export interface FundCommitmentRecord {
  id: number;
  organization_id: number;
  fund_id: number;
  fund_allocation_id: number;
  commitment_number: string;
  commitment_date: string;
  expires_at: string | null;
  committed_amount: string;
  released_amount?: string;
  disbursed_amount?: string;
  status: FundWorkflowStatus;
  description: string;
  created_by: number | null;
  approved_by: number | null;
  fund?: Pick<FundRecord, 'id' | 'code' | 'name'> | null;
  allocation?: Pick<FundAllocationRecord, 'id' | 'allocation_number' | 'allocated_amount' | 'committed_amount' | 'disbursed_amount' | 'returned_amount'> | null;
  counterparty?: CounterpartyRecord | null;
}

export type AllocationModelCode =
  | 'per_unit_tariff'
  | 'gross_revenue_percent'
  | 'sub_allocation_internal'
  | 'supplier_discount_cashback'
  | 'commercial_margin';

export type SettlementGateStatus =
  | 'WAITING_SETTLEMENT'
  | 'ELIGIBLE'
  | 'ADVANCE_PAID'
  | 'DISBURSED';

export interface AllocationPolicyRuleRecord {
  id: number;
  organization_id: number;
  allocation_policy_id: number;
  layer_level: number;
  grade_band: string;
  recipient_code: string;
  recipient_name: string;
  is_supplier_advance_eligible: boolean;
  rate_mode: 'FIXED_PER_UNIT' | 'PERCENTAGE' | string;
  rate_value: string;
  target_fund_id: number | null;
  target_account_id: number;
  sort_order: number;
  target_fund?: Pick<FundRecord, 'id' | 'code' | 'name'> | null;
  target_account?: Pick<AccountRecord, 'id' | 'code' | 'name'> | null;
}

export interface AllocationPolicyRecord {
  id: number;
  organization_id: number;
  policy_code: string;
  name: string;
  academic_year: string;
  effective_from: string;
  effective_to: string | null;
  source_type: string;
  allocation_model: AllocationModelCode | string;
  calculation_basis: string;
  requires_full_settlement: boolean;
  allow_supplier_advance: boolean;
  status: 'draft' | 'pending_approval' | 'approved' | 'rejected' | 'archived' | string;
  notes: string | null;
  created_by: number;
  approved_by: number | null;
  approved_at: string | null;
  rules?: AllocationPolicyRuleRecord[];
  creator?: { id: number; name: string } | null;
  approver?: { id: number; name: string } | null;
}

export interface AllocationEntitlementRecord {
  id: number;
  organization_id: number;
  allocation_policy_id: number;
  allocation_policy_rule_id: number;
  receivable_id: number | null;
  fund_allocation_id: number | null;
  counterparty_id: number | null;
  recipient_code: string;
  grade_band: string;
  units_count: number;
  base_amount: string;
  entitled_amount: string;
  disbursed_amount: string;
  is_supplier_advance_eligible: boolean;
  settlement_gate_status: SettlementGateStatus | string;
  idempotency_key: string | null;
  policy?: Pick<
    AllocationPolicyRecord,
    'id' | 'policy_code' | 'name' | 'academic_year' | 'allocation_model' | 'requires_full_settlement' | 'allow_supplier_advance'
  > | null;
  receivable?: { id: number; receivable_number: string; status: string; outstanding_amount: string } | null;
  fund_allocation?: {
    id: number;
    allocation_number: string;
    fund_id: number;
    status: string;
    fund?: Pick<FundRecord, 'id' | 'code' | 'name'> | null;
  } | null;
  counterparty?: CounterpartyRecord | null;
}

export interface AllocationCalculationPreview {
  policy_code: string;
  academic_year: string;
  allocation_model: string;
  calculation_basis_amount: string;
  total_allocated: string;
  lines: Array<{
    rule_id: number;
    layer_level: number;
    grade_band: string;
    recipient_code: string;
    recipient_name: string;
    is_supplier_advance_eligible: boolean;
    rate_mode: string;
    rate_value: string;
    target_fund_id: number | null;
    target_account_id: number;
    computed_amount: string;
  }>;
}

export interface FundRealizationRecord {
  id: number;
  organization_id: number;
  fund_id: number;
  fund_allocation_id: number;
  fund_commitment_id: number | null;
  allocation_entitlement_id?: number | null;
  realization_number: string;
  realization_date: string;
  amount: string;
  returned_amount: string;
  status: FundWorkflowStatus;
  description: string;
  created_by: number | null;
  approved_by: number | null;
  fund?: Pick<FundRecord, 'id' | 'code' | 'name'> | null;
  allocation?: Pick<FundAllocationRecord, 'id' | 'allocation_number' | 'status'> | null;
  entitlement?: Pick<
    AllocationEntitlementRecord,
    'id' | 'recipient_code' | 'settlement_gate_status' | 'entitled_amount' | 'disbursed_amount' | 'is_supplier_advance_eligible'
  > | null;
  bank_account?: BankAccountRecord | null;
  counterparty?: CounterpartyRecord | null;
}

export interface FundReturnRecord {
  id: number;
  organization_id: number;
  fund_id: number;
  fund_allocation_id: number;
  fund_realization_id: number;
  return_number: string;
  return_date: string;
  amount: string;
  reason: string;
  status: FundWorkflowStatus;
  created_by: number | null;
  approved_by: number | null;
  fund?: Pick<FundRecord, 'id' | 'code' | 'name'> | null;
  realization?: Pick<FundRealizationRecord, 'id' | 'realization_number' | 'amount' | 'returned_amount'> | null;
  bank_account?: BankAccountRecord | null;
}

export interface FundPositionRow {
  fund_id: number;
  fund_code: string;
  fund_name: string;
  fund_type?: string;
  allocated?: string;
  committed?: string;
  disbursed?: string;
  returned?: string;
  allocated_amount?: string;
  committed_amount?: string;
  disbursed_amount?: string;
  returned_amount?: string;
  available_amount?: string;
  gl_carrying_balance?: string;
}

export interface FundPositionReport {
  by_fund?: FundPositionRow[];
  totals?: FundSummaryMetrics;
  [key: string]: unknown;
}

export interface FundGlReconciliationReport {
  is_reconciled?: boolean;
  reconciliation_status?: 'BALANCED' | 'DISCREPANCY_DETECTED' | string;
  summary?: {
    total_gl_control_balance?: string;
    total_fund_subledger_balance?: string;
    total_discrepancy?: string;
    is_balanced?: boolean;
  };
  subledger_total?: string;
  gl_21xx_total?: string;
  variance?: string;
  [key: string]: unknown;
}
