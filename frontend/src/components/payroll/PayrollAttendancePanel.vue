<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { CalendarPlus, CheckCircle2, RefreshCw, Send, Upload } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  approveAttendancePeriod,
  bulkUpsertAttendanceRecords,
  createAttendancePeriod,
  fetchAttendancePeriods,
  fetchAttendanceRecords,
  fetchPayrollStaff,
  importAttendanceFile,
  submitAttendancePeriod,
} from '@/services/payrollApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type {
  AttendancePeriodRecord,
  AttendanceStatusCode,
  AttendanceSummaryRow,
  StaffProfileRecord,
} from '@/types/payroll';

const emit = defineEmits<{ changed: [] }>();

const { hasPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const saving = ref(false);
const periods = ref<AttendancePeriodRecord[]>([]);
const staffList = ref<StaffProfileRecord[]>([]);
const selectedPeriodId = ref<number | null>(null);
const activePeriod = ref<AttendancePeriodRecord | null>(null);
const summaries = ref<AttendanceSummaryRow[]>([]);

const periodModalOpen = ref(false);
const periodForm = reactive({
  period_year: new Date().getFullYear(),
  period_month: new Date().getMonth() + 1,
  start_date: '',
  end_date: '',
  standard_working_days: 22,
});

const entryForm = reactive({
  staff_profile_id: '' as string | number,
  attendance_date: new Date().toISOString().slice(0, 10),
  status: 'hadir' as AttendanceStatusCode,
  late_minutes: 0,
  overtime_hours: '0.00',
  is_half_day: false,
  notes: '',
});

const canManageAttendance = computed(() => hasPermission('payroll.manage_attendance'));

const summaryColumns: TableColumn[] = [
  { key: 'full_name', label: 'Nama Staff' },
  { key: 'days_hadir', label: 'Hadir', align: 'right', mono: true },
  { key: 'days_terlambat', label: 'Terlambat (Mnt)', align: 'right', mono: true },
  { key: 'days_tugas_luar', label: 'Tugas Luar', align: 'right', mono: true },
  { key: 'days_alpa', label: 'Alpa', align: 'right', mono: true },
  { key: 'total_overtime_hours', label: 'Lembur (Jam)', align: 'right', mono: true },
  { key: 'effective_attendance_days', label: 'Hadir Efektif', align: 'right', mono: true },
];

async function loadInitial() {
  loading.value = true;
  try {
    const [p, s] = await Promise.all([fetchAttendancePeriods(), fetchPayrollStaff({ is_active: 'true' })]);
    periods.value = p;
    staffList.value = s;
    if (p.length > 0 && !selectedPeriodId.value) {
      selectedPeriodId.value = p[0].id;
    }
    if (s.length > 0 && !entryForm.staff_profile_id) {
      entryForm.staff_profile_id = s[0].id;
    }
    if (selectedPeriodId.value) {
      await loadPeriodDetail(selectedPeriodId.value);
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function loadPeriodDetail(periodId: number) {
  const res = await fetchAttendanceRecords(periodId);
  activePeriod.value = res.period;
  summaries.value = res.summaries;
}

watch(selectedPeriodId, async (id) => {
  if (id) {
    await loadPeriodDetail(id);
  }
});

async function handleOpenPeriod() {
  saving.value = true;
  try {
    const res = await createAttendancePeriod({
      period_year: Number(periodForm.period_year),
      period_month: Number(periodForm.period_month),
      start_date: periodForm.start_date || undefined,
      end_date: periodForm.end_date || undefined,
      standard_working_days: Number(periodForm.standard_working_days),
    });
    notify.push(res.message, 'good');
    periodModalOpen.value = false;
    selectedPeriodId.value = res.data.id;
    await loadInitial();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleSaveEntry() {
  if (!activePeriod.value || !entryForm.staff_profile_id) return;
  saving.value = true;
  try {
    const res = await bulkUpsertAttendanceRecords(activePeriod.value.id, [
      {
        staff_profile_id: Number(entryForm.staff_profile_id),
        attendance_date: entryForm.attendance_date,
        status: entryForm.status,
        late_minutes: Number(entryForm.late_minutes),
        overtime_hours: String(entryForm.overtime_hours || '0.00'),
        is_half_day: entryForm.is_half_day,
        notes: entryForm.notes || null,
      },
    ]);
    notify.push(res.message, 'good');
    await loadPeriodDetail(activePeriod.value.id);
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleFileImport(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  if (!file || !activePeriod.value) return;
  saving.value = true;
  try {
    const res = await importAttendanceFile(activePeriod.value.id, file);
    notify.push(`${res.message} (${res.data.saved_count} baris disimpan)`, 'good');
    await loadPeriodDetail(activePeriod.value.id);
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    input.value = '';
    saving.value = false;
  }
}

async function handleSubmitPeriod() {
  if (!activePeriod.value) return;
  saving.value = true;
  try {
    const res = await submitAttendancePeriod(activePeriod.value.id);
    notify.push(res.message, 'good');
    await loadInitial();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleApprovePeriod() {
  if (!activePeriod.value) return;
  saving.value = true;
  try {
    const res = await approveAttendancePeriod(activePeriod.value.id);
    notify.push(res.message, 'good');
    await loadInitial();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

onMounted(loadInitial);
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3 flex-wrap">
          <select
            v-model="selectedPeriodId"
            aria-label="Pilih periode absensi"
            class="rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          >
            <option v-for="p in periods" :key="p.id" :value="p.id">
              {{ p.code }} &mdash; {{ p.name }} ({{ p.status }})
            </option>
          </select>
          <StatusPill
            v-if="activePeriod"
            :tone="activePeriod.status === 'locked' || activePeriod.status === 'approved' ? 'good' : 'warn'"
          >
            {{ activePeriod.status }}
          </StatusPill>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <AppButton size="sm" variant="ghost" :loading="loading" @click="loadInitial">
            <RefreshCw class="w-4 h-4 mr-1" /> Muat Ulang
          </AppButton>
          <AppButton v-if="canManageAttendance" size="sm" variant="secondary" @click="periodModalOpen = true">
            <CalendarPlus class="w-4 h-4 mr-1.5" /> Buka Periode
          </AppButton>
          <label
            v-if="canManageAttendance && activePeriod && ['open', 'submitted'].includes(activePeriod.status)"
            class="inline-flex items-center h-[34px] px-3 rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] text-xs font-medium text-[var(--ink)] cursor-pointer hover:border-[var(--accent)]"
          >
            <Upload class="w-3.5 h-3.5 mr-1.5" /> Import CSV/XLSX
            <input type="file" accept=".csv,.xlsx,.xls" class="hidden" @change="handleFileImport" />
          </label>
          <AppButton
            v-if="canManageAttendance && activePeriod?.status === 'open'"
            size="sm"
            variant="primary"
            :loading="saving"
            @click="handleSubmitPeriod"
          >
            <Send class="w-3.5 h-3.5 mr-1" /> Ajukan Rekap
          </AppButton>
          <AppButton
            v-if="activePeriod && ['open', 'submitted'].includes(activePeriod.status) && canApproveRecord('payroll.approve', activePeriod.submitted_by ?? activePeriod.created_by).allowed"
            size="sm"
            variant="primary"
            :loading="saving"
            @click="handleApprovePeriod"
          >
            <CheckCircle2 class="w-3.5 h-3.5 mr-1" /> Sahkan Absensi
          </AppButton>
        </div>
      </div>
    </AppCard>

    <AppCard v-if="canManageAttendance && activePeriod && ['open', 'submitted'].includes(activePeriod.status)">
      <h3 class="text-sm font-semibold text-[var(--ink)] mb-3">Input Catatan Absensi Harian</h3>
      <form class="grid grid-cols-1 sm:grid-cols-6 gap-3 items-end" @submit.prevent="handleSaveEntry">
        <AppField label="Staff" class="sm:col-span-2" required>
          <select
            v-model="entryForm.staff_profile_id"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          >
            <option v-for="s in staffList" :key="s.id" :value="s.id">
              {{ s.employee_code }} - {{ s.full_name }}
            </option>
          </select>
        </AppField>
        <AppField label="Tanggal" required>
          <input
            v-model="entryForm.attendance_date"
            type="date"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          />
        </AppField>
        <AppField label="Status" required>
          <select
            v-model="entryForm.status"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          >
            <option value="hadir">Hadir</option>
            <option value="terlambat">Terlambat</option>
            <option value="tugas_luar">Tugas Luar</option>
            <option value="izin">Izin</option>
            <option value="sakit">Sakit</option>
            <option value="cuti">Cuti</option>
            <option value="alpa">Alpa</option>
            <option value="libur">Libur</option>
          </select>
        </AppField>
        <AppField label="Terlambat (Mnt) / Lembur (Jam)">
          <div class="grid grid-cols-2 gap-1.5">
            <input
              v-model.number="entryForm.late_minutes"
              type="number"
              min="0"
              aria-label="Menit terlambat"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-2.5 py-2 text-sm text-[var(--ink)]"
            />
            <input
              v-model="entryForm.overtime_hours"
              type="text"
              aria-label="Jam lembur"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-2.5 py-2 text-sm text-[var(--ink)]"
            />
          </div>
        </AppField>
        <div>
          <AppButton type="submit" variant="primary" size="md" :loading="saving" class="w-full">
            Simpan
          </AppButton>
        </div>
      </form>
    </AppCard>

    <AppCard>
      <h3 class="text-base font-semibold text-[var(--ink)] mb-3">Rekap Kehadiran Periode</h3>
      <DataTable
        label="Rekap Kehadiran Bulanan Staff"
        row-key="staff_profile_id"
        :columns="summaryColumns"
        :rows="summaries as unknown as Record<string, unknown>[]"
        empty-text="Belum ada rekap kehadiran pada periode terpilih."
      >
        <template #cell-full_name="{ row }">
          <div>
            <p class="font-medium text-[var(--ink)]">{{ row.full_name }}</p>
            <p class="text-xs text-[var(--muted)]">{{ row.employee_code }} &mdash; {{ row.position_title }}</p>
          </div>
        </template>
        <template #cell-days_terlambat="{ row }">
          {{ row.days_terlambat }}x ({{ row.total_late_minutes }}m)
        </template>
      </DataTable>
    </AppCard>

    <AppModal v-model:open="periodModalOpen" title="Buka Periode Absensi Baru">
      <form class="space-y-4" @submit.prevent="handleOpenPeriod">
        <div class="grid grid-cols-2 gap-3">
          <AppField label="Tahun" required>
            <input
              v-model.number="periodForm.period_year"
              type="number"
              min="2020"
              max="2100"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            />
          </AppField>
          <AppField label="Bulan" required>
            <input
              v-model.number="periodForm.period_month"
              type="number"
              min="1"
              max="12"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            />
          </AppField>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <AppField label="Cut-off Mulai (Opsional)">
            <input
              v-model="periodForm.start_date"
              type="date"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            />
          </AppField>
          <AppField label="Cut-off Selesai (Opsional)">
            <input
              v-model="periodForm.end_date"
              type="date"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            />
          </AppField>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton variant="ghost" @click="periodModalOpen = false">Batal</AppButton>
          <AppButton type="submit" variant="primary" :loading="saving">Buka Periode</AppButton>
        </div>
      </form>
    </AppModal>
  </div>
</template>
