export type SchoolLevelCode = 'RA' | 'MI' | 'SD' | 'MTS' | 'SMP' | 'MA' | 'SMA' | 'SMK';
export type AffiliationStatusCode = 'murni' | 'afiliasi';
export type EnrollmentStatusCode = 'draft' | 'pending_approval' | 'approved' | 'locked';
export type TuitionBillingBatchStatusCode = 'draft' | 'pending_approval' | 'issued' | 'cancelled';
export type TuitionImportTypeCode = 'briva_customers' | 'school_enrollments';
export type TuitionImportStatusCode = 'previewed' | 'committed' | 'failed';

export interface SchoolAliasRef {
  id: number;
  organization_id: number;
  counterparty_id: number;
  alias_name: string;
  source: string;
}

export interface SchoolCounterpartyRef {
  id: number;
  code: string | null;
  name: string;
  npwp?: string | null;
  phone?: string | null;
  email?: string | null;
  address?: string | null;
  is_active: boolean;
  aliases?: SchoolAliasRef[];
}

export interface SimilarSchoolCandidate {
  counterparty_id: number;
  code: string | null;
  name: string;
  school_level: string | null;
  affiliation_status: string | null;
  district_name: string | null;
  briva_number: string | null;
  is_active: boolean;
}

export interface SchoolProfileRecord {
  id: number;
  organization_id: number;
  counterparty_id: number;
  school_level: SchoolLevelCode;
  affiliation_status: AffiliationStatusCode;
  district_name: string | null;
  region_group: string | null;
  headmaster_name: string | null;
  headmaster_phone: string | null;
  briva_customer_id: string | null;
  briva_group_id: string | null;
  briva_group_name: string | null;
  briva_number: string | null;
  briva_registration_no: string | null;
  briva_email_status: string | null;
  is_active: boolean;
  created_by: number | null;
  updated_by: number | null;
  counterparty?: SchoolCounterpartyRef;
}

export interface AcademicYearRecord {
  id: number;
  organization_id: number;
  code: string;
  name: string;
  start_date: string;
  end_date: string;
  is_active: boolean;
  is_closed: boolean;
  closed_at?: string | null;
  closed_by?: number | null;
  created_by: number | null;
  creator?: { id: number; name: string } | null;
  closer?: { id: number; name: string } | null;
}

export interface StudentEnrollmentRecord {
  id: number;
  organization_id: number;
  counterparty_id: number;
  school_profile_id: number | null;
  academic_year_id: number;
  semester: number;
  grade_counts: Record<string, number>;
  total_students: number;
  status: EnrollmentStatusCode;
  notes: string | null;
  created_by: number | null;
  submitted_by: number | null;
  submitted_at: string | null;
  approved_by: number | null;
  approved_at: string | null;
  locked_at: string | null;
  counterparty?: SchoolCounterpartyRef;
  school_profile?: SchoolProfileRecord;
  academic_year?: AcademicYearRecord;
}

export interface TuitionImportRowRecord {
  id: number;
  batch_id: number;
  row_number: number;
  raw_payload: Record<string, unknown>;
  normalized_payload: Record<string, unknown>;
  matched_counterparty_id: number | null;
  matched_counterparty?: SchoolCounterpartyRef | null;
  validation_status: 'valid' | 'warning' | 'error';
  validation_messages: string[];
  action: 'create' | 'update' | 'skip' | 'reject';
}

export interface TuitionImportBatchRecord {
  id: number;
  organization_id: number;
  import_type: TuitionImportTypeCode;
  filename: string;
  academic_year_id: number | null;
  semester: number | null;
  total_rows: number;
  valid_rows: number;
  warning_rows: number;
  error_rows: number;
  status: TuitionImportStatusCode;
  summary: Record<string, unknown> | null;
  uploaded_by: number | null;
  committed_by: number | null;
  committed_at: string | null;
  rows?: TuitionImportRowRecord[];
  academic_year?: AcademicYearRecord | null;
}

export interface TuitionBillingPreviewItem {
  counterparty_id: number;
  counterparty_name: string;
  school_level: string;
  affiliation_status: string;
  enrollment_id: number;
  tariff_version_id: number;
  student_count: number;
  unit_tariff: string;
  computed_amount: string;
  status: 'pending' | 'skipped';
  skip_reason: string | null;
}

