export type EmploymentTypeCode = 'tetap' | 'kontrak' | 'honorer' | 'magang';
export type HonorComponentTypeCode = 'earning' | 'deduction';
export type HonorSchemeStatusCode = 'draft' | 'pending_approval' | 'active' | 'retired';
export type AttendancePeriodStatusCode = 'open' | 'submitted' | 'approved' | 'locked';
export type AttendanceStatusCode =
  | 'hadir'
  | 'terlambat'
  | 'izin'
  | 'sakit'
  | 'cuti'
  | 'alpa'
  | 'tugas_luar'
  | 'libur';
export type PayrollRunStatusCode =
  | 'draft'
  | 'pending_approval'
  | 'approved'
  | 'partially_disbursed'
  | 'disbursed'
  | 'cancelled';
export type PayrollDisbursementStatusCode = 'draft' | 'pending_approval' | 'posted' | 'cancelled';

export interface StaffProfileRecord {
  id: number;
  organization_id: number;
  counterparty_id: number;
  user_id: number | null;
  employee_code: string;
  nik: string | null;
  full_name: string;
  position_title: string;
  unit_name: string | null;
  employment_type: EmploymentTypeCode;
  join_date: string;
  end_date: string | null;
  work_days_per_week: number;
  bank_name: string | null;
  bank_account_number: string | null;
  bank_account_holder: string | null;
  npwp: string | null;
  ptkp_status: string;
  is_active: boolean;
  user?: { id: number; name: string; email: string } | null;
  honor_assignments?: StaffHonorAssignmentRecord[];
}

export interface HonorComponentRecord {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  component_type: HonorComponentTypeCode;
  deduction_category: string | null;
  calculation_mode: string;
  default_amount: string;
  expense_account_id: number;
  is_taxable: boolean;
  sort_order: number;
  is_active: boolean;
  expense_account?: { id: number; code: string; name: string } | null;
}

export interface HonorSchemeItemRecord {
  id: number;
  honor_scheme_id: number;
  honor_component_id: number;
  amount: string;
  notes: string | null;
  component?: HonorComponentRecord;
}

export interface HonorSchemeRecord {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  description: string | null;
  effective_from: string;
  effective_to: string | null;
  status: HonorSchemeStatusCode;
  rejection_reason: string | null;
  created_by: number | null;
  approved_by: number | null;
  approved_at: string | null;
  items?: HonorSchemeItemRecord[];
  creator?: { id: number; name: string } | null;
  approver?: { id: number; name: string } | null;
}

export interface StaffHonorAssignmentRecord {
  id: number;
  organization_id: number;
  staff_profile_id: number;
  honor_scheme_id: number;
  effective_from: string;
  effective_to: string | null;
  custom_overrides: Record<string, string> | null;
  status: string;
  notes: string | null;
  created_by: number | null;
  approved_by: number | null;
  approved_at: string | null;
  staff_profile?: Pick<StaffProfileRecord, 'id' | 'employee_code' | 'full_name' | 'position_title'>;
  scheme?: Pick<HonorSchemeRecord, 'id' | 'code' | 'name'>;
  creator?: { id: number; name: string } | null;
  approver?: { id: number; name: string } | null;
}

export interface AttendancePeriodRecord {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  period_year: number;
  period_month: number;
  start_date: string;
  end_date: string;
  fiscal_period_id: number | null;
  standard_working_days: number;
  status: AttendancePeriodStatusCode;
  notes: string | null;
  records_count?: number;
  created_by: number | null;
  submitted_by: number | null;
  approved_by: number | null;
  creator?: { id: number; name: string } | null;
  submitter?: { id: number; name: string } | null;
  approver?: { id: number; name: string } | null;
}

export interface AttendanceSummaryRow {
  staff_profile_id: number;
  employee_code: string;
  full_name: string;
  position_title: string;
  record_count: number;
  days_hadir: number;
  days_terlambat: number;
  total_late_minutes: number;
  days_izin: number;
  days_sakit: number;
  days_cuti: number;
  days_alpa: number;
  days_tugas_luar: number;
  total_overtime_hours: string;
  effective_attendance_days: string;
}

export interface AttendanceRecordRow {
  id: number;
  attendance_period_id: number;
  staff_profile_id: number;
  attendance_date: string;
  status: AttendanceStatusCode;
  late_minutes: number;
  overtime_hours: string;
  is_half_day: boolean;
  notes: string | null;
  import_source: string;
  staff_profile?: Pick<StaffProfileRecord, 'id' | 'employee_code' | 'full_name' | 'position_title'>;
}

