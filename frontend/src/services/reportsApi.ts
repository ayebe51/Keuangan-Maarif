import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import type {
  DrillDownResultPayload,
  DrillDownTargetType,
  OfficialReportType,
  ReportFilterParams,
} from '@/types/reports';

const REPORT_ENDPOINT_MAP: Record<OfficialReportType, string> = {
  dashboard: API_ENDPOINTS.reports.dashboard,
  'bank-book': API_ENDPOINTS.reports.bankBook,
  'general-journal': API_ENDPOINTS.reports.generalJournal,
  'general-ledger': API_ENDPOINTS.reports.generalLedger,
  'trial-balance': API_ENDPOINTS.reports.trialBalance,
  receivables: API_ENDPOINTS.reports.receivables,
  'receivable-aging': API_ENDPOINTS.reports.receivableAging,
  'fund-allocations': API_ENDPOINTS.reports.fundAllocations,
  'bank-reconciliations': API_ENDPOINTS.reports.bankReconciliations,
  'balance-sheet': API_ENDPOINTS.reports.balanceSheet,
  'activity-statement': API_ENDPOINTS.reports.activityStatement,
  'cash-flow': API_ENDPOINTS.reports.cashFlow,
  'real-cash-breakdown': API_ENDPOINTS.reports.realCashBreakdown,
};

export async function fetchOfficialReport(
  reportType: OfficialReportType,
  params?: ReportFilterParams
): Promise<Record<string, unknown>> {
  const url = REPORT_ENDPOINT_MAP[reportType];
  const { data } = await apiClient.get<Record<string, unknown>>(url, { params });
  return data;
}

export async function fetchForensicDrillDown(params: {
  target_type: DrillDownTargetType;
  target_id: number;
  date_from?: string;
  date_to?: string;
  as_of_date?: string;
  fiscal_period_id?: number;
}): Promise<DrillDownResultPayload> {
  const { data } = await apiClient.get<DrillDownResultPayload>(API_ENDPOINTS.reports.drillDown, {
    params,
  });
  return data;
}

export async function exportOfficialReportBlob(
  reportType: OfficialReportType,
  format: 'pdf' | 'xlsx',
  params?: ReportFilterParams
): Promise<{ blob: Blob; filename: string; mimeType: string }> {
  const response = await apiClient.get<Blob>(API_ENDPOINTS.reports.export(reportType), {
    params: { ...params, format },
    responseType: 'blob',
  });

  const disposition = String(response.headers['content-disposition'] ?? '');
  const filenameMatch = /filename="?([^";]+)"?/i.exec(disposition);
  const filename = filenameMatch?.[1] ?? `laporan-${reportType}.${format}`;
  const mimeType =
    String(response.headers['content-type'] ?? '') ||
    (format === 'pdf'
      ? 'application/pdf'
      : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

  return {
    blob: response.data,
    filename,
    mimeType,
  };
}

export function triggerBrowserBlobDownload(blob: Blob, filename: string): void {
  if (typeof window === 'undefined' || typeof URL.createObjectURL !== 'function') return;
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  link.style.display = 'none';
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
