import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { triggerBrowserBlobDownload } from '@/services/reportsApi';
import type {
  AttendancePeriodRecord,
  AttendanceRecordRow,
  AttendanceSummaryRow,
  HonorComponentRecord,
  HonorSchemeRecord,
  PayrollDisbursementRecord,
  PayrollReconciliationReport,
  PayrollRunItemRecord,
  PayrollRunRecord,
  StaffHonorAssignmentRecord,
  StaffProfileRecord,
} from '@/types/payroll';

export async function fetchPayrollStaff(params?: { is_active?: string; search?: string }): Promise<StaffProfileRecord[]> {
  const { data } = await apiClient.get<{ data: StaffProfileRecord[] }>(API_ENDPOINTS.payroll.staff.index, { params });
  return data.data ?? [];
}

export async function savePayrollStaff(
  payload: Record<string, unknown>,
  staffId?: number
): Promise<{ message: string; data: StaffProfileRecord }> {
  if (staffId) {
    const { data } = await apiClient.put<{ message: string; data: StaffProfileRecord }>(
      API_ENDPOINTS.payroll.staff.update(staffId),
      payload
    );
    return data;
  }
  const { data } = await apiClient.post<{ message: string; data: StaffProfileRecord }>(
    API_ENDPOINTS.payroll.staff.store,
    payload
  );
  return data;
}

export async function fetchHonorComponents(): Promise<HonorComponentRecord[]> {
  const { data } = await apiClient.get<{ data: HonorComponentRecord[] }>(API_ENDPOINTS.payroll.components.index);
  return data.data ?? [];
}

export async function fetchHonorSchemes(): Promise<HonorSchemeRecord[]> {
  const { data } = await apiClient.get<{ data: HonorSchemeRecord[] }>(API_ENDPOINTS.payroll.schemes.index);
  return data.data ?? [];
}

export async function saveHonorScheme(payload: {
  code: string;
  name: string;
  description?: string;
  effective_from: string;
  effective_to?: string | null;
  submit?: boolean;
  items: Array<{ honor_component_id: number; amount: string; notes?: string }>;
}): Promise<{ message: string; data: HonorSchemeRecord }> {
  const { data } = await apiClient.post<{ message: string; data: HonorSchemeRecord }>(
    API_ENDPOINTS.payroll.schemes.store,
    payload
  );
  return data;
}

export async function approveHonorScheme(id: number): Promise<{ message: string; data: HonorSchemeRecord }> {
  const { data } = await apiClient.post<{ message: string; data: HonorSchemeRecord }>(
    API_ENDPOINTS.payroll.schemes.approve(id)
  );
  return data;
}

export async function fetchHonorAssignments(): Promise<StaffHonorAssignmentRecord[]> {
  const { data } = await apiClient.get<{ data: StaffHonorAssignmentRecord[] }>(
    API_ENDPOINTS.payroll.assignments.index
  );
  return data.data ?? [];
}

export async function createHonorAssignment(payload: {
  staff_profile_id: number;
  honor_scheme_id: number;
  effective_from: string;
  submit?: boolean;
  notes?: string;
}): Promise<{ message: string; data: StaffHonorAssignmentRecord }> {
  const { data } = await apiClient.post<{ message: string; data: StaffHonorAssignmentRecord }>(
    API_ENDPOINTS.payroll.assignments.store,
    payload
  );
  return data;
}

export async function approveHonorAssignment(id: number): Promise<{ message: string; data: StaffHonorAssignmentRecord }> {
  const { data } = await apiClient.post<{ message: string; data: StaffHonorAssignmentRecord }>(
    API_ENDPOINTS.payroll.assignments.approve(id)
  );
  return data;
}

export async function fetchAttendancePeriods(): Promise<AttendancePeriodRecord[]> {
  const { data } = await apiClient.get<{ data: AttendancePeriodRecord[] }>(API_ENDPOINTS.payroll.attendance.periods);
  return data.data ?? [];
}

export async function createAttendancePeriod(payload: {
  period_year: number;
  period_month: number;
  start_date?: string;
  end_date?: string;
  standard_working_days?: number;
  notes?: string;
}): Promise<{ message: string; data: AttendancePeriodRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AttendancePeriodRecord }>(
    API_ENDPOINTS.payroll.attendance.periods,
    payload
  );
  return data;
}

export async function fetchAttendanceRecords(periodId: number): Promise<{
  period: AttendancePeriodRecord;
  summaries: AttendanceSummaryRow[];
  records: AttendanceRecordRow[];
}> {
  const { data } = await apiClient.get<{
    data: {
      period: AttendancePeriodRecord;
      summaries: AttendanceSummaryRow[];
      records: AttendanceRecordRow[];
    };
  }>(API_ENDPOINTS.payroll.attendance.records(periodId));
  return data.data;
}

export async function bulkUpsertAttendanceRecords(
  periodId: number,
  entries: Array<{
    staff_profile_id: number;
    attendance_date: string;
    status: string;
    late_minutes?: number;
    overtime_hours?: string;
    is_half_day?: boolean;
    notes?: string | null;
  }>
): Promise<{ message: string; data: { saved_count: number; period_id: number } }> {
  const { data } = await apiClient.post<{
    message: string;
    data: { saved_count: number; period_id: number };
  }>(API_ENDPOINTS.payroll.attendance.bulkUpsert(periodId), { entries });
  return data;
}

