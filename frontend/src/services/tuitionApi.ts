import { apiClient } from '@/services/api';
import { API_ENDPOINTS } from '@/services/endpoints';
import { triggerBrowserBlobDownload } from '@/services/reportsApi';
import type {
  AcademicYearRecord,
  SchoolProfileRecord,
  StudentEnrollmentRecord,
  TuitionBillingBatchRecord,
  TuitionBillingPreviewResponse,
  TuitionImportBatchRecord,
  TuitionImportTypeCode,
  TuitionMatrixReportResponse,
} from '@/types/tuition';

export async function fetchTuitionSchools(params?: {
  school_level?: string;
  affiliation_status?: string;
  district_name?: string;
  has_briva?: string;
  search?: string;
}): Promise<SchoolProfileRecord[]> {
  const { data } = await apiClient.get<{ data: SchoolProfileRecord[] }>(API_ENDPOINTS.tuition.schools.index, {
    params,
  });
  return data.data ?? [];
}

export async function upsertTuitionSchool(
  payload: Partial<SchoolProfileRecord> & {
    name?: string | null;
    code?: string | null;
    npwp?: string | null;
    phone?: string | null;
    email?: string | null;
    address?: string | null;
    school_level: string;
    affiliation_status: string;
    confirm_similar_name?: boolean;
    aliases?: string[];
  },
  counterpartyId?: number
): Promise<{ message: string; data: SchoolProfileRecord }> {
  if (counterpartyId) {
    const { data } = await apiClient.put<{ message: string; data: SchoolProfileRecord }>(
      API_ENDPOINTS.tuition.schools.update(counterpartyId),
      payload
    );
    return data;
  }
  const { data } = await apiClient.post<{ message: string; data: SchoolProfileRecord }>(
    API_ENDPOINTS.tuition.schools.store,
    payload
  );
  return data;
}

export async function fetchAcademicYears(): Promise<AcademicYearRecord[]> {
  const { data } = await apiClient.get<{ data: AcademicYearRecord[] }>(API_ENDPOINTS.tuition.academicYears.index);
  return data.data ?? [];
}

export async function createAcademicYear(payload: {
  code: string;
  name: string;
  start_date: string;
  end_date: string;
  is_active?: boolean;
}): Promise<{ message: string; data: AcademicYearRecord }> {
  const { data } = await apiClient.post<{ message: string; data: AcademicYearRecord }>(
    API_ENDPOINTS.tuition.academicYears.store,
    payload
  );
  return data;
}

export async function fetchEnrollments(params?: {
  academic_year_id?: number;
  semester?: number;
  school_level?: string;
  status?: string;
  search?: string;
}): Promise<StudentEnrollmentRecord[]> {
  const { data } = await apiClient.get<{ data: StudentEnrollmentRecord[] }>(API_ENDPOINTS.tuition.enrollments.index, {
    params,
  });
  return data.data ?? [];
}

export async function saveEnrollmentDraft(payload: {
  counterparty_id: number;
  academic_year_id: number;
  semester: number;
  grade_counts: Record<string, number>;
  notes?: string | null;
}): Promise<{ message: string; data: StudentEnrollmentRecord }> {
  const { data } = await apiClient.post<{ message: string; data: StudentEnrollmentRecord }>(
    API_ENDPOINTS.tuition.enrollments.store,
    payload
  );
  return data;
}

export async function submitEnrollment(id: number): Promise<{ message: string; data: StudentEnrollmentRecord }> {
  const { data } = await apiClient.post<{ message: string; data: StudentEnrollmentRecord }>(
    API_ENDPOINTS.tuition.enrollments.submit(id),
    {}
  );
  return data;
}

export async function approveEnrollment(id: number): Promise<{ message: string; data: StudentEnrollmentRecord }> {
  const { data } = await apiClient.post<{ message: string; data: StudentEnrollmentRecord }>(
    API_ENDPOINTS.tuition.enrollments.approve(id),
    {}
  );
  return data;
}

export async function bulkApproveEnrollments(payload: {
  academic_year_id: number;
  semester: number;
  school_level?: string;
}): Promise<{ message: string; data: { approved_count: number; skipped_self_approval_count: number } }> {
  const { data } = await apiClient.post<{
    message: string;
    data: { approved_count: number; skipped_self_approval_count: number };
  }>(API_ENDPOINTS.tuition.enrollments.bulkApprove, payload);
  return data;
}

export async function previewTuitionImport(payload: {
  import_type: TuitionImportTypeCode;
  file: File;
  academic_year_id?: number;
  semester?: number;
  school_level?: string;
}): Promise<{ message: string; data: TuitionImportBatchRecord }> {
  const form = new FormData();
  form.append('import_type', payload.import_type);
  form.append('file', payload.file);
  if (payload.academic_year_id) form.append('academic_year_id', String(payload.academic_year_id));
  if (payload.semester) form.append('semester', String(payload.semester));
  if (payload.school_level) form.append('school_level', payload.school_level);

  const { data } = await apiClient.post<{ message: string; data: TuitionImportBatchRecord }>(
    API_ENDPOINTS.tuition.imports.preview,
    form,
    { headers: { 'Content-Type': 'multipart/form-data' } }
  );
  return data;
}

