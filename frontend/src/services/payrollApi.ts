import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { triggerBrowserBlobDownload } from '@/services/reportsApi';
import type {
  AttendanceDeviceRecord,
  AttendanceLocationRecord,
  AttendancePeriodRecord,
  AttendanceRecordRow,
  AttendanceScanEventRecord,
  AttendanceShiftRecord,
  AttendanceSummaryRow,
  HonorComponentRecord,
  HonorSchemeRecord,
  PayrollDisbursementRecord,
  PayrollReconciliationReport,
  PayrollRunItemRecord,
  PayrollRunRecord,
  PwaScannerContext,
  StaffBadgeRecord,
  StaffHonorAssignmentRecord,
  StaffProfileRecord,
} from '@/types/payroll';

export const PWA_DEVICE_TOKEN_STORAGE_KEY = 'maarif_pwa_device_token';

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

// Phase 19: Locations, Shifts WIB, QR Badges, Devices & PWA Scanner APIs

export async function fetchAttendanceLocations(): Promise<AttendanceLocationRecord[]> {
  const { data } = await apiClient.get<{ data: AttendanceLocationRecord[] }>(API_ENDPOINTS.payroll.locations.index);
  return data.data ?? [];
}

export async function saveAttendanceLocation(payload: {
  id?: number;
  code: string;
  name: string;
  address?: string | null;
  latitude: number | string;
  longitude: number | string;
  radius_meters?: number;
  max_gps_accuracy_meters?: number;
  require_strict_geofence?: boolean;
  is_default?: boolean;
  submit?: boolean;
}): Promise<{ message: string; data: AttendanceLocationRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AttendanceLocationRecord }>(
    API_ENDPOINTS.payroll.locations.store,
    payload
  );
  return data;
}

export async function submitAttendanceLocation(id: number): Promise<{ message: string; data: AttendanceLocationRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AttendanceLocationRecord }>(
    API_ENDPOINTS.payroll.locations.submit(id)
  );
  return data;
}

export async function approveAttendanceLocation(id: number): Promise<{ message: string; data: AttendanceLocationRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AttendanceLocationRecord }>(
    API_ENDPOINTS.payroll.locations.approve(id)
  );
  return data;
}

export async function deactivateAttendanceLocation(
  id: number,
  reason: string
): Promise<{ message: string; data: AttendanceLocationRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AttendanceLocationRecord }>(
    API_ENDPOINTS.payroll.locations.deactivate(id),
    { reason }
  );
  return data;
}

export async function fetchAttendanceShifts(): Promise<AttendanceShiftRecord[]> {
  const { data } = await apiClient.get<{ data: AttendanceShiftRecord[] }>(API_ENDPOINTS.payroll.shifts.index);
  return data.data ?? [];
}

export async function saveAttendanceShift(payload: Record<string, unknown>): Promise<{ message: string; data: AttendanceShiftRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AttendanceShiftRecord }>(
    API_ENDPOINTS.payroll.shifts.store,
    payload
  );
  return data;
}

export async function fetchStaffBadges(params?: { staff_profile_id?: number; status?: string }): Promise<StaffBadgeRecord[]> {
  const { data } = await apiClient.get<{ data: StaffBadgeRecord[] }>(API_ENDPOINTS.payroll.badges.index, { params });
  return data.data ?? [];
}

export async function issueStaffBadge(payload: {
  staff_profile_id: number;
  expires_at?: string | null;
}): Promise<{ message: string; data: StaffBadgeRecord; qr_payload: string }> {
  const { data } = await apiClient.post<{ message: string; data: StaffBadgeRecord; qr_payload: string }>(
    API_ENDPOINTS.payroll.badges.issue,
    payload
  );
  return data;
}

export async function revokeStaffBadge(
  id: number,
  reason: string,
  isLost = false
): Promise<{ message: string; data: StaffBadgeRecord }> {
  const { data } = await apiClient.post<{ message: string; data: StaffBadgeRecord }>(
    API_ENDPOINTS.payroll.badges.revoke(id),
    { reason, is_lost: isLost }
  );
  return data;
}

export async function downloadStaffBadgePdf(id: number, badgeUid: string): Promise<void> {
  const response = await apiClient.get<Blob>(API_ENDPOINTS.payroll.badges.cardPdf(id), {
    responseType: 'blob',
  });
  triggerBrowserBlobDownload(response.data, `kartu-id-absensi-${badgeUid}.pdf`);
}