export interface PayrollRunItemLineRecord {
  id: number;
  component_code: string;
  component_name: string;
  component_type: HonorComponentTypeCode;
  deduction_category: string | null;
  calculation_mode: string;
  quantity: string;
  unit_rate: string;
  line_amount: string;
}

export interface PayrollRunItemRecord {
  id: number;
  payroll_run_id: number;
  staff_profile_id: number;
  slip_number: string;
  days_hadir: number;
  days_terlambat: number;
  total_late_minutes: number;
  days_izin: number;
  days_sakit: number;
  days_cuti: number;
  days_alpa: number;
  days_tugas_luar: number;
  total_overtime_hours: string;
  effective_attendance_days: string;
  gross_earning_amount: string;
  attendance_penalty_amount: string;
  recognized_expense_amount: string;
  withholding_amount: string;
  net_payable_amount: string;
  disbursed_amount: string;
  payment_status: 'unpaid' | 'partial' | 'paid';
  staff_profile?: StaffProfileRecord;
  payroll_run?: Pick<PayrollRunRecord, 'id' | 'run_number' | 'accrual_date' | 'description' | 'status'>;
  lines?: PayrollRunItemLineRecord[];
}

export interface PayrollRunRecord {
  id: number;
  organization_id: number;
  run_number: string;
  attendance_period_id: number;
  fiscal_period_id: number;
  accrual_date: string;
  description: string;
  staff_count: number;
  total_gross_amount: string;
  total_penalty_amount: string;
  total_recognized_expense: string;
  total_withholding_amount: string;
  total_net_payable: string;
  total_disbursed_amount: string;
  status: PayrollRunStatusCode;
  journal_entry_id: number | null;
  created_by: number | null;
  approved_by: number | null;
  approved_at: string | null;
  attendance_period?: AttendancePeriodRecord;
  journal_entry?: { id: number; entry_number: string; status: string } | null;
  creator?: { id: number; name: string } | null;
  approver?: { id: number; name: string } | null;
  items?: PayrollRunItemRecord[];
}

export interface PayrollDisbursementRecord {
  id: number;
  organization_id: number;
  disbursement_number: string;
  payroll_run_id: number;
  bank_account_id: number;
  disbursement_date: string;
  payment_method: 'bank_transfer' | 'cash';
  total_amount: string;
  reference_no: string | null;
  notes: string | null;
  status: PayrollDisbursementStatusCode;
  journal_entry_id: number | null;
  matched_business_transaction_id: number | null;
  created_by: number | null;
  approved_by: number | null;
  payroll_run?: Pick<PayrollRunRecord, 'id' | 'run_number' | 'description' | 'status'>;
  bank_account?: { id: number; bank_name: string; account_number: string } | null;
  journal_entry?: { id: number; entry_number: string; status: string } | null;
  matched_business_transaction?: { id: number; transaction_number: string; status: string } | null;
  creator?: { id: number; name: string } | null;
  approver?: { id: number; name: string } | null;
}

export interface PayrollReconciliationReport {
  organization_id: number;
  as_of_date: string;
  account_code: string;
  subledger_accrued_payable: string;
  subledger_disbursed: string;
  subledger_outstanding_balance: string;
  gl_2300_balance: string;
  discrepancy: string;
  is_balanced: boolean;
  exceptions: Array<{ code: string; message: string; journal_entry_id?: number }>;
}

export type AttendanceLocationStatusCode = 'draft' | 'pending_approval' | 'active' | 'inactive';
export type StaffBadgeStatusCode = 'active' | 'revoked' | 'lost';
export type AttendanceDeviceTypeCode = 'personal_pwa' | 'office_kiosk';
export type AttendanceDeviceStatusCode = 'pending_approval' | 'active' | 'revoked';
export type AttendanceModeCode = 'office' | 'field_duty';

export interface AttendanceLocationRecord {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  address: string | null;
  latitude: string;
  longitude: string;
  radius_meters: number;
  max_gps_accuracy_meters: number;
  require_strict_geofence: boolean;
  is_default: boolean;
  status: AttendanceLocationStatusCode;
  rejection_reason: string | null;
  created_by: number | null;
  approved_by: number | null;
  approved_at: string | null;
  creator?: { id: number; name: string } | null;
  approver?: { id: number; name: string } | null;
}

