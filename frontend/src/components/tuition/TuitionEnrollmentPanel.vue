<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { CheckCheck, CheckCircle2, Lock, Pencil, Plus, RefreshCw, Send } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  approveEnrollment,
  bulkApproveEnrollments,
  fetchAcademicYears,
  fetchEnrollments,
  fetchTuitionSchools,
  saveEnrollmentDraft,
  submitEnrollment,
} from '@/services/tuitionApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type {
  AcademicYearRecord,
  SchoolLevelCode,
  SchoolProfileRecord,
  StudentEnrollmentRecord,
} from '@/types/tuition';

const emit = defineEmits<{ changed: [] }>();

const { hasPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const busyId = ref<number | null>(null);
const bulkBusy = ref(false);
const bulkConfirmOpen = ref(false);

const enrollments = ref<StudentEnrollmentRecord[]>([]);
const academicYears = ref<AcademicYearRecord[]>([]);
const schools = ref<SchoolProfileRecord[]>([]);

const filters = reactive({
  academic_year_id: '' as string | number,
  semester: 1,
  school_level: 'ALL',
  status: '',
  search: '',
});

const editOpen = ref(false);
const saving = ref(false);
const formError = ref<string | null>(null);
const editForm = reactive({
  counterparty_id: '' as string | number,
  academic_year_id: '' as string | number,
  semester: 1,
  grade_counts: {} as Record<string, number>,
  notes: '',
});

const canManage = computed(() => hasPermission('tuition.manage_enrollment'));
const canApprove = computed(() => hasPermission('tuition.approve'));

const columns: TableColumn[] = [
  { key: 'counterparty', label: 'Madrasah / Sekolah' },
  { key: 'semester', label: 'Semester' },
  { key: 'grade_counts', label: 'Rincian Kelas' },
  { key: 'total_students', label: 'Total Siswa', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asEnrollment(row: Record<string, unknown>): StudentEnrollmentRecord {
  return row as unknown as StudentEnrollmentRecord;
}

function gradeKeysForLevel(level: SchoolLevelCode | undefined): string[] {
  if (!level) return ['1', '2', '3', '4', '5', '6'];
  if (level === 'RA') return ['A', 'B'];
  if (level === 'MI' || level === 'SD') return ['1', '2', '3', '4', '5', '6'];
  if (level === 'MTS' || level === 'SMP') return ['VII', 'VIII', 'IX'];
  return ['X', 'XI', 'XII'];
}

const selectedSchoolProfile = computed(() =>
  schools.value.find((s) => s.counterparty_id === Number(editForm.counterparty_id))
);

const previewTotalStudents = computed(() =>
  Object.values(editForm.grade_counts).reduce((sum, n) => sum + Math.max(0, Number(n) || 0), 0)
);

function statusTone(status: string): 'good' | 'warn' | 'bad' | 'info' | 'neutral' {
  switch (status) {
    case 'locked':
      return 'info';
    case 'approved':
      return 'good';
    case 'pending_approval':
      return 'warn';
    default:
      return 'neutral';
  }
}

function statusLabel(status: string): string {
  switch (status) {
    case 'draft':
      return 'Draft';
    case 'pending_approval':
      return 'Menunggu Approval';
    case 'approved':
      return 'Disetujui';
    case 'locked':
      return 'Terkunci';
    default:
      return status;
  }
}

async function loadData() {
  loading.value = true;
  try {
    if (academicYears.value.length === 0) {
      const [ayList, schoolList] = await Promise.all([fetchAcademicYears(), fetchTuitionSchools()]);
      academicYears.value = ayList;
      schools.value = schoolList;
      const active = ayList.find((a) => a.is_active) ?? ayList[0];
      if (active && !filters.academic_year_id) {
        filters.academic_year_id = active.id;
      }
    }

    enrollments.value = await fetchEnrollments({
      academic_year_id: filters.academic_year_id ? Number(filters.academic_year_id) : undefined,
      semester: filters.semester,
      school_level: filters.school_level !== 'ALL' ? filters.school_level : undefined,
      status: filters.status || undefined,
      search: filters.search.trim() || undefined,
    });
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

function openCreateModal() {
  formError.value = null;
  editForm.academic_year_id = filters.academic_year_id;
  editForm.semester = filters.semester;
  const firstSchool = schools.value[0];
  editForm.counterparty_id = firstSchool?.counterparty_id ?? '';
  resetGradesForSchool(firstSchool);
  editForm.notes = '';
  editOpen.value = true;
}

function openEditModal(enr: StudentEnrollmentRecord) {
  formError.value = null;
  editForm.counterparty_id = enr.counterparty_id;
  editForm.academic_year_id = enr.academic_year_id;
  editForm.semester = enr.semester;
  editForm.grade_counts = { ...enr.grade_counts };
  editForm.notes = enr.notes ?? '';
  editOpen.value = true;
}

function resetGradesForSchool(profile: SchoolProfileRecord | undefined) {
  const keys = gradeKeysForLevel(profile?.school_level);
  const next: Record<string, number> = {};
  for (const k of keys) next[k] = 0;
  editForm.grade_counts = next;
}

function onSchoolChange() {
  resetGradesForSchool(selectedSchoolProfile.value);
}

async function handleSaveDraft() {
  formError.value = null;
  if (!editForm.counterparty_id || !editForm.academic_year_id) {
    formError.value = 'Pilih Madrasah dan Tahun Pelajaran.';
    return;
  }
  saving.value = true;
  try {
    const cleanCounts: Record<string, number> = {};
    for (const [k, v] of Object.entries(editForm.grade_counts)) {
      cleanCounts[k] = Math.max(0, Math.trunc(Number(v) || 0));
    }
    const res = await saveEnrollmentDraft({
      counterparty_id: Number(editForm.counterparty_id),
      academic_year_id: Number(editForm.academic_year_id),
      semester: Number(editForm.semester),
      grade_counts: cleanCounts,
      notes: editForm.notes.trim() || null,
    });
    notify.push(res.message, 'good');
    editOpen.value = false;
    await loadData();
    emit('changed');
  } catch (err) {
    formError.value = extractApiError(err).message;
  } finally {
    saving.value = false;
  }
}

async function handleSubmit(enr: StudentEnrollmentRecord) {
  busyId.value = enr.id;
  try {
    const res = await submitEnrollment(enr.id);
    notify.push(res.message, 'good');
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

async function handleApprove(enr: StudentEnrollmentRecord) {
  busyId.value = enr.id;
  try {
    const res = await approveEnrollment(enr.id);
    notify.push(res.message, 'good');
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

async function confirmBulkApprove() {
  if (!filters.academic_year_id) return;
  bulkBusy.value = true;
  try {
    const res = await bulkApproveEnrollments({
      academic_year_id: Number(filters.academic_year_id),
      semester: Number(filters.semester),
      school_level: filters.school_level !== 'ALL' ? filters.school_level : undefined,
    });
    notify.push(res.message, res.data.skipped_self_approval_count > 0 ? 'warn' : 'good');
    bulkConfirmOpen.value = false;
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    bulkBusy.value = false;
  }
}

onMounted(loadData);
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div class="flex flex-wrap items-center gap-2">
          <select
            v-model="filters.academic_year_id"
            aria-label="Filter Tahun Pelajaran"
            class="maarif-input !w-auto min-w-[140px]"
            @change="loadData"
          >
            <option v-for="ay in academicYears" :key="ay.id" :value="ay.id">
              {{ ay.code }}
            </option>
          </select>
          <select
            v-model.number="filters.semester"
            aria-label="Filter Semester"
            class="maarif-input !w-auto min-w-[130px]"
            @change="loadData"
          >
            <option :value="1">Semester 1</option>
            <option :value="2">Semester 2</option>
          </select>
          <select
            v-model="filters.school_level"
            aria-label="Filter Jenjang"
            class="maarif-input !w-auto min-w-[120px]"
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
          <input
            v-model="filters.search"
            type="search"
            aria-label="Cari madrasah pada daftar siswa"
            class="maarif-input !w-auto min-w-[190px]"
            placeholder="Cari madrasah..."
            @keyup.enter="loadData"
          />
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <AppButton v-if="canManage" variant="primary" size="sm" @click="openCreateModal">
            <Plus :size="15" />
            Input Data Siswa
          </AppButton>
          <AppButton v-if="canApprove" variant="gold" size="sm" @click="bulkConfirmOpen = true">
            <CheckCheck :size="15" />
            Approve Massal
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="columns"
        :rows="enrollments as unknown as Record<string, unknown>[]"
        label="Daftar jumlah siswa per madrasah per semester"
        empty-text="Belum ada data jumlah siswa pada tahun pelajaran & semester ini."
      >
        <template #cell-counterparty="{ row }">
          <div class="space-y-0.5">
            <p class="text-xs font-semibold text-[var(--ink)]">
              {{ asEnrollment(row).counterparty?.name ?? `Madrasah #${asEnrollment(row).counterparty_id}` }}
            </p>
            <p class="text-xs text-[var(--muted)]">
              {{ asEnrollment(row).school_profile?.school_level ?? '' }} ·
              {{ asEnrollment(row).school_profile?.affiliation_status === 'afiliasi' ? 'Afiliasi' : 'Murni' }}
            </p>
          </div>
        </template>

        <template #cell-semester="{ row }">
          <span class="text-xs font-medium">
            {{ asEnrollment(row).academic_year?.code }} · Sem {{ asEnrollment(row).semester }}
          </span>
        </template>

        <template #cell-grade_counts="{ row }">
          <div class="flex flex-wrap gap-1">
            <span
              v-for="(cnt, grade) in asEnrollment(row).grade_counts"
              :key="grade"
              class="px-1.5 py-0.5 rounded bg-[var(--card-2)] text-xs font-mono-num text-[var(--ink-2)]"
            >
              {{ grade }}:{{ cnt }}
            </span>
          </div>
        </template>

        <template #cell-total_students="{ row }">
          <span class="text-xs font-bold text-[var(--ink)]">
            {{ asEnrollment(row).total_students.toLocaleString('id-ID') }}
          </span>
        </template>

        <template #cell-status="{ row }">
          <StatusPill :tone="statusTone(asEnrollment(row).status)">
            <Lock v-if="asEnrollment(row).status === 'locked'" :size="11" />
            {{ statusLabel(asEnrollment(row).status) }}
          </StatusPill>
        </template>

        <template #cell-actions="{ row }">
          <div class="flex flex-wrap items-center justify-end gap-1.5">
            <AppButton
              v-if="['draft', 'pending_approval'].includes(asEnrollment(row).status) && canManage"
              variant="ghost"
              size="sm"
              @click="openEditModal(asEnrollment(row))"
            >
              <Pencil :size="14" />
              Ubah
            </AppButton>

            <AppButton
              v-if="asEnrollment(row).status === 'draft' && canManage"
              variant="secondary"
              size="sm"
              :loading="busyId === asEnrollment(row).id"
              @click="handleSubmit(asEnrollment(row))"
            >
              <Send :size="14" />
              Ajukan
            </AppButton>

            <AppButton
              v-if="asEnrollment(row).status === 'pending_approval' && canApprove"
              variant="primary"
              size="sm"
              :disabled="!canApproveRecord('tuition.approve', asEnrollment(row).created_by).allowed"
              :title="canApproveRecord('tuition.approve', asEnrollment(row).created_by).reason ?? 'Setujui data siswa'"
              :loading="busyId === asEnrollment(row).id"
              @click="handleApprove(asEnrollment(row))"
            >
              <CheckCircle2 :size="14" />
              Setujui
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <!-- Enrollment Editor Modal -->
    <AppModal
      :open="editOpen"
      title="Input / Ubah Jumlah Siswa per Tingkat"
      size="lg"
      @update:open="(v) => (editOpen = v)"
    >
      <div class="space-y-4">
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <AppField label="Madrasah / Sekolah" required v-slot="{ id }">
            <select
              :id="id"
              v-model="editForm.counterparty_id"
              class="maarif-input"
              @change="onSchoolChange"
            >
              <option v-for="s in schools" :key="s.counterparty_id" :value="s.counterparty_id">
                {{ s.counterparty?.name ?? `#${s.counterparty_id}` }} ({{ s.school_level }})
              </option>
            </select>
          </AppField>

          <AppField label="Tahun Pelajaran" required v-slot="{ id }">
            <select :id="id" v-model="editForm.academic_year_id" class="maarif-input">
              <option v-for="ay in academicYears" :key="ay.id" :value="ay.id" :disabled="ay.is_closed">
                {{ ay.code }}{{ ay.is_closed ? ' (Ditutup)' : '' }}
              </option>
            </select>
          </AppField>

          <AppField label="Semester" required v-slot="{ id }">
            <select :id="id" v-model.number="editForm.semester" class="maarif-input">
              <option :value="1">Semester 1</option>
              <option :value="2">Semester 2</option>
            </select>
          </AppField>
        </div>

        <div class="p-4 rounded-[12px] bg-[var(--card-2)] border border-[var(--line)] space-y-3">
          <div class="flex items-center justify-between">
            <p class="text-xs font-bold uppercase tracking-wider text-[var(--ink)]">
              Rincian Per Kelas ({{ selectedSchoolProfile?.school_level ?? 'MI' }})
            </p>
            <p class="text-xs font-mono-num font-bold text-[var(--accent)]">
              Estimasi Total: {{ previewTotalStudents.toLocaleString('id-ID') }} Siswa
            </p>
          </div>

          <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5">
            <AppField
              v-for="grade in Object.keys(editForm.grade_counts)"
              :key="grade"
              :label="`Kelas ${grade}`"
              v-slot="{ id }"
            >
              <input
                :id="id"
                v-model.number="editForm.grade_counts[grade]"
                type="number"
                min="0"
                class="maarif-input font-mono-num"
              />
            </AppField>
          </div>
        </div>

        <AppField label="Catatan" v-slot="{ id }">
          <input :id="id" v-model="editForm.notes" type="text" class="maarif-input" placeholder="Opsional..." />
        </AppField>

        <div
          v-if="formError"
          role="alert"
          class="p-3 rounded-[10px] bg-[var(--bad-soft)] text-[var(--bad)] text-xs font-medium"
        >
          {{ formError }}
        </div>
      </div>

      <template #footer="{ close }">
        <AppButton variant="secondary" @click="close('cancel')">Batal</AppButton>
        <AppButton variant="primary" :loading="saving" @click="handleSaveDraft">
          Simpan Draf Siswa
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      :open="bulkConfirmOpen"
      title="Approve Massal Data Siswa"
      message="Setujui seluruh antrean data siswa (pending_approval) pada semester terpilih? Baris yang dibuat oleh akun Anda sendiri akan otomatis dilewati sesuai aturan Maker-Checker."
      confirm-label="Approve Massal"
      variant="primary"
      :loading="bulkBusy"
      @update:open="(v) => (bulkConfirmOpen = v)"
      @confirm="confirmBulkApprove"
    />
  </div>
</template>