export async function fetchAttendanceDevices(): Promise<AttendanceDeviceRecord[]> {
  const { data } = await apiClient.get<{ data: AttendanceDeviceRecord[] }>(API_ENDPOINTS.payroll.devices.index);
  return data.data ?? [];
}

export async function registerAttendanceDevice(payload: {
  device_code: string;
  device_name: string;
  device_type: 'personal_pwa' | 'office_kiosk';
  bound_staff_profile_id?: number | null;
  attendance_location_id?: number | null;
  require_selfie?: boolean;
}): Promise<{ message: string; data: AttendanceDeviceRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AttendanceDeviceRecord }>(
    API_ENDPOINTS.payroll.devices.store,
    payload
  );
  return data;
}

export async function approveAttendanceDevice(id: number): Promise<{
  message: string;
  data: AttendanceDeviceRecord;
  plain_token: string;
}> {
  const { data } = await apiClient.post<{
    message: string;
    data: AttendanceDeviceRecord;
    plain_token: string;
  }>(API_ENDPOINTS.payroll.devices.approve(id));
  return data;
}

export async function revokeAttendanceDevice(id: number, reason: string): Promise<{ message: string; data: AttendanceDeviceRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AttendanceDeviceRecord }>(
    API_ENDPOINTS.payroll.devices.revoke(id),
    { reason }
  );
  return data;
}

export async function fetchAttendanceScanEvents(params?: {
  verification_status?: string;
  staff_profile_id?: number;
}): Promise<AttendanceScanEventRecord[]> {
  const { data } = await apiClient.get<{ data: AttendanceScanEventRecord[] }>(API_ENDPOINTS.payroll.scanEvents.index, {
    params,
  });
  return data.data ?? [];
}

export async function fetchScanEventSnapshotBlobUrl(eventId: number): Promise<string> {
  const response = await apiClient.get<Blob>(API_ENDPOINTS.payroll.scanEvents.snapshot(eventId), {
    responseType: 'blob',
  });
  return URL.createObjectURL(response.data);
}

export function getStoredPwaDeviceToken(): string {
  if (typeof localStorage === 'undefined') return '';
  return (localStorage.getItem(PWA_DEVICE_TOKEN_STORAGE_KEY) ?? '').trim();
}

export function setStoredPwaDeviceToken(token: string): void {
  if (typeof localStorage === 'undefined') return;
  const trimmed = token.trim();
  if (trimmed === '') {
    localStorage.removeItem(PWA_DEVICE_TOKEN_STORAGE_KEY);
  } else {
    localStorage.setItem(PWA_DEVICE_TOKEN_STORAGE_KEY, trimmed);
  }
}

export async function fetchPwaScannerContext(deviceToken?: string): Promise<PwaScannerContext> {
  const token = (deviceToken ?? getStoredPwaDeviceToken()).trim();
  const { data } = await apiClient.get<{ data: PwaScannerContext }>(API_ENDPOINTS.pwaAttendance.context, {
    headers: token ? { 'X-Device-Token': token } : undefined,
  });
  return data.data;
}

export async function requestPwaScanChallenge(deviceToken?: string): Promise<{
  challenge_nonce: string;
  expires_at: string;
  ttl_seconds: number;
}> {
  const token = (deviceToken ?? getStoredPwaDeviceToken()).trim();
  const { data } = await apiClient.post<{
    data: { challenge_nonce: string; expires_at: string; ttl_seconds: number };
  }>(API_ENDPOINTS.pwaAttendance.challenge, {}, { headers: { 'X-Device-Token': token } });
  return data.data;
}

export async function submitPwaAttendanceScan(
  formData: FormData,
  deviceToken?: string
): Promise<{
  message: string;
  data: {
    idempotent_replay: boolean;
    scan_action: 'check_in' | 'check_out';
    attendance_mode?: 'office' | 'field_duty';
    external_duty_reason?: string | null;
    verification_status: string;
    distance_meters: string | null;
    local_time_wib?: string;
    computed_status?: string;
    computed_late_minutes?: number;
  };
}> {
  const token = (deviceToken ?? getStoredPwaDeviceToken()).trim();
  const { data } = await apiClient.post(API_ENDPOINTS.pwaAttendance.scan, formData, {
    headers: {
      'Content-Type': 'multipart/form-data',
      'X-Device-Token': token,
    },
  });
  return data;
}

export async function fetchPwaMyHistory(): Promise<AttendanceScanEventRecord[]> {
  const { data } = await apiClient.get<{ data: AttendanceScanEventRecord[] }>(API_ENDPOINTS.pwaAttendance.myHistory);
  return data.data ?? [];
}