export interface AttendanceShiftRecord {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  timezone: string;
  work_start_time: string;
  work_end_time: string;
  late_grace_minutes: number;
  scan_cooldown_minutes: number;
  min_checkout_minutes_after_checkin: number;
  is_default: boolean;
  is_active: boolean;
}

export interface StaffBadgeRecord {
  id: number;
  organization_id: number;
  staff_profile_id: number;
  badge_uid: string;
  badge_version: number;
  status: StaffBadgeStatusCode;
  issued_at: string;
  expires_at: string | null;
  revoked_at: string | null;
  revocation_reason: string | null;
  staff_profile?: Pick<StaffProfileRecord, 'id' | 'employee_code' | 'full_name' | 'position_title' | 'unit_name' | 'is_active'>;
  issuer?: { id: number; name: string } | null;
  revoker?: { id: number; name: string } | null;
}

export interface AttendanceDeviceRecord {
  id: number;
  organization_id: number;
  device_code: string;
  device_name: string;
  device_type: AttendanceDeviceTypeCode;
  bound_staff_profile_id: number | null;
  attendance_location_id: number | null;
  require_selfie: boolean;
  status: AttendanceDeviceStatusCode;
  rejection_reason: string | null;
  last_seen_at: string | null;
  created_by: number | null;
  approved_by: number | null;
  approved_at: string | null;
  bound_staff_profile?: Pick<StaffProfileRecord, 'id' | 'employee_code' | 'full_name' | 'position_title'> | null;
  location?: Pick<AttendanceLocationRecord, 'id' | 'code' | 'name' | 'latitude' | 'longitude' | 'radius_meters' | 'status'> | null;
  creator?: { id: number; name: string } | null;
  approver?: { id: number; name: string } | null;
}

export interface AttendanceScanEventRecord {
  id: number;
  organization_id: number;
  attendance_period_id: number | null;
  attendance_record_id: number | null;
  attendance_location_id: number | null;
  staff_profile_id: number | null;
  staff_badge_id: number | null;
  attendance_device_id: number | null;
  attendance_mode?: AttendanceModeCode;
  external_duty_reason?: string | null;
  scan_action: 'check_in' | 'check_out' | 'rejected';
  verification_status: 'accepted' | 'rejected';
  rejection_reason: string | null;
  scanned_at: string;
  computed_status: string | null;
  computed_late_minutes: number;
  latitude: string | null;
  longitude: string | null;
  gps_accuracy_meters: string | null;
  distance_meters: string | null;
  location_flag: 'inside_radius' | 'outside_radius' | 'field_duty_outside' | 'accuracy_rejected' | 'not_provided';
  has_snapshot?: boolean;
  staff_profile?: Pick<StaffProfileRecord, 'id' | 'employee_code' | 'full_name' | 'position_title'> | null;
  location?: Pick<AttendanceLocationRecord, 'id' | 'code' | 'name' | 'radius_meters'> | null;
  device?: Pick<AttendanceDeviceRecord, 'id' | 'device_code' | 'device_name' | 'device_type'> | null;
  badge?: Pick<StaffBadgeRecord, 'id' | 'badge_uid' | 'badge_version'> | null;
}

export interface PwaScannerContext {
  server_time_utc: string;
  server_time_local: string;
  local_date: string;
  timezone: string;
  organization?: { id: number; code: string; name: string } | null;
  device_paired: boolean;
  device: {
    id: number;
    device_code: string;
    device_name: string;
    device_type: AttendanceDeviceTypeCode;
    require_selfie: boolean;
    bound_staff_profile_id: number | null;
  } | null;
  staff: {
    id: number;
    employee_code: string;
    full_name: string;
    position_title: string;
  } | null;
  shift: AttendanceShiftRecord | null;
  location: {
    id: number;
    code: string;
    name: string;
    address: string | null;
    latitude: string;
    longitude: string;
    radius_meters: number;
    max_gps_accuracy_meters: number;
    require_strict_geofence: boolean;
  } | null;
  attendance_period: {
    id: number;
    code: string;
    name: string;
    status: string;
  } | null;
  today_record: {
    id: number;
    status: string;
    check_in_at: string | null;
    check_out_at: string | null;
    late_minutes: number;
    overtime_hours: string;
  } | null;
  attendance_modes?: Array<{ value: AttendanceModeCode; label: string }>;
}
