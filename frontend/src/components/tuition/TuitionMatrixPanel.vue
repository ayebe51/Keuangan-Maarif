<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { Download, FileSpreadsheet, RefreshCw } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  downloadTuitionMatrixExport,
  fetchAcademicYears,
  fetchTuitionMatrix,
} from '@/services/tuitionApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type {
  AcademicYearRecord,
  TuitionMatrixReportResponse,
  TuitionMatrixRow,
} from '@/types/tuition';

const { formatRupiah } = useMoney();
const { hasPermission } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const exporting = ref<'xlsx' | 'pdf' | null>(null);
const academicYears = ref<AcademicYearRecord[]>([]);
const report = ref<TuitionMatrixReportResponse | null>(null);

const filters = reactive({
  academic_year_id: '' as string | number,
  semester: '1' as '1' | '2' | 'all',
  school_level: 'ALL',
  affiliation_status: 'ALL',
  district_name: '',
  group_by: 'district' as 'district' | 'level' | 'none',
  search: '',
});

const canExport = computed(() => hasPermission('report.export'));

const murniSummary = computed(() =>
  report.value?.summary_by_affiliation.find((s) => s.affiliation_status === 'murni')
);
const afiliasiSummary = computed(() =>
  report.value?.summary_by_affiliation.find((s) => s.affiliation_status === 'afiliasi')
);

const matrixColumns = computed<TableColumn[]>(() => {
  const base: TableColumn[] = [
    { key: 'school_name', label: 'Madrasah / Sekolah' },
    { key: 'school_level', label: 'Jenjang / Afiliasi' },
    { key: 'student_count', label: 'Siswa', align: 'right', mono: true },
  ];
  for (const period of report.value?.periods ?? []) {
    base.push({
      key: `period_${period.code}`,
      label: period.label,
      align: 'right',
      mono: true,
    });
  }
  base.push(
    { key: 'total_billed', label: 'Total Tagihan', align: 'right', mono: true },
    { key: 'total_paid', label: 'Terbayar', align: 'right', mono: true },
    { key: 'total_outstanding', label: 'Tunggakan', align: 'right', mono: true }
  );
  return base;
});

function asMatrixRow(row: Record<string, unknown>): TuitionMatrixRow {
  return row as unknown as TuitionMatrixRow;
}

function statusTone(status: string): 'good' | 'warn' | 'bad' | 'info' | 'neutral' {
  switch (status) {
    case 'PAID':
      return 'good';
    case 'PARTIALLY_PAID':
      return 'warn';
    case 'OVERDUE':
      return 'bad';
    case 'UNPAID':
      return 'info';
    default:
      return 'neutral';
  }
}

