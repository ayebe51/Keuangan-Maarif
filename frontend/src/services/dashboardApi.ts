import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import type { CashFlowReportResponse, DashboardReportResponse } from '@/types/accounting';

export interface DashboardFilterParams {
  fiscal_period_id?: number | null;
  as_of_date?: string | null;
  date_from?: string | null;
  date_to?: string | null;
  bank_account_id?: number | null;
}

function cleanParams(params: DashboardFilterParams): Record<string, string | number> {
  const result: Record<string, string | number> = {};
  if (params.fiscal_period_id) result.fiscal_period_id = params.fiscal_period_id;
  if (params.as_of_date) result.as_of_date = params.as_of_date;
  if (params.date_from) result.date_from = params.date_from;
  if (params.date_to) result.date_to = params.date_to;
  if (params.bank_account_id) result.bank_account_id = params.bank_account_id;
  return result;
}

export async function fetchDashboardReport(params: DashboardFilterParams = {}): Promise<DashboardReportResponse> {
  const { data } = await apiClient.get<DashboardReportResponse>(API_ENDPOINTS.reports.dashboard, {
    params: cleanParams(params),
  });
  return data;
}

export async function fetchCashFlowReport(params: DashboardFilterParams = {}): Promise<CashFlowReportResponse> {
  const { data } = await apiClient.get<CashFlowReportResponse>(API_ENDPOINTS.reports.cashFlow, {
    params: cleanParams(params),
  });
  return data;
}