export interface TuitionBillingPreviewResponse {
  academic_year_id: number;
  academic_year_code: string;
  semester: number;
  billing_period: string;
  school_level_filter: string;
  issue_date: string;
  billing_type_id: number;
  total_schools: number;
  skipped_zero_students: number;
  skipped_already_billed: number;
  missing_enrollments_count: number;
  missing_enrollments: Array<{ counterparty_id: number; name: string; school_level: string }>;
  total_students: number;
  total_amount: string;
  items: TuitionBillingPreviewItem[];
}

export interface TuitionBillingBatchItemRecord {
  id: number;
  batch_id: number;
  counterparty_id: number;
  enrollment_id: number | null;
  tariff_version_id: number | null;
  student_count: number;
  unit_tariff: string;
  computed_amount: string;
  receivable_id: number | null;
  status: 'pending' | 'issued' | 'skipped';
  skip_reason: string | null;
  counterparty?: SchoolCounterpartyRef & { school_profile?: SchoolProfileRecord };
  receivable?: { id: number; receivable_number: string; status: string; outstanding_amount: string } | null;
}

export interface TuitionBillingBatchRecord {
  id: number;
  organization_id: number;
  batch_number: string;
  academic_year_id: number;
  semester: number;
  billing_period: string;
  school_level_filter: string;
  issue_date: string;
  due_date: string;
  fiscal_period_id: number;
  total_schools: number;
  total_students: number;
  total_amount: string;
  status: TuitionBillingBatchStatusCode;
  notes: string | null;
  cancellation_reason?: string | null;
  created_by: number | null;
  submitted_by?: number | null;
  submitted_at?: string | null;
  approved_by?: number | null;
  approved_at?: string | null;
  academic_year?: AcademicYearRecord;
  items?: TuitionBillingBatchItemRecord[];
}

export interface TuitionMatrixMonthCell {
  billed: string;
  paid: string;
  waived: string;
  outstanding: string;
  status: 'PAID' | 'PARTIALLY_PAID' | 'UNPAID' | 'OVERDUE' | 'NO_BILL';
  receivable_ids: number[];
}

export interface TuitionMatrixRow {
  counterparty_id: number;
  school_profile_id: number;
  school_code: string | null;
  school_name: string;
  school_level: SchoolLevelCode;
  affiliation_status: AffiliationStatusCode;
  district_name: string;
  briva_number: string | null;
  briva_customer_id: string | null;
  student_count: number;
  tariff_rate: string;
  expected_monthly_bill: string;
  months: Record<string, TuitionMatrixMonthCell>;
  total_billed: string;
  total_paid: string;
  total_waived: string;
  total_outstanding: string;
  collection_rate_pct: string;
}

export interface TuitionMatrixGroupSummary {
  school_level?: string;
  district_name?: string;
  affiliation_status?: string;
  school_count: number;
  total_students: number;
  total_billed: string;
  total_paid: string;
  total_waived: string;
  total_outstanding: string;
  collection_rate_pct: string;
}

export interface TuitionMatrixReportResponse {
  report_type: string;
  organization_id: number;
  as_of_date: string;
  academic_year: { id: number; code: string; name: string } | null;
  semester: 1 | 2 | 'all';
  periods: Array<{ code: string; label: string }>;
  rows: TuitionMatrixRow[];
  totals: {
    school_count: number;
    total_students: number;
    total_billed: string;
    total_paid: string;
    total_waived: string;
    total_outstanding: string;
    collection_rate_pct: string;
    by_period: Record<string, { billed: string; paid: string; waived: string; outstanding: string }>;
  };
  summary_by_level: TuitionMatrixGroupSummary[];
  summary_by_district: TuitionMatrixGroupSummary[];
  summary_by_affiliation: TuitionMatrixGroupSummary[];
  reconciliation_tie_out: {
    matrix_outstanding_total: string;
    subledger_entries_outstanding_total: string;
    discrepancy: string;
    is_balanced: boolean;
  };
}