async function loadData() {
  loading.value = true;
  try {
    if (academicYears.value.length === 0) {
      academicYears.value = await fetchAcademicYears();
      const active = academicYears.value.find((a) => a.is_active) ?? academicYears.value[0];
      if (active && !filters.academic_year_id) {
        filters.academic_year_id = active.id;
      }
    }

    report.value = await fetchTuitionMatrix({
      academic_year_id: filters.academic_year_id ? Number(filters.academic_year_id) : undefined,
      semester: filters.semester,
      school_level: filters.school_level !== 'ALL' ? filters.school_level : undefined,
      affiliation_status: filters.affiliation_status !== 'ALL' ? filters.affiliation_status : undefined,
      district_name: filters.district_name.trim() || undefined,
      search: filters.search.trim() || undefined,
    });
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function handleExport(format: 'xlsx' | 'pdf') {
  exporting.value = format;
  try {
    const filename = await downloadTuitionMatrixExport(format, {
      academic_year_id: filters.academic_year_id ? Number(filters.academic_year_id) : undefined,
      semester: filters.semester,
      school_level: filters.school_level !== 'ALL' ? filters.school_level : undefined,
      affiliation_status: filters.affiliation_status !== 'ALL' ? filters.affiliation_status : undefined,
      district_name: filters.district_name.trim() || undefined,
      group_by: filters.group_by,
    });
    notify.push(`Laporan ${filename} berhasil diunduh.`, 'good');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    exporting.value = null;
  }
}

onMounted(loadData);
</script>

<template>
  <div class="space-y-5">
    <!-- Top KPI Bento Grid (1 Ember Hero Card + Murni/Afiliasi Cards) -->
    <div v-if="report" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4">
      <AppCard variant="hero" lift>
        <div class="flex items-start justify-between gap-2">
          <div>
            <p class="text-xs font-bold uppercase tracking-wider opacity-85">
              Total Tunggakan Iuran Siswa
            </p>
            <p class="font-mono-num text-[length:var(--fs-3xl)] font-extrabold mt-2 leading-tight">
              {{ formatRupiah(report.totals.total_outstanding) }}
            </p>
          </div>
          <span class="px-2.5 py-1 rounded-[8px] bg-white/90 text-[#1a0d06] font-mono-num text-xs font-bold shrink-0">
            {{ report.totals.collection_rate_pct }}% Terkumpul
          </span>
        </div>
        <p class="text-xs font-semibold opacity-85 mt-3">
          {{ report.totals.school_count }} madrasah aktif · {{ report.totals.total_students.toLocaleString('id-ID') }} siswa ·
          Tie-out {{ report.reconciliation_tie_out.is_balanced ? 'Seimbang (0,00)' : 'Selisih' }}
        </p>
      </AppCard>

      <AppCard lift>
        <p class="text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">
          Total Tagihan & Realisasi
        </p>
        <p class="font-mono-num text-[length:var(--fs-xl)] font-bold text-[var(--ink)] mt-2">
          {{ formatRupiah(report.totals.total_paid) }}
        </p>
        <p class="text-xs text-[var(--ink-2)] mt-1 font-mono-num">
          Dari tagihan {{ formatRupiah(report.totals.total_billed) }}
        </p>
        <p v-if="report.totals.total_waived !== '0.00'" class="text-xs text-[var(--muted)] mt-1 font-mono-num">
          Keringanan: {{ formatRupiah(report.totals.total_waived) }}
        </p>
      </AppCard>

      <AppCard lift>
        <div class="flex items-center justify-between gap-2">
          <p class="text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">
            Madrasah Murni (100%)
          </p>
          <StatusPill tone="good">Murni</StatusPill>
        </div>
        <p class="font-mono-num text-[length:var(--fs-xl)] font-bold text-[var(--ink)] mt-2">
          {{ formatRupiah(murniSummary?.total_outstanding ?? '0.00') }}
        </p>
        <p class="text-xs text-[var(--ink-2)] mt-1">
          {{ murniSummary?.school_count ?? 0 }} sekolah · {{ (murniSummary?.total_students ?? 0).toLocaleString('id-ID') }} siswa ·
          {{ murniSummary?.collection_rate_pct ?? '0.00' }}%
        </p>
      </AppCard>

      <AppCard lift>
        <div class="flex items-center justify-between gap-2">
          <p class="text-xs font-semibold uppercase tracking-wider text-[var(--muted)]">
            Sekolah Afiliasi (50%)
          </p>
          <StatusPill tone="info">Afiliasi</StatusPill>
        </div>
        <p class="font-mono-num text-[length:var(--fs-xl)] font-bold text-[var(--ink)] mt-2">
          {{ formatRupiah(afiliasiSummary?.total_outstanding ?? '0.00') }}
        </p>
        <p class="text-xs text-[var(--ink-2)] mt-1">
          {{ afiliasiSummary?.school_count ?? 0 }} sekolah · {{ (afiliasiSummary?.total_students ?? 0).toLocaleString('id-ID') }} siswa ·
          {{ afiliasiSummary?.collection_rate_pct ?? '0.00' }}%
        </p>
      </AppCard>
    </div>

    <!-- Filter & Export Toolbar -->
    <AppCard>
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 mb-4">
        <AppField label="Tahun Pelajaran" v-slot="{ id }">
          <select :id="id" v-model="filters.academic_year_id" class="maarif-input" @change="loadData">
            <option v-for="ay in academicYears" :key="ay.id" :value="ay.id">
              {{ ay.code }}{{ ay.is_active ? ' (Aktif)' : '' }}
            </option>
          </select>
        </AppField>

        <AppField label="Semester" v-slot="{ id }">
          <select :id="id" v-model="filters.semester" class="maarif-input" @change="loadData">
            <option value="1">Semester 1 (Jul–Des)</option>
            <option value="2">Semester 2 (Jan–Jun)</option>
            <option value="all">Tahunan (12 Bulan)</option>
          </select>
        </AppField>

        <AppField label="Jenjang" v-slot="{ id }">
          <select :id="id" v-model="filters.school_level" class="maarif-input" @change="loadData">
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
        </AppField>

        <AppField label="Status Afiliasi" v-slot="{ id }">
          <select :id="id" v-model="filters.affiliation_status" class="maarif-input" @change="loadData">
            <option value="ALL">Semua</option>
            <option value="murni">Murni</option>
            <option value="afiliasi">Afiliasi</option>
          </select>
        </AppField>

        <AppField label="Kecamatan" v-slot="{ id }">
          <input
            :id="id"
            v-model="filters.district_name"
            type="search"
            class="maarif-input"
            placeholder="Misal: Kroya..."
            @keyup.enter="loadData"
          />
        </AppField>

        <AppField label="Pengelompokan Ekspor" v-slot="{ id }">
          <select :id="id" v-model="filters.group_by" class="maarif-input">
            <option value="district">Per Kecamatan</option>
            <option value="level">Per Jenjang</option>
            <option value="none">Tanpa Grup</option>
          </select>
        </AppField>
      </div>

      <div class="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-[var(--line)]">
        <div class="flex flex-wrap items-center gap-2">
          <input
            v-model="filters.search"
            type="search"
            aria-label="Cari nama madrasah atau nomor BRIVA"
            class="maarif-input !w-auto min-w-[220px]"
            placeholder="Cari madrasah / BRIVA..."
            @keyup.enter="loadData"
          />
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Muat Matriks
          </AppButton>
        </div>

        <div v-if="canExport" class="flex flex-wrap items-center gap-2">
          <AppButton
            variant="secondary"
            size="sm"
            :loading="exporting === 'xlsx'"
            @click="handleExport('xlsx')"
          >
            <FileSpreadsheet :size="15" />
            Unduh XLSX
          </AppButton>
          <AppButton
            variant="primary"
            size="sm"
            :loading="exporting === 'pdf'"
            @click="handleExport('pdf')"
          >
            <Download :size="15" />
            Unduh PDF
          </AppButton>
        </div>
      </div>
    </AppCard>

    <!-- Monthly Matrix Table -->
    <AppCard>
      <DataTable
        :columns="matrixColumns"
        :rows="(report?.rows ?? []) as unknown as Record<string, unknown>[]"
        row-key="counterparty_id"
        label="Matriks tagihan dan tunggakan Iuran Siswa per madrasah"
        empty-text="Belum ada profil madrasah atau tagihan Iuran Siswa pada filter ini."
      >
        <template #cell-school_name="{ row }">
          <div class="space-y-0.5">
            <p class="text-xs font-semibold text-[var(--ink)]">
              {{ asMatrixRow(row).school_name }}
            </p>
            <p class="text-xs text-[var(--muted)] font-mono-num">
              {{ asMatrixRow(row).district_name }}
              <template v-if="asMatrixRow(row).briva_number">
                · BRIVA {{ asMatrixRow(row).briva_number }}
              </template>
            </p>
          </div>
        </template>

        <template #cell-school_level="{ row }">
          <div class="flex items-center gap-1.5">
            <StatusPill tone="neutral">{{ asMatrixRow(row).school_level }}</StatusPill>
            <StatusPill :tone="asMatrixRow(row).affiliation_status === 'murni' ? 'good' : 'info'">
              {{ asMatrixRow(row).affiliation_status === 'murni' ? 'Murni' : 'Afiliasi' }}
            </StatusPill>
          </div>
        </template>

        <template #cell-student_count="{ row }">
          <span class="text-xs font-semibold">
            {{ asMatrixRow(row).student_count.toLocaleString('id-ID') }}
          </span>
        </template>

        <template
          v-for="period in report?.periods ?? []"
          :key="period.code"
          #[`cell-period_${period.code}`]="{ row }"
        >
          <div class="space-y-0.5 text-right">
            <template v-if="asMatrixRow(row).months[period.code]?.status === 'PAID'">
              <StatusPill :tone="statusTone('PAID')">Lunas</StatusPill>
            </template>
            <template v-else-if="asMatrixRow(row).months[period.code]?.status === 'NO_BILL'">
              <span class="text-xs text-[var(--muted)]">—</span>
            </template>
            <template v-else>
              <span class="text-xs font-semibold text-[var(--bad)]">
                {{ formatRupiah(asMatrixRow(row).months[period.code]?.outstanding ?? '0.00', { withPrefix: false }) }}
              </span>
            </template>
          </div>
        </template>

        <template #cell-total_billed="{ row }">
          <span class="text-xs">{{ formatRupiah(asMatrixRow(row).total_billed) }}</span>
        </template>

        <template #cell-total_paid="{ row }">
          <span class="text-xs text-[var(--good)] font-semibold">
            {{ formatRupiah(asMatrixRow(row).total_paid) }}
          </span>
        </template>

        <template #cell-total_outstanding="{ row }">
          <span
            class="text-xs font-bold"
            :class="asMatrixRow(row).total_outstanding === '0.00' ? 'text-[var(--muted)]' : 'text-[var(--bad)]'"
          >
            {{ formatRupiah(asMatrixRow(row).total_outstanding) }}
          </span>
        </template>
      </DataTable>
    </AppCard>
  </div>
</template>
