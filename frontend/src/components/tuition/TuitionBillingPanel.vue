<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  CheckCircle2,
  Download,
  Eye,
  FilePlus2,
  RefreshCw,
  Send,
  XCircle,
} from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppDrawer from '@/components/ui/AppDrawer.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  approveIssueBillingBatch,
  cancelBillingBatch,
  createBillingBatchDraft,
  downloadBrivaExport,
  fetchAcademicYears,
  fetchBillingBatchDetail,
  fetchBillingBatches,
  previewBillingBatch,
  submitBillingBatch,
} from '@/services/tuitionApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type {
  AcademicYearRecord,
  TuitionBillingBatchRecord,
  TuitionBillingPreviewResponse,
} from '@/types/tuition';
import { formatDateId } from '@/utils/date';

const emit = defineEmits<{ changed: [] }>();

const { formatRupiah } = useMoney();
const { hasPermission, hasAnyPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const busyId = ref<number | null>(null);
const batches = ref<TuitionBillingBatchRecord[]>([]);
const academicYears = ref<AcademicYearRecord[]>([]);

const wizardOpen = ref(false);
const previewing = ref(false);
const creating = ref(false);
const wizardError = ref<string | null>(null);
const previewResult = ref<TuitionBillingPreviewResponse | null>(null);

const wizardForm = reactive({
  academic_year_id: '' as string | number,
  semester: 1,
  billing_period: new Date().toISOString().slice(0, 7),
  school_level: 'ALL',
  issue_date: new Date().toISOString().slice(0, 10),
  due_date: '',
  notes: '',
});

const detailOpen = ref(false);
const detailLoading = ref(false);
const detailBatch = ref<TuitionBillingBatchRecord | null>(null);

const approveConfirmOpen = ref(false);
const pendingApproveBatch = ref<TuitionBillingBatchRecord | null>(null);

const cancelConfirmOpen = ref(false);
const pendingCancelBatch = ref<TuitionBillingBatchRecord | null>(null);
const cancelReason = ref('Dibatalkan sebelum persetujuan');

const canGenerate = computed(() => hasPermission('tuition.generate_batch'));
const canExportBriva = computed(() => hasAnyPermission(['tuition.generate_batch', 'report.export']));

const batchColumns: TableColumn[] = [
  { key: 'batch_number', label: 'Nomor Batch & Periode' },
  { key: 'school_level_filter', label: 'Jenjang' },
  { key: 'total_schools', label: 'Madrasah / Siswa', align: 'right', mono: true },
  { key: 'total_amount', label: 'Total Tagihan', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const detailItemColumns: TableColumn[] = [
  { key: 'counterparty', label: 'Madrasah' },
  { key: 'student_count', label: 'Siswa', align: 'right', mono: true },
  { key: 'unit_tariff', label: 'Tarif / Siswa', align: 'right', mono: true },
  { key: 'computed_amount', label: 'Nominal', align: 'right', mono: true },
  { key: 'receivable', label: 'Nomor Invoice / Status' },
];

function asBatch(row: Record<string, unknown>): TuitionBillingBatchRecord {
  return row as unknown as TuitionBillingBatchRecord;
}

function batchTone(status: string): 'good' | 'warn' | 'bad' | 'info' | 'neutral' {
  switch (status) {
    case 'issued':
      return 'good';
    case 'pending_approval':
      return 'warn';
    case 'cancelled':
      return 'bad';
    default:
      return 'neutral';
  }
}

function batchLabel(status: string): string {
  switch (status) {
    case 'draft':
      return 'Draft';
    case 'pending_approval':
      return 'Menunggu Approval';
    case 'issued':
      return 'Terbit (GL 1210)';
    case 'cancelled':
      return 'Dibatalkan';
    default:
      return status;
  }
}

async function loadData() {
  loading.value = true;
  try {
    const [ayList, batchList] = await Promise.all([fetchAcademicYears(), fetchBillingBatches()]);
    academicYears.value = ayList;
    batches.value = batchList;
    if (!wizardForm.academic_year_id && ayList.length > 0) {
      const active = ayList.find((a) => a.is_active) ?? ayList[0];
      wizardForm.academic_year_id = active.id;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

function ensureAcademicYearSelected() {
  if (!wizardForm.academic_year_id && academicYears.value.length > 0) {
    const active = academicYears.value.find((a) => a.is_active) ?? academicYears.value[0];
    wizardForm.academic_year_id = active.id;
  }
}

function openWizardModal() {
  wizardError.value = null;
  previewResult.value = null;
  ensureAcademicYearSelected();
  wizardOpen.value = true;
}

async function runPreview() {
  wizardError.value = null;
  ensureAcademicYearSelected();
  if (!wizardForm.academic_year_id) {
    await loadData();
    ensureAcademicYearSelected();
  }
  if (!wizardForm.academic_year_id) {
    wizardError.value = 'Pilih Tahun Pelajaran terlebih dahulu.';
    return;
  }
  previewing.value = true;
  try {
    previewResult.value = await previewBillingBatch({
      academic_year_id: Number(wizardForm.academic_year_id),
      semester: Number(wizardForm.semester),
      billing_period: wizardForm.billing_period,
      school_level: wizardForm.school_level !== 'ALL' ? wizardForm.school_level : undefined,
      issue_date: wizardForm.issue_date || undefined,
    });
  } catch (err) {
    wizardError.value = extractApiError(err).message;
  } finally {
    previewing.value = false;
  }
}

async function handleCreateDraft() {
  wizardError.value = null;
  ensureAcademicYearSelected();
  if (!wizardForm.academic_year_id) {
    wizardError.value = 'Pilih Tahun Pelajaran terlebih dahulu.';
    return;
  }
  creating.value = true;
  try {
    const res = await createBillingBatchDraft({
      academic_year_id: Number(wizardForm.academic_year_id),
      semester: Number(wizardForm.semester),
      billing_period: wizardForm.billing_period,
      school_level: wizardForm.school_level !== 'ALL' ? wizardForm.school_level : undefined,
      issue_date: wizardForm.issue_date || undefined,
      due_date: wizardForm.due_date || undefined,
      notes: wizardForm.notes.trim() || undefined,
    });
    notify.push(res.message, 'good');
    wizardOpen.value = false;
    previewResult.value = null;
    await loadData();
    emit('changed');
  } catch (err) {
    wizardError.value = extractApiError(err).message;
  } finally {
    creating.value = false;
  }
}

async function handleSubmitBatch(batch: TuitionBillingBatchRecord) {
  busyId.value = batch.id;
  try {
    const res = await submitBillingBatch(batch.id);
    notify.push(res.message, 'good');
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

function promptApprove(batch: TuitionBillingBatchRecord) {
  pendingApproveBatch.value = batch;
  approveConfirmOpen.value = true;
}

async function confirmApproveBatch() {
  if (!pendingApproveBatch.value) return;
  busyId.value = pendingApproveBatch.value.id;
  try {
    const res = await approveIssueBillingBatch(pendingApproveBatch.value.id);
    notify.push(res.message, 'good');
    approveConfirmOpen.value = false;
    pendingApproveBatch.value = null;
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

function promptCancel(batch: TuitionBillingBatchRecord) {
  pendingCancelBatch.value = batch;
  cancelReason.value = 'Dibatalkan sebelum persetujuan';
  cancelConfirmOpen.value = true;
}

async function confirmCancelBatch() {
  if (!pendingCancelBatch.value) return;
  busyId.value = pendingCancelBatch.value.id;
  try {
    const res = await cancelBillingBatch(pendingCancelBatch.value.id, cancelReason.value);
    notify.push(res.message, 'good');
    cancelConfirmOpen.value = false;
    pendingCancelBatch.value = null;
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

async function openDetail(batch: TuitionBillingBatchRecord) {
  detailOpen.value = true;
  detailLoading.value = true;
  detailBatch.value = batch;
  try {
    detailBatch.value = await fetchBillingBatchDetail(batch.id);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    detailLoading.value = false;
  }
}

async function handleBrivaDownload(batch: TuitionBillingBatchRecord, format: 'xls' | 'xlsx') {
  busyId.value = batch.id;
  try {
    const filename = await downloadBrivaExport(batch.id, format, 'invoice');
    notify.push(`File upload BRIVA (${filename}) berhasil diunduh.`, 'good');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

onMounted(loadData);
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-bold text-[var(--ink)]">Batch Tagihan Iuran Siswa & Upload BRIVA</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Penerbitan tagihan massal memposting jurnal akrual Dr 1210 / Cr 4100 dan mengunci data siswa semester terkait.
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <AppButton v-if="canGenerate" variant="primary" size="sm" @click="openWizardModal">
            <FilePlus2 :size="15" />
            Generate Batch Baru
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="batchColumns"
        :rows="batches as unknown as Record<string, unknown>[]"
        label="Daftar batch tagihan Iuran Siswa"
        empty-text="Belum ada batch tagihan Iuran Siswa."
      >
        <template #cell-batch_number="{ row }">
          <div class="space-y-0.5">
            <p class="font-mono-num text-xs font-bold text-[var(--ink)]">
              {{ asBatch(row).batch_number }}
            </p>
            <p class="text-xs text-[var(--muted)]">
              Periode {{ asBatch(row).billing_period }} · Sem {{ asBatch(row).semester }} · Terbit {{ formatDateId(asBatch(row).issue_date) }}
            </p>
          </div>
        </template>

        <template #cell-school_level_filter="{ row }">
          <StatusPill tone="neutral">{{ asBatch(row).school_level_filter }}</StatusPill>
        </template>

        <template #cell-total_schools="{ row }">
          <span class="text-xs font-semibold">
            {{ asBatch(row).total_schools }} sekolah / {{ asBatch(row).total_students.toLocaleString('id-ID') }} siswa
          </span>
        </template>

        <template #cell-total_amount="{ row }">
          <span class="text-xs font-bold text-[var(--ink)]">
            {{ formatRupiah(asBatch(row).total_amount) }}
          </span>
        </template>

        <template #cell-status="{ row }">
          <StatusPill :tone="batchTone(asBatch(row).status)">
            {{ batchLabel(asBatch(row).status) }}
          </StatusPill>
        </template>

        <template #cell-actions="{ row }">
          <div class="flex flex-wrap items-center justify-end gap-1.5">
            <AppButton
              variant="ghost"
              size="sm"
              aria-label="Lihat rincian batch tagihan"
              @click="openDetail(asBatch(row))"
            >
              <Eye :size="14" />
              Detail
            </AppButton>

            <AppButton
              v-if="asBatch(row).status === 'draft' && canGenerate"
              variant="secondary"
              size="sm"
              :loading="busyId === asBatch(row).id"
              @click="handleSubmitBatch(asBatch(row))"
            >
              <Send :size="14" />
              Ajukan
            </AppButton>

            <AppButton
              v-if="asBatch(row).status === 'pending_approval' && hasPermission('tuition.approve')"
              variant="primary"
              size="sm"
              :disabled="!canApproveRecord('tuition.approve', asBatch(row).created_by).allowed"
              :title="canApproveRecord('tuition.approve', asBatch(row).created_by).reason ?? 'Setujui & Terbitkan Batch'"
              :loading="busyId === asBatch(row).id"
              @click="promptApprove(asBatch(row))"
            >
              <CheckCircle2 :size="14" />
              Approve & Terbitkan
            </AppButton>

            <AppButton
              v-if="['draft', 'pending_approval'].includes(asBatch(row).status) && hasAnyPermission(['tuition.generate_batch', 'tuition.approve'])"
              variant="danger"
              size="sm"
              :loading="busyId === asBatch(row).id"
              @click="promptCancel(asBatch(row))"
            >
              <XCircle :size="14" />
              Batal
            </AppButton>

            <template v-if="asBatch(row).status === 'issued' && canExportBriva">
              <AppButton
                variant="gold"
                size="sm"
                :loading="busyId === asBatch(row).id"
                @click="handleBrivaDownload(asBatch(row), 'xls')"
              >
                <Download :size="14" />
                BRIVA .xls
              </AppButton>
              <AppButton
                variant="secondary"
                size="sm"
                :loading="busyId === asBatch(row).id"
                @click="handleBrivaDownload(asBatch(row), 'xlsx')"
              >
                .xlsx
              </AppButton>
            </template>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <!-- Create Billing Batch Wizard Modal -->
    <AppModal
      :open="wizardOpen"
      title="Buat Batch Tagihan Iuran Siswa"
      size="lg"
      @update:open="(v) => (wizardOpen = v)"
    >
      <div class="space-y-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <AppField label="Tahun Pelajaran" required v-slot="{ id }">
            <select :id="id" v-model="wizardForm.academic_year_id" class="maarif-input">
              <option v-for="ay in academicYears" :key="ay.id" :value="ay.id" :disabled="ay.is_closed">
                {{ ay.code }} — {{ ay.name }}{{ ay.is_closed ? ' (Ditutup)' : '' }}
              </option>
            </select>
          </AppField>

          <AppField label="Semester Data Siswa" required v-slot="{ id }">
            <select :id="id" v-model.number="wizardForm.semester" class="maarif-input">
              <option :value="1">Semester 1 (Juli–Desember)</option>
              <option :value="2">Semester 2 (Januari–Juni)</option>
            </select>
          </AppField>

          <AppField label="Periode Tagihan (YYYY-MM)" required v-slot="{ id }">
            <input :id="id" v-model="wizardForm.billing_period" type="month" class="maarif-input" />
          </AppField>

          <AppField label="Filter Jenjang" v-slot="{ id }">
            <select :id="id" v-model="wizardForm.school_level" class="maarif-input">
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

          <AppField label="Tanggal Terbit (Periode Terbuka)" required v-slot="{ id }">
            <input :id="id" v-model="wizardForm.issue_date" type="date" class="maarif-input" />
          </AppField>

          <AppField label="Jatuh Tempo (Opsional)" hint="Kosongkan untuk akhir bulan" v-slot="{ id }">
            <input :id="id" v-model="wizardForm.due_date" type="date" class="maarif-input" />
          </AppField>
        </div>

        <AppField label="Catatan Batch" v-slot="{ id }">
          <input
            :id="id"
            v-model="wizardForm.notes"
            type="text"
            class="maarif-input"
            placeholder="Misal: Tagihan Iuran Siswa kolektif Juli 2026"
          />
        </AppField>

        <div
          v-if="wizardError"
          role="alert"
          class="p-3 rounded-[10px] bg-[var(--bad-soft)] text-[var(--bad)] text-xs font-medium"
        >
          {{ wizardError }}
        </div>

        <!-- Preview Summary Box -->
        <div
          v-if="previewResult"
          class="p-4 rounded-[12px] bg-[var(--card-2)] border border-[var(--line)] space-y-2"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-xs font-bold uppercase tracking-wider text-[var(--ink)]">
              Simulasi Tagihan ({{ previewResult.billing_period }})
            </p>
            <p class="font-mono-num text-sm font-extrabold text-[var(--accent)]">
              {{ formatRupiah(previewResult.total_amount) }}
            </p>
          </div>
          <p class="text-xs text-[var(--ink-2)]">
            Akan ditagih: <strong>{{ previewResult.total_schools }}</strong> madrasah ·
            <strong>{{ previewResult.total_students.toLocaleString('id-ID') }}</strong> siswa
          </p>
          <p
            v-if="previewResult.skipped_zero_students > 0 || previewResult.skipped_already_billed > 0 || previewResult.missing_enrollments_count > 0"
            class="text-xs text-[var(--warn)]"
          >
            Dilewati: {{ previewResult.skipped_zero_students }} sekolah (0 siswa),
            {{ previewResult.skipped_already_billed }} sudah tertagih,
            {{ previewResult.missing_enrollments_count }} belum memiliki enrollment approved.
          </p>
        </div>
      </div>

      <template #footer="{ close }">
        <AppButton variant="secondary" @click="close('cancel')">Tutup</AppButton>
        <AppButton variant="gold" :loading="previewing" @click="runPreview">
          Pratinjau Hitungan
        </AppButton>
        <AppButton variant="primary" :loading="creating" @click="handleCreateDraft">
          Simpan Draf Batch
        </AppButton>
      </template>
    </AppModal>

    <!-- Detail Drawer -->
    <AppDrawer
      :open="detailOpen"
      :title="`Rincian Batch ${detailBatch?.batch_number ?? ''}`"
      @update:open="(v) => (detailOpen = v)"
    >
      <div v-if="detailLoading" class="text-sm text-[var(--muted)] py-6 text-center">
        Memuat rincian item batch tagihan...
      </div>
      <div v-else-if="detailBatch" class="space-y-4">
        <div class="p-3.5 rounded-[12px] bg-[var(--card-2)] border border-[var(--line)] grid grid-cols-2 gap-3 text-xs">
          <div>
            <p class="text-[var(--muted)]">Periode & Semester</p>
            <p class="font-semibold text-[var(--ink)]">{{ detailBatch.billing_period }} (Sem {{ detailBatch.semester }})</p>
          </div>
          <div>
            <p class="text-[var(--muted)]">Total Tagihan</p>
            <p class="font-mono-num font-bold text-[var(--ink)]">{{ formatRupiah(detailBatch.total_amount) }}</p>
          </div>
        </div>

        <DataTable
          :columns="detailItemColumns"
          :rows="(detailBatch.items ?? []) as unknown as Record<string, unknown>[]"
          label="Daftar item madrasah dalam batch"
          empty-text="Belum ada item dalam batch ini."
        >
          <template #cell-counterparty="{ row }">
            <span class="text-xs font-medium text-[var(--ink)]">
              {{ (row as any).counterparty?.name ?? `Madrasah #${(row as any).counterparty_id}` }}
            </span>
          </template>
          <template #cell-unit_tariff="{ row }">
            <span class="text-xs">{{ formatRupiah(String((row as any).unit_tariff ?? '0.00')) }}</span>
          </template>
          <template #cell-computed_amount="{ row }">
            <span class="text-xs font-semibold">{{ formatRupiah(String((row as any).computed_amount ?? '0.00')) }}</span>
          </template>
          <template #cell-receivable="{ row }">
            <div class="text-xs">
              <span v-if="(row as any).receivable?.receivable_number" class="font-mono-num font-semibold text-[var(--good)]">
                {{ (row as any).receivable.receivable_number }}
              </span>
              <StatusPill v-else :tone="(row as any).status === 'skipped' ? 'warn' : 'neutral'">
                {{ (row as any).skip_reason ?? (row as any).status }}
              </StatusPill>
            </div>
          </template>
        </DataTable>
      </div>
    </AppDrawer>

    <!-- Confirm Approve & Issue -->
    <ConfirmDialog
      :open="approveConfirmOpen"
      title="Setujui & Terbitkan Batch Tagihan"
      :message="`Terbitkan batch ${pendingApproveBatch?.batch_number ?? ''} senilai ${formatRupiah(pendingApproveBatch?.total_amount ?? '0.00')}? Jurnal Dr 1210 / Cr 4100 akan diposting dan data siswa akan dikunci permanen.`"
      confirm-label="Approve & Terbitkan"
      variant="primary"
      :loading="busyId === pendingApproveBatch?.id"
      @update:open="(v) => (approveConfirmOpen = v)"
      @confirm="confirmApproveBatch"
    />

    <!-- Confirm Cancel -->
    <ConfirmDialog
      :open="cancelConfirmOpen"
      title="Batalkan Batch Tagihan"
      :message="`Yakin membatalkan draf batch ${pendingCancelBatch?.batch_number ?? ''}?`"
      confirm-label="Ya, Batalkan Batch"
      variant="danger"
      :loading="busyId === pendingCancelBatch?.id"
      @update:open="(v) => (cancelConfirmOpen = v)"
      @confirm="confirmCancelBatch"
    >
      <div class="mt-3">
        <AppField label="Alasan Pembatalan" required v-slot="{ id }">
          <input :id="id" v-model="cancelReason" type="text" class="maarif-input" />
        </AppField>
      </div>
    </ConfirmDialog>
  </div>
</template>
