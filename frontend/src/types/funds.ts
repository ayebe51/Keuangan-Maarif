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

export interface FundRealizationRecord {
  id: number;
  organization_id: number;
  fund_id: number;
  fund_allocation_id: number;
  fund_commitment_id: number | null;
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
