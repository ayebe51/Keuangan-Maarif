<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { CalendarPlus, CheckCircle2, ExternalLink, Pencil, Plus, RefreshCw, Upload } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  commitTuitionImport,
  createAcademicYear,
  fetchAcademicYears,
  fetchTuitionImportDetail,
  fetchTuitionSchools,
  previewTuitionImport,
  upsertTuitionSchool,
} from '@/services/tuitionApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type {
  AcademicYearRecord,
  AffiliationStatusCode,
  SchoolLevelCode,
  SchoolProfileRecord,
  TuitionImportBatchRecord,
  TuitionImportRowRecord,
  TuitionImportTypeCode,
} from '@/types/tuition';

const emit = defineEmits<{ changed: [] }>();

const router = useRouter();
const { hasPermission, hasAnyPermission } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const schools = ref<SchoolProfileRecord[]>([]);
const academicYears = ref<AcademicYearRecord[]>([]);

const search = ref('');
const levelFilter = ref('ALL');

const schoolModalOpen = ref(false);
const schoolSaving = ref(false);
const schoolError = ref<string | null>(null);
const editingCounterpartyId = ref<number | undefined>(undefined);
const schoolForm = reactive({
  name: '',
  code: '',
  school_level: 'MI' as SchoolLevelCode,
  affiliation_status: 'murni' as AffiliationStatusCode,
  district_name: '',
  headmaster_name: '',
  phone: '',
  email: '',
  briva_customer_id: '',
  briva_number: '',
});

const ayModalOpen = ref(false);
const aySaving = ref(false);
const ayError = ref<string | null>(null);
const ayForm = reactive({
  code: '2026/2027',
  name: 'Tahun Pelajaran 2026/2027',
  start_date: '2026-07-01',
  end_date: '2027-06-30',
  is_active: true,
});

const importPreviewing = ref(false);
const importCommitting = ref(false);
const importError = ref<string | null>(null);
const importFile = ref<File | null>(null);
const stagedBatch = ref<TuitionImportBatchRecord | null>(null);
const importForm = reactive({
  import_type: 'briva_customers' as TuitionImportTypeCode,
  academic_year_id: '' as string | number,
  semester: 1,
  school_level: 'MI',
});

const canManageMaster = computed(() => hasPermission('tuition.manage_master'));
const canImport = computed(() => hasAnyPermission(['tuition.manage_master', 'tuition.manage_enrollment']));