export async function fetchTuitionImportDetail(batchId: number): Promise<TuitionImportBatchRecord> {
  const { data } = await apiClient.get<{ data: TuitionImportBatchRecord }>(API_ENDPOINTS.tuition.imports.show(batchId));
  return data.data;
}

export async function commitTuitionImport(
  batchId: number,
  includeWarnings = true
): Promise<{ message: string; data: TuitionImportBatchRecord }> {
  const { data } = await apiClient.post<{ message: string; data: TuitionImportBatchRecord }>(
    API_ENDPOINTS.tuition.imports.commit(batchId),
    { include_warnings: includeWarnings }
  );
  return data;
}

export async function fetchBillingBatches(params?: {
  academic_year_id?: number;
  billing_period?: string;
  school_level?: string;
  status?: string;
}): Promise<TuitionBillingBatchRecord[]> {
  const { data } = await apiClient.get<{ data: TuitionBillingBatchRecord[] }>(
    API_ENDPOINTS.tuition.billingBatches.index,
    { params }
  );
  return data.data ?? [];
}

export async function fetchBillingBatchDetail(id: number): Promise<TuitionBillingBatchRecord> {
  const { data } = await apiClient.get<{ data: TuitionBillingBatchRecord }>(
    API_ENDPOINTS.tuition.billingBatches.show(id)
  );
  return data.data;
}

export async function previewBillingBatch(payload: {
  academic_year_id: number;
  semester: number;
  billing_period: string;
  school_level?: string;
  issue_date?: string;
}): Promise<TuitionBillingPreviewResponse> {
  const { data } = await apiClient.post<{ data: TuitionBillingPreviewResponse }>(
    API_ENDPOINTS.tuition.billingBatches.preview,
    payload
  );
  return data.data;
}

export async function createBillingBatchDraft(payload: {
  academic_year_id: number;
  semester: number;
  billing_period: string;
  school_level?: string;
  issue_date?: string;
  due_date?: string;
  notes?: string;
  idempotency_key?: string;
}): Promise<{ message: string; data: TuitionBillingBatchRecord }> {
  const { data } = await apiClient.post<{ message: string; data: TuitionBillingBatchRecord }>(
    API_ENDPOINTS.tuition.billingBatches.store,
    payload
  );
  return data;
}

export async function submitBillingBatch(id: number): Promise<{ message: string; data: TuitionBillingBatchRecord }> {
  const { data } = await apiClient.post<{ message: string; data: TuitionBillingBatchRecord }>(
    API_ENDPOINTS.tuition.billingBatches.submit(id),
    {}
  );
  return data;
}

export async function approveIssueBillingBatch(id: number): Promise<{ message: string; data: TuitionBillingBatchRecord }> {
  const { data } = await apiClient.post<{ message: string; data: TuitionBillingBatchRecord }>(
    API_ENDPOINTS.tuition.billingBatches.approveIssue(id),
    {}
  );
  return data;
}

export async function cancelBillingBatch(
  id: number,
  reason: string
): Promise<{ message: string; data: TuitionBillingBatchRecord }> {
  const { data } = await apiClient.post<{ message: string; data: TuitionBillingBatchRecord }>(
    API_ENDPOINTS.tuition.billingBatches.cancel(id),
    { reason }
  );
  return data;
}

export async function downloadBrivaExport(
  batchId: number,
  format: 'xls' | 'xlsx' = 'xls',
  type: 'invoice' | 'customer' = 'invoice'
): Promise<string> {
  const response = await apiClient.get<Blob>(API_ENDPOINTS.tuition.billingBatches.exportBriva(batchId), {
    params: { format, type },
    responseType: 'blob',
  });
  const disposition = String(response.headers['content-disposition'] ?? '');
  const filename = /filename="?([^";]+)"?/i.exec(disposition)?.[1] ?? `BRIVA_${type}_${batchId}.${format}`;
  triggerBrowserBlobDownload(response.data, filename);
  return filename;
}

export async function fetchTuitionMatrix(params?: {
  academic_year_id?: number;
  semester?: '1' | '2' | 'all';
  school_level?: string;
  affiliation_status?: string;
  district_name?: string;
  as_of_date?: string;
  search?: string;
}): Promise<TuitionMatrixReportResponse> {
  const { data } = await apiClient.get<{ data: TuitionMatrixReportResponse }>(API_ENDPOINTS.tuition.reports.matrix, {
    params,
  });
  return data.data;
}

export async function downloadTuitionMatrixExport(
  format: 'xlsx' | 'pdf',
  params?: {
    academic_year_id?: number;
    semester?: '1' | '2' | 'all';
    school_level?: string;
    affiliation_status?: string;
    district_name?: string;
    group_by?: 'district' | 'level' | 'none';
    as_of_date?: string;
  }
): Promise<string> {
  const response = await apiClient.get<Blob>(API_ENDPOINTS.tuition.reports.exportMatrix, {
    params: { ...params, format },
    responseType: 'blob',
  });
  const disposition = String(response.headers['content-disposition'] ?? '');
  const filename = /filename="?([^";]+)"?/i.exec(disposition)?.[1] ?? `maarif-iuran-siswa.${format}`;
  triggerBrowserBlobDownload(response.data, filename);
  return filename;
}