export async function importAttendanceFile(
  periodId: number,
  file: File
): Promise<{ message: string; data: { saved_count: number; period_id: number; detected_format: string } }> {
  const form = new FormData();
  form.append('file', file);
  const { data } = await apiClient.post<{
    message: string;
    data: { saved_count: number; period_id: number; detected_format: string };
  }>(API_ENDPOINTS.payroll.attendance.import(periodId), form, {
    headers: { 'Content-Type': 'multipart/form-data' },
  });
  return data;
}

export async function submitAttendancePeriod(id: number): Promise<{ message: string; data: AttendancePeriodRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AttendancePeriodRecord }>(
    API_ENDPOINTS.payroll.attendance.submit(id)
  );
  return data;
}

export async function approveAttendancePeriod(id: number): Promise<{ message: string; data: AttendancePeriodRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AttendancePeriodRecord }>(
    API_ENDPOINTS.payroll.attendance.approve(id)
  );
  return data;
}

export async function fetchPayrollRuns(): Promise<PayrollRunRecord[]> {
  const { data } = await apiClient.get<{ data: PayrollRunRecord[] }>(API_ENDPOINTS.payroll.runs.index);
  return data.data ?? [];
}

export async function fetchPayrollRunDetail(id: number): Promise<PayrollRunRecord> {
  const { data } = await apiClient.get<{ data: PayrollRunRecord }>(API_ENDPOINTS.payroll.runs.show(id));
  return data.data;
}

export async function createPayrollRunDraft(payload: {
  attendance_period_id: number;
  accrual_date?: string;
  description?: string;
  submit?: boolean;
  idempotency_key?: string;
}): Promise<{ message: string; data: PayrollRunRecord }> {
  const { data } = await apiClient.post<{ message: string; data: PayrollRunRecord }>(
    API_ENDPOINTS.payroll.runs.store,
    payload
  );
  return data;
}

export async function approveAndPostPayrollRun(id: number): Promise<{ message: string; data: PayrollRunRecord }> {
  const { data } = await apiClient.post<{ message: string; data: PayrollRunRecord }>(
    API_ENDPOINTS.payroll.runs.approveAndPost(id)
  );
  return data;
}

export async function cancelPayrollRun(id: number, reason: string): Promise<{ message: string; data: PayrollRunRecord }> {
  const { data } = await apiClient.post<{ message: string; data: PayrollRunRecord }>(
    API_ENDPOINTS.payroll.runs.cancel(id),
    { reason }
  );
  return data;
}

export async function downloadPayrollSlipPdf(runId: number, itemId: number, slipNumber: string): Promise<void> {
  const response = await apiClient.get<Blob>(API_ENDPOINTS.payroll.runs.slipPdf(runId, itemId), {
    responseType: 'blob',
  });
  triggerBrowserBlobDownload(response.data, `slip-honor-${slipNumber}.pdf`);
}

export async function downloadBatchPayrollSlipsPdf(runId: number, runNumber: string): Promise<void> {
  const response = await apiClient.get<Blob>(API_ENDPOINTS.payroll.runs.batchSlipsPdf(runId), {
    responseType: 'blob',
  });
  triggerBrowserBlobDownload(response.data, `slip-honor-batch-${runNumber}.pdf`);
}

export async function fetchMySlips(): Promise<PayrollRunItemRecord[]> {
  const { data } = await apiClient.get<{ data: PayrollRunItemRecord[] }>(API_ENDPOINTS.payroll.mySlips.index);
  return data.data ?? [];
}

export async function downloadMySlipPdf(itemId: number, slipNumber: string): Promise<void> {
  const response = await apiClient.get<Blob>(API_ENDPOINTS.payroll.mySlips.pdf(itemId), {
    responseType: 'blob',
  });
  triggerBrowserBlobDownload(response.data, `slip-honor-${slipNumber}.pdf`);
}

export async function fetchPayrollDisbursements(): Promise<PayrollDisbursementRecord[]> {
  const { data } = await apiClient.get<{ data: PayrollDisbursementRecord[] }>(
    API_ENDPOINTS.payroll.disbursements.index
  );
  return data.data ?? [];
}

export async function createPayrollDisbursement(payload: {
  payroll_run_id: number;
  bank_account_id: number;
  disbursement_date: string;
  payment_method?: 'bank_transfer' | 'cash';
  reference_no?: string;
  notes?: string;
  submit?: boolean;
  idempotency_key?: string;
}): Promise<{ message: string; data: PayrollDisbursementRecord }> {
  const { data } = await apiClient.post<{ message: string; data: PayrollDisbursementRecord }>(
    API_ENDPOINTS.payroll.disbursements.store,
    payload
  );
  return data;
}

export async function approveAndPostDisbursement(
  id: number
): Promise<{ message: string; data: PayrollDisbursementRecord }> {
  const { data } = await apiClient.post<{ message: string; data: PayrollDisbursementRecord }>(
    API_ENDPOINTS.payroll.disbursements.approveAndPost(id)
  );
  return data;
}

export async function downloadDisbursementXlsx(id: number, disbursementNumber: string): Promise<void> {
  const response = await apiClient.get<Blob>(API_ENDPOINTS.payroll.disbursements.exportXlsx(id), {
    responseType: 'blob',
  });
  triggerBrowserBlobDownload(response.data, `transfer-honor-${disbursementNumber}.xlsx`);
}

export async function fetchPayrollReconciliation(asOfDate?: string): Promise<PayrollReconciliationReport> {
  const { data } = await apiClient.get<{ data: PayrollReconciliationReport }>(API_ENDPOINTS.payroll.reconciliation, {
    params: asOfDate ? { as_of_date: asOfDate } : undefined,
  });
  return data.data;
}
