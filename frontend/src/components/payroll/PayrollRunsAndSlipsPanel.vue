<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { CheckCircle2, Download, Eye, FilePlus2, RefreshCw, XCircle } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  approveAndPostPayrollRun,
  cancelPayrollRun,
  createPayrollRunDraft,
  downloadBatchPayrollSlipsPdf,
  downloadMySlipPdf,
  downloadPayrollSlipPdf,
  fetchAttendancePeriods,
  fetchMySlips,
  fetchPayrollRunDetail,
  fetchPayrollRuns,
} from '@/services/payrollApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { AttendancePeriodRecord, PayrollRunItemRecord, PayrollRunRecord } from '@/types/payroll';

const emit = defineEmits<{ changed: [] }>();

const { formatRupiah, sumMoney, subMoney } = useMoney();
const { hasPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const runs = ref<PayrollRunRecord[]>([]);
const periods = ref<AttendancePeriodRecord[]>([]);
const mySlips = ref<PayrollRunItemRecord[]>([]);

const createOpen = ref(false);
const saving = ref(false);
const createForm = reactive({
  attendance_period_id: '' as string | number,
  accrual_date: new Date().toISOString().slice(0, 10),
  description: '',
  submit: true,
});

const detailOpen = ref(false);
const detailRun = ref<PayrollRunRecord | null>(null);

const approveOpen = ref(false);
const pendingRun = ref<PayrollRunRecord | null>(null);

const cancelOpen = ref(false);
const cancelReason = ref('Revisi perhitungan sebelum disahkan');

const canGenerate = computed(() => hasPermission('payroll.generate_run'));
const canExport = computed(() => hasPermission('payroll.export'));

const approvedPeriods = computed(() => periods.value.filter((p) => p.status === 'approved'));

const totalRecognized = computed(() =>
  sumMoney(
    runs.value
      .filter((r) => ['approved', 'partially_disbursed', 'disbursed'].includes(r.status))
      .map((r) => r.total_recognized_expense)
  )
);
const totalNetPayable = computed(() =>
  sumMoney(
    runs.value
      .filter((r) => ['approved', 'partially_disbursed', 'disbursed'].includes(r.status))
      .map((r) => r.total_net_payable)
  )
);
const totalDisbursed = computed(() =>
  sumMoney(
    runs.value
      .filter((r) => ['approved', 'partially_disbursed', 'disbursed'].includes(r.status))
      .map((r) => r.total_disbursed_amount)
  )
);
const totalOutstanding2300 = computed(() => subMoney(totalNetPayable.value, totalDisbursed.value));

const runColumns: TableColumn[] = [
  { key: 'run_number', label: 'Nomor Batch & Periode' },
  { key: 'staff_count', label: 'Staff', align: 'right', mono: true },
  { key: 'total_recognized_expense', label: 'Beban 5110', align: 'right', mono: true },
  { key: 'total_net_payable', label: 'Hak Bersih 2300', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const slipColumns: TableColumn[] = [
  { key: 'slip_number', label: 'No. Slip & Staff' },
  { key: 'effective_attendance_days', label: 'Hadir Efektif', align: 'right', mono: true },
  { key: 'gross_earning_amount', label: 'Bruto', align: 'right', mono: true },
  { key: 'attendance_penalty_amount', label: 'Pot. Absen', align: 'right', mono: true },
  { key: 'net_payable_amount', label: 'Honor Bersih', align: 'right', mono: true },
  { key: 'payment_status', label: 'Bayar' },
  { key: 'actions', label: 'Slip', align: 'right' },
];

function statusTone(status: string): 'good' | 'warn' | 'bad' | 'info' | 'neutral' {
  switch (status) {
    case 'disbursed':
    case 'paid':
    case 'approved':
      return 'good';
    case 'partially_disbursed':
    case 'partial':
      return 'info';
    case 'pending_approval':
    case 'draft':
    case 'unpaid':
      return 'warn';
    case 'cancelled':
      return 'bad';
    default:
      return 'neutral';
  }
}

async function loadData() {
  loading.value = true;
  try {
    const [r, p, mine] = await Promise.all([
      fetchPayrollRuns(),
      fetchAttendancePeriods(),
      fetchMySlips().catch(() => [] as PayrollRunItemRecord[]),
    ]);
    runs.value = r;
    periods.value = p;
    mySlips.value = mine;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

function openCreateModal() {
  const firstApproved = approvedPeriods.value[0];
  createForm.attendance_period_id = firstApproved?.id ?? '';
  createForm.accrual_date = firstApproved?.end_date ?? new Date().toISOString().slice(0, 10);
  createForm.description = firstApproved ? `Honor Staff ${firstApproved.name}` : '';
  createForm.submit = true;
  createOpen.value = true;
}

async function handleCreateRun() {
  if (!createForm.attendance_period_id) {
    notify.push('Pilih periode absensi yang sudah disahkan terlebih dahulu.', 'warn');
    return;
  }
  saving.value = true;
  try {
    const res = await createPayrollRunDraft({
      attendance_period_id: Number(createForm.attendance_period_id),
      accrual_date: createForm.accrual_date,
      description: createForm.description || undefined,
      submit: createForm.submit,
      idempotency_key: `ui-run-${createForm.attendance_period_id}-${Date.now()}`,
    });
    notify.push(res.message, 'good');
    createOpen.value = false;
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function openDetail(run: PayrollRunRecord) {
  try {
    detailRun.value = await fetchPayrollRunDetail(run.id);
    detailOpen.value = true;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  }
}

function askApprove(run: PayrollRunRecord) {
  pendingRun.value = run;
  approveOpen.value = true;
}

async function confirmApprove() {
  if (!pendingRun.value) return;
  saving.value = true;
  try {
    const res = await approveAndPostPayrollRun(pendingRun.value.id);
    notify.push(res.message, 'good');
    approveOpen.value = false;
    pendingRun.value = null;
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

function askCancel(run: PayrollRunRecord) {
  pendingRun.value = run;
  cancelOpen.value = true;
}

async function confirmCancel() {
  if (!pendingRun.value) return;
  saving.value = true;
  try {
    const res = await cancelPayrollRun(pendingRun.value.id, cancelReason.value);
    notify.push(res.message, 'good');
    cancelOpen.value = false;
    pendingRun.value = null;
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleDownloadSlip(runId: number, item: PayrollRunItemRecord) {
  try {
    await downloadPayrollSlipPdf(runId, item.id, item.slip_number);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  }
}

async function handleDownloadBatchPdf(run: PayrollRunRecord) {
  try {
    await downloadBatchPayrollSlipsPdf(run.id, run.run_number);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  }
}

onMounted(loadData);
</script>

<template>
  <div class="space-y-4">
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
      <AppCard>
        <p class="text-xs font-medium text-[var(--muted)]">Total Beban Diakui (5110)</p>
        <p class="text-xl font-bold font-mono text-[var(--ink)] mt-1">{{ formatRupiah(totalRecognized) }}</p>
      </AppCard>
      <AppCard>
        <p class="text-xs font-medium text-[var(--muted)]">Saldo Utang Honor (2300)</p>
        <p class="text-xl font-bold font-mono text-[var(--warn)] mt-1">{{ formatRupiah(totalOutstanding2300) }}</p>
      </AppCard>
      <AppCard>
        <p class="text-xs font-medium text-[var(--muted)]">Total Honor Dicairkan</p>
        <p class="text-xl font-bold font-mono text-[var(--live)] mt-1">{{ formatRupiah(totalDisbursed) }}</p>
      </AppCard>
    </div>

    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Batch Perhitungan &amp; Akrual Honor Bulanan</h2>
          <p class="text-xs text-[var(--muted)]">
            Dihitung otomatis oleh server (BCMath) dari rekap absensi sah &rarr; jurnal akrual Dr 5110 / Cr 2300.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <AppButton size="sm" variant="ghost" :loading="loading" @click="loadData">
            <RefreshCw class="w-4 h-4 mr-1.5" /> Muat Ulang
          </AppButton>
          <AppButton v-if="canGenerate" size="sm" variant="primary" data-testid="btn-new-payroll-run" @click="openCreateModal">
            <FilePlus2 class="w-4 h-4 mr-1.5" /> Hitung Batch Honor
          </AppButton>
        </div>
      </div>

      <DataTable
        label="Daftar Batch Honor Staff"
        :columns="runColumns"
        :rows="runs as unknown as Record<string, unknown>[]"
        empty-text="Belum ada batch perhitungan honor."
      >
        <template #cell-run_number="{ row }">
          <div>
            <p class="font-semibold text-[var(--ink)]">{{ row.run_number }}</p>
            <p class="text-xs text-[var(--muted)]">{{ row.description }} ({{ row.accrual_date }})</p>
          </div>
        </template>
        <template #cell-total_recognized_expense="{ row }">
          {{ formatRupiah(row.total_recognized_expense as string) }}
        </template>
        <template #cell-total_net_payable="{ row }">
          {{ formatRupiah(row.total_net_payable as string) }}
        </template>
        <template #cell-status="{ row }">
          <StatusPill :tone="statusTone(row.status as string)">{{ row.status }}</StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <div class="flex items-center justify-end gap-1.5">
            <AppButton size="sm" variant="ghost" @click="openDetail(row as unknown as PayrollRunRecord)">
              <Eye class="w-3.5 h-3.5 mr-1" /> Rincian
            </AppButton>
            <AppButton
              v-if="canExport && ['approved', 'partially_disbursed', 'disbursed'].includes(row.status as string)"
              size="sm"
              variant="secondary"
              @click="handleDownloadBatchPdf(row as unknown as PayrollRunRecord)"
            >
              <Download class="w-3.5 h-3.5 mr-1" /> Slip PDF
            </AppButton>
            <AppButton
              v-if="['draft', 'pending_approval'].includes(row.status as string) && canApproveRecord('payroll.approve', row.created_by as number | null).allowed"
              size="sm"
              variant="primary"
              @click="askApprove(row as unknown as PayrollRunRecord)"
            >
              <CheckCircle2 class="w-3.5 h-3.5 mr-1" /> Sahkan &amp; Post
            </AppButton>
            <AppButton
              v-if="canGenerate && ['draft', 'pending_approval'].includes(row.status as string)"
              size="sm"
              variant="danger"
              @click="askCancel(row as unknown as PayrollRunRecord)"
            >
              <XCircle class="w-3.5 h-3.5 mr-1" /> Batal
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppCard v-if="mySlips.length > 0">
      <h3 class="text-sm font-semibold text-[var(--ink)] mb-3">Slip Honorarium Saya (Self-Service)</h3>
      <div class="divide-y divide-[var(--line)]">
        <div v-for="slip in mySlips" :key="slip.id" class="py-2.5 flex items-center justify-between gap-4">
          <div>
            <p class="text-sm font-medium text-[var(--ink)]">
              {{ slip.slip_number }} &mdash; {{ slip.payroll_run?.description }}
            </p>
            <p class="text-xs text-[var(--muted)]">
              Bersih: {{ formatRupiah(slip.net_payable_amount) }} | Status: {{ slip.payment_status }}
            </p>
          </div>
          <AppButton size="sm" variant="secondary" @click="downloadMySlipPdf(slip.id, slip.slip_number)">
            <Download class="w-3.5 h-3.5 mr-1" /> Unduh PDF
          </AppButton>
        </div>
      </div>
    </AppCard>

    <AppModal v-model:open="createOpen" title="Hitung Batch Honor Bulanan">
      <form class="space-y-4" @submit.prevent="handleCreateRun">
        <AppField label="Periode Absensi Sah" required>
          <select
            v-model="createForm.attendance_period_id"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          >
            <option value="">-- Pilih periode absensi approved --</option>
            <option v-for="p in approvedPeriods" :key="p.id" :value="p.id">
              {{ p.code }} &mdash; {{ p.name }}
            </option>
          </select>
        </AppField>
        <AppField label="Tanggal Pengakuan Beban (Akrual)" required>
          <input
            v-model="createForm.accrual_date"
            type="date"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          />
        </AppField>
        <AppField label="Keterangan Batch">
          <input
            v-model="createForm.description"
            type="text"
            placeholder="Honor Staff Bulanan"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          />
        </AppField>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton variant="ghost" @click="createOpen = false">Tutup</AppButton>
          <AppButton type="submit" variant="primary" :loading="saving">Hitung &amp; Ajukan</AppButton>
        </div>
      </form>
    </AppModal>

    <AppModal v-model:open="detailOpen" :title="`Rincian Slip: ${detailRun?.run_number ?? ''}`" wide>
      <div v-if="detailRun" class="space-y-3">
        <p class="text-xs text-[var(--muted)]">
          Jurnal GL: <strong>{{ detailRun.journal_entry?.entry_number ?? 'Draft' }}</strong> |
          Beban 5110: <strong>{{ formatRupiah(detailRun.total_recognized_expense) }}</strong> |
          Bersih 2300: <strong>{{ formatRupiah(detailRun.total_net_payable) }}</strong>
        </p>
        <DataTable
          label="Rincian Slip Pegawai"
          :columns="slipColumns"
          :rows="(detailRun.items ?? []) as unknown as Record<string, unknown>[]"
        >
          <template #cell-slip_number="{ row }">
            <div>
              <p class="font-medium text-[var(--ink)]">{{ (row.staff_profile as any)?.full_name ?? '-' }}</p>
              <p class="text-xs text-[var(--muted)]">{{ row.slip_number }}</p>
            </div>
          </template>
          <template #cell-gross_earning_amount="{ row }">
            {{ formatRupiah(row.gross_earning_amount as string) }}
          </template>
          <template #cell-attendance_penalty_amount="{ row }">
            {{ formatRupiah(row.attendance_penalty_amount as string) }}
          </template>
          <template #cell-net_payable_amount="{ row }">
            {{ formatRupiah(row.net_payable_amount as string) }}
          </template>
          <template #cell-payment_status="{ row }">
            <StatusPill :tone="statusTone(row.payment_status as string)">{{ row.payment_status }}</StatusPill>
          </template>
          <template #cell-actions="{ row }">
            <AppButton
              v-if="canExport"
              size="sm"
              variant="ghost"
              @click="handleDownloadSlip(detailRun.id, row as unknown as PayrollRunItemRecord)"
            >
              <Download class="w-3.5 h-3.5" />
            </AppButton>
          </template>
        </DataTable>
      </div>
    </AppModal>

    <ConfirmDialog
      v-model:open="approveOpen"
      title="Sahkan & Posting Batch Honor ke GL?"
      :message="`Pengesahan batch ${pendingRun?.run_number ?? ''} akan memposting jurnal akrual Dr 5110 / Cr 2300 dan mengunci periode absensi secara permanen.`"
      confirm-label="Sahkan & Posting"
      :loading="saving"
      @confirm="confirmApprove"
    />

    <ConfirmDialog
      v-model:open="cancelOpen"
      title="Batalkan Draf Batch Honor?"
      :message="`Batalkan batch ${pendingRun?.run_number ?? ''}? Periode absensi akan dapat dihitung ulang setelah dibatalkan.`"
      confirm-label="Batalkan Batch"
      variant="danger"
      :loading="saving"
      @confirm="confirmCancel"
    />
  </div>
</template>