const schoolColumns: TableColumn[] = [
  { key: 'name', label: 'Madrasah / Sekolah' },
  { key: 'school_level', label: 'Jenjang & Afiliasi' },
  { key: 'district_name', label: 'Kecamatan' },
  { key: 'briva', label: 'BRIVA / ID Pelanggan', mono: true },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const importColumns: TableColumn[] = [
  { key: 'row_number', label: 'Baris', align: 'right', mono: true },
  { key: 'normalized', label: 'Data Normalisasi' },
  { key: 'action', label: 'Aksi Target' },
  { key: 'validation_status', label: 'Validasi' },
];

function asSchool(row: Record<string, unknown>): SchoolProfileRecord {
  return row as unknown as SchoolProfileRecord;
}

function asImportRow(row: Record<string, unknown>): TuitionImportRowRecord {
  return row as unknown as TuitionImportRowRecord;
}

async function loadData() {
  loading.value = true;
  try {
    const [schoolList, ayList] = await Promise.all([
      fetchTuitionSchools({
        school_level: levelFilter.value !== 'ALL' ? levelFilter.value : undefined,
        search: search.value.trim() || undefined,
      }),
      fetchAcademicYears(),
    ]);
    schools.value = schoolList;
    academicYears.value = ayList;
    if (!importForm.academic_year_id && ayList.length > 0) {
      const active = ayList.find((a) => a.is_active && !a.is_closed) ?? ayList.find((a) => !a.is_closed) ?? ayList[0];
      importForm.academic_year_id = active.id;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

function openCreateSchool() {
  editingCounterpartyId.value = undefined;
  schoolError.value = null;
  Object.assign(schoolForm, {
    name: '',
    code: '',
    school_level: 'MI',
    affiliation_status: 'murni',
    district_name: '',
    headmaster_name: '',
    phone: '',
    email: '',
    briva_customer_id: '',
    briva_number: '',
  });
  schoolModalOpen.value = true;
}

function openEditSchool(s: SchoolProfileRecord) {
  editingCounterpartyId.value = s.counterparty_id;
  schoolError.value = null;
  Object.assign(schoolForm, {
    name: s.counterparty?.name ?? '',
    code: s.counterparty?.code ?? '',
    school_level: s.school_level,
    affiliation_status: s.affiliation_status,
    district_name: s.district_name ?? '',
    headmaster_name: s.headmaster_name ?? '',
    phone: s.counterparty?.phone ?? '',
    email: s.counterparty?.email ?? '',
    briva_customer_id: s.briva_customer_id ?? '',
    briva_number: s.briva_number ?? '',
  });
  schoolModalOpen.value = true;
}

async function handleSaveSchool() {
  schoolError.value = null;
  if (!editingCounterpartyId.value && schoolForm.name.trim() === '') {
    schoolError.value = 'Nama madrasah/sekolah wajib diisi.';
    return;
  }
  schoolSaving.value = true;
  try {
    const res = await upsertTuitionSchool(
      {
        name: schoolForm.name.trim() || undefined,
        code: schoolForm.code.trim() || undefined,
        school_level: schoolForm.school_level,
        affiliation_status: schoolForm.affiliation_status,
        district_name: schoolForm.district_name.trim() || null,
        headmaster_name: schoolForm.headmaster_name.trim() || null,
        phone: schoolForm.phone.trim() || null,
        email: schoolForm.email.trim() || null,
        briva_customer_id: schoolForm.briva_customer_id.trim() || null,
        briva_number: schoolForm.briva_number.trim() || null,
      },
      editingCounterpartyId.value
    );
    notify.push(res.message, 'good');
    schoolModalOpen.value = false;
    await loadData();
    emit('changed');
  } catch (err) {
    schoolError.value = extractApiError(err).message;
  } finally {
    schoolSaving.value = false;
  }
}

async function handleCreateAcademicYear() {
  ayError.value = null;
  aySaving.value = true;
  try {
    const res = await createAcademicYear(ayForm);
    notify.push(res.message, 'good');
    ayModalOpen.value = false;
    await loadData();
    emit('changed');
  } catch (err) {
    ayError.value = extractApiError(err).message;
  } finally {
    aySaving.value = false;
  }
}

function onFileSelected(event: Event) {
  const input = event.target as HTMLInputElement;
  importFile.value = input.files?.[0] ?? null;
  importError.value = null;
}

async function handlePreviewImport() {
  importError.value = null;
  if (!importFile.value) {
    importError.value = 'Pilih file .xlsx, .xls, atau .csv terlebih dahulu.';
    return;
  }
  importPreviewing.value = true;
  try {
    const res = await previewTuitionImport({
      import_type: importForm.import_type,
      file: importFile.value,
      academic_year_id:
        importForm.import_type === 'school_enrollments' && importForm.academic_year_id
          ? Number(importForm.academic_year_id)
          : undefined,
      semester:
        importForm.import_type === 'school_enrollments' ? Number(importForm.semester) : undefined,
      school_level:
        importForm.import_type === 'school_enrollments' ? importForm.school_level : undefined,
    });
    stagedBatch.value = await fetchTuitionImportDetail(res.data.id);
    notify.push(res.message, 'good');
  } catch (err) {
    importError.value = extractApiError(err).message;
  } finally {
    importPreviewing.value = false;
  }
}

async function handleCommitImport() {
  if (!stagedBatch.value) return;
  importCommitting.value = true;
  importError.value = null;
  try {
    const res = await commitTuitionImport(stagedBatch.value.id, true);
    stagedBatch.value = res.data;
    notify.push(res.message, 'good');
    await loadData();
    emit('changed');
  } catch (err) {
    importError.value = extractApiError(err).message;
  } finally {
    importCommitting.value = false;
  }
}

onMounted(loadData);
</script>

<template>
  <div class="space-y-5">
    <!-- School Profiles Table -->
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div class="flex flex-wrap items-center gap-2">
          <input
            v-model="search"
            type="search"
            aria-label="Cari madrasah atau nomor BRIVA"
            class="maarif-input !w-auto min-w-[210px]"
            placeholder="Cari madrasah / BRIVA..."
            @keyup.enter="loadData"
          />
          <select
            v-model="levelFilter"
            aria-label="Filter jenjang madrasah"
            class="maarif-input !w-auto min-w-[130px]"
            @change="loadData"
          >
            <option value="ALL">Semua Jenjang</option>
            <option value="RA">RA</option>
            <option value="MI">MI</option>
            <option value="SD">SD</option>
            <option value="MTS">MTs</option>
            <option value="SMP">SMP</option>
            <option value="MA">MA</option>
            <option value="SMA">SMA</option>
            <option value="SMK">SMK</option>
          </select>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <AppButton variant="ghost" size="sm" @click="router.push({ path: '/master-data', query: { tab: 'schools' } })">
            <ExternalLink :size="14" />
            Master Madrasah Terpadu
          </AppButton>
          <AppButton variant="ghost" size="sm" @click="router.push({ path: '/master-data', query: { tab: 'academic-years' } })">
            <ExternalLink :size="14" />
            Kelola Tahun Ajaran
          </AppButton>
          <AppButton v-if="canManageMaster" variant="primary" size="sm" @click="openCreateSchool">
            <Plus :size="15" />
            Tambah Madrasah
          </AppButton>
          <AppButton v-if="canManageMaster" variant="secondary" size="sm" @click="ayModalOpen = true">
            <CalendarPlus :size="15" />
            Tambah Tahun Pelajaran
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="schoolColumns"
        :rows="schools as unknown as Record<string, unknown>[]"
        label="Daftar master profil madrasah dan BRIVA"
        empty-text="Belum ada profil madrasah terdaftar."
      >
        <template #cell-name="{ row }">
          <div class="space-y-0.5">
            <p class="text-xs font-semibold text-[var(--ink)]">
              {{ asSchool(row).counterparty?.name ?? `Madrasah #${asSchool(row).counterparty_id}` }}
            </p>
            <p class="text-xs text-[var(--muted)]">
              {{ asSchool(row).headmaster_name ? `Kepala: ${asSchool(row).headmaster_name}` : asSchool(row).counterparty?.code ?? '-' }}
            </p>
          </div>
        </template>

        <template #cell-school_level="{ row }">
          <div class="flex items-center gap-1.5">
            <StatusPill tone="neutral">{{ asSchool(row).school_level }}</StatusPill>
            <StatusPill :tone="asSchool(row).affiliation_status === 'murni' ? 'good' : 'info'">
              {{ asSchool(row).affiliation_status === 'murni' ? 'Murni' : 'Afiliasi' }}
            </StatusPill>
          </div>
        </template>

        <template #cell-district_name="{ row }">
          <span class="text-xs text-[var(--ink-2)]">{{ asSchool(row).district_name ?? '—' }}</span>
        </template>

        <template #cell-briva="{ row }">
          <div class="text-xs">
            <p class="font-semibold text-[var(--ink)]">{{ asSchool(row).briva_number ?? 'Belum diset' }}</p>
            <p v-if="asSchool(row).briva_customer_id" class="text-xs text-[var(--muted)]">
              Cust ID: {{ asSchool(row).briva_customer_id }}
            </p>
          </div>
        </template>

        <template #cell-actions="{ row }">
          <AppButton
            v-if="canManageMaster"
            variant="ghost"
            size="sm"
            @click="openEditSchool(asSchool(row))"
          >
            <Pencil :size="14" />
            Ubah
          </AppButton>
        </template>
      </DataTable>
    </AppCard>

    <!-- Staging Import Excel/CSV Card -->
    <AppCard v-if="canImport">
      <div class="space-y-4">
        <div>
          <h2 class="text-base font-bold text-[var(--ink)]">Staging Impor Excel / CSV (Aman & Tervalidasi)</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Unggah daftar pelanggan BRIVA atau rekap data jumlah siswa semester untuk diperiksa sebelum masuk ke database.
          </p>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
          <AppField label="Jenis Impor" v-slot="{ id }">
            <select :id="id" v-model="importForm.import_type" class="maarif-input">
              <option value="briva_customers">Master Madrasah & BRIVA</option>
              <option value="school_enrollments">Data Jumlah Siswa Semester</option>
            </select>
          </AppField>

          <AppField
            v-if="importForm.import_type === 'school_enrollments'"
            label="Tahun Pelajaran"
            v-slot="{ id }"
          >
            <select :id="id" v-model="importForm.academic_year_id" class="maarif-input">
              <option v-for="ay in academicYears" :key="ay.id" :value="ay.id" :disabled="ay.is_closed">
                {{ ay.code }}{{ ay.is_closed ? ' (Ditutup)' : '' }}
              </option>
            </select>
          </AppField>

          <AppField
            v-if="importForm.import_type === 'school_enrollments'"
            label="Semester"
            v-slot="{ id }"
          >
            <select :id="id" v-model.number="importForm.semester" class="maarif-input">
              <option :value="1">Semester 1</option>
              <option :value="2">Semester 2</option>
            </select>
          </AppField>

          <AppField label="File (.xlsx, .xls, .csv)" v-slot="{ id }">
            <input
              :id="id"
              type="file"
              accept=".xlsx,.xls,.csv"
              class="maarif-input text-xs file:mr-2 file:rounded file:border-0 file:bg-[var(--card-2)] file:px-2 file:py-1"
              @change="onFileSelected"
            />
          </AppField>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <AppButton variant="gold" size="sm" :loading="importPreviewing" @click="handlePreviewImport">
            <Upload :size="15" />
            Pratinjau & Validasi File
          </AppButton>

          <AppButton
            v-if="stagedBatch && stagedBatch.status === 'previewed' && (stagedBatch.valid_rows + stagedBatch.warning_rows) > 0"
            variant="primary"
            size="sm"
            :loading="importCommitting"
            @click="handleCommitImport"
          >
            <CheckCircle2 :size="15" />
            Terapkan Baris Valid ({{ stagedBatch.valid_rows + stagedBatch.warning_rows }})
          </AppButton>
        </div>

        <div
          v-if="importError"
          role="alert"
          class="p-3 rounded-[10px] bg-[var(--bad-soft)] text-[var(--bad)] text-xs font-medium"
        >
          {{ importError }}
        </div>

        <div v-if="stagedBatch" class="space-y-3 pt-2 border-t border-[var(--line)]">
          <div class="flex flex-wrap items-center gap-2 text-xs">
            <StatusPill tone="good">Valid: {{ stagedBatch.valid_rows }}</StatusPill>
            <StatusPill tone="warn">Peringatan: {{ stagedBatch.warning_rows }}</StatusPill>
            <StatusPill tone="bad">Ditolak: {{ stagedBatch.error_rows }}</StatusPill>
            <StatusPill tone="info">Status: {{ stagedBatch.status }}</StatusPill>
          </div>

          <DataTable
            :columns="importColumns"
            :rows="(stagedBatch.rows ?? []) as unknown as Record<string, unknown>[]"
            label="Pratinjau baris hasil validasi staging impor Excel"
            empty-text="Tidak ada baris yang terbaca pada file."
          >
            <template #cell-normalized="{ row }">
              <div class="text-xs">
                <p class="font-semibold text-[var(--ink)]">
                  {{ String(asImportRow(row).normalized_payload.name ?? asImportRow(row).normalized_payload.school_name ?? '-') }}
                </p>
                <p v-if="asImportRow(row).validation_messages.length > 0" class="text-xs text-[var(--warn)]">
                  {{ asImportRow(row).validation_messages.join(' · ') }}
                </p>
              </div>
            </template>

            <template #cell-action="{ row }">
              <StatusPill tone="neutral">{{ asImportRow(row).action }}</StatusPill>
            </template>

            <template #cell-validation_status="{ row }">
              <StatusPill
                :tone="
                  asImportRow(row).validation_status === 'valid'
                    ? 'good'
                    : asImportRow(row).validation_status === 'warning'
                      ? 'warn'
                      : 'bad'
                "
              >
                {{ asImportRow(row).validation_status }}
              </StatusPill>
            </template>
          </DataTable>
        </div>
      </div>
    </AppCard>

    <!-- Upsert School Profile Modal -->
    <AppModal
      :open="schoolModalOpen"
      :title="editingCounterpartyId ? 'Ubah Profil Madrasah & BRIVA' : 'Tambah Profil Madrasah Baru'"
      size="lg"
      @update:open="(v) => (schoolModalOpen = v)"
    >
      <div class="space-y-3">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <AppField label="Nama Madrasah / Sekolah" required v-slot="{ id }">
            <input :id="id" v-model="schoolForm.name" type="text" class="maarif-input" />
          </AppField>
          <AppField label="Kode Sekolah" v-slot="{ id }">
            <input :id="id" v-model="schoolForm.code" type="text" class="maarif-input" placeholder="Opsional" />
          </AppField>
          <AppField label="Jenjang" required v-slot="{ id }">
            <select :id="id" v-model="schoolForm.school_level" class="maarif-input">
              <option value="RA">RA</option>
              <option value="MI">MI</option>
              <option value="SD">SD</option>
              <option value="MTS">MTs</option>
              <option value="SMP">SMP</option>
              <option value="MA">MA</option>
              <option value="SMA">SMA</option>
              <option value="SMK">SMK</option>
            </select>
          </AppField>
          <AppField label="Status Afiliasi" required v-slot="{ id }">
            <select :id="id" v-model="schoolForm.affiliation_status" class="maarif-input">
              <option value="murni">Murni (100%)</option>
              <option value="afiliasi">Afiliasi (50%)</option>
            </select>
          </AppField>
          <AppField label="Kecamatan" v-slot="{ id }">
            <input :id="id" v-model="schoolForm.district_name" type="text" class="maarif-input" />
          </AppField>
          <AppField label="Nama Kepala Madrasah" v-slot="{ id }">
            <input :id="id" v-model="schoolForm.headmaster_name" type="text" class="maarif-input" />
          </AppField>
          <AppField label="ID Pelanggan BRIVA" v-slot="{ id }">
            <input :id="id" v-model="schoolForm.briva_customer_id" type="text" class="maarif-input font-mono-num" />
          </AppField>
          <AppField label="Nomor VA BRIVA (15 digit)" v-slot="{ id }">
            <input :id="id" v-model="schoolForm.briva_number" type="text" class="maarif-input font-mono-num" />
          </AppField>
        </div>

        <div
          v-if="schoolError"
          role="alert"
          class="p-3 rounded-[10px] bg-[var(--bad-soft)] text-[var(--bad)] text-xs font-medium"
        >
          {{ schoolError }}
        </div>
      </div>

      <template #footer="{ close }">
        <AppButton variant="secondary" @click="close('cancel')">Batal</AppButton>
        <AppButton variant="primary" :loading="schoolSaving" @click="handleSaveSchool">
          Simpan Profil
        </AppButton>
      </template>
    </AppModal>

    <!-- Create Academic Year Modal -->
    <AppModal
      :open="ayModalOpen"
      title="Tambah Tahun Pelajaran"
      @update:open="(v) => (ayModalOpen = v)"
    >
      <div class="space-y-3">
        <AppField label="Kode Tahun Pelajaran" required v-slot="{ id }">
          <input :id="id" v-model="ayForm.code" type="text" class="maarif-input" placeholder="2026/2027" />
        </AppField>
        <AppField label="Nama Tahun Pelajaran" required v-slot="{ id }">
          <input :id="id" v-model="ayForm.name" type="text" class="maarif-input" />
        </AppField>
        <div class="grid grid-cols-2 gap-3">
          <AppField label="Tanggal Mulai" required v-slot="{ id }">
            <input :id="id" v-model="ayForm.start_date" type="date" class="maarif-input" />
          </AppField>
          <AppField label="Tanggal Selesai" required v-slot="{ id }">
            <input :id="id" v-model="ayForm.end_date" type="date" class="maarif-input" />
          </AppField>
        </div>
        <div
          v-if="ayError"
          role="alert"
          class="p-3 rounded-[10px] bg-[var(--bad-soft)] text-[var(--bad)] text-xs font-medium"
        >
          {{ ayError }}
        </div>
      </div>
      <template #footer="{ close }">
        <AppButton variant="secondary" @click="close('cancel')">Batal</AppButton>
        <AppButton variant="primary" :loading="aySaving" @click="handleCreateAcademicYear">
          Simpan
        </AppButton>
      </template>
    </AppModal>
  </div>
</template>
