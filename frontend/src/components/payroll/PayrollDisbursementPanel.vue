<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { Banknote, CheckCircle2, FileSpreadsheet, RefreshCw } from 'lucide-vue-next';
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
import { fetchBankAccounts } from '@/services/masterDataApi';
import {
  approveAndPostDisbursement,
  createPayrollDisbursement,
  downloadDisbursementXlsx,
  fetchPayrollDisbursements,
  fetchPayrollReconciliation,
  fetchPayrollRuns,
} from '@/services/payrollApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { BankAccountRecord } from '@/types/accounting';
import type { PayrollDisbursementRecord, PayrollReconciliationReport, PayrollRunRecord } from '@/types/payroll';

const emit = defineEmits<{ changed: [] }>();

const { formatRupiah } = useMoney();
const { hasPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const saving = ref(false);
const disbursements = ref<PayrollDisbursementRecord[]>([]);
const runs = ref<PayrollRunRecord[]>([]);
const bankAccounts = ref<BankAccountRecord[]>([]);
const recon = ref<PayrollReconciliationReport | null>(null);

const createOpen = ref(false);
const form = reactive({
  payroll_run_id: '' as string | number,
  bank_account_id: '' as string | number,
  disbursement_date: new Date().toISOString().slice(0, 10),
  payment_method: 'bank_transfer' as 'bank_transfer' | 'cash',
  reference_no: '',
  notes: '',
  submit: true,
});

const approveOpen = ref(false);
const pendingDisb = ref<PayrollDisbursementRecord | null>(null);

const canGenerate = computed(() => hasPermission('payroll.generate_run'));
const canExport = computed(() => hasPermission('payroll.export'));
const payableRuns = computed(() =>
  runs.value.filter((r) => ['approved', 'partially_disbursed'].includes(r.status))
);

const columns: TableColumn[] = [
  { key: 'disbursement_number', label: 'No. Pencairan & Batch' },
  { key: 'bank_account', label: 'Sumber Dana (11xx)' },
  { key: 'disbursement_date', label: 'Tanggal', mono: true },
  { key: 'total_amount', label: 'Nominal Cair', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

async function loadData() {
  loading.value = true;
  try {
    const [d, r, b, rec] = await Promise.all([
      fetchPayrollDisbursements(),
      fetchPayrollRuns(),
      fetchBankAccounts(),
      fetchPayrollReconciliation(),
    ]);
    disbursements.value = d;
    runs.value = r;
    bankAccounts.value = b.filter((acct) => acct.is_active);
    recon.value = rec;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

function openCreate() {
  form.payroll_run_id = payableRuns.value[0]?.id ?? '';
  form.bank_account_id = bankAccounts.value[0]?.id ?? '';
  form.disbursement_date = new Date().toISOString().slice(0, 10);
  form.payment_method = 'bank_transfer';
  form.reference_no = '';
  form.notes = '';
  form.submit = true;
  createOpen.value = true;
}

async function handleCreate() {
  if (!form.payroll_run_id || !form.bank_account_id) {
    notify.push('Pilih batch honor dan rekening kas/bank pencairan.', 'warn');
    return;
  }
  saving.value = true;
  try {
    const res = await createPayrollDisbursement({
      payroll_run_id: Number(form.payroll_run_id),
      bank_account_id: Number(form.bank_account_id),
      disbursement_date: form.disbursement_date,
      payment_method: form.payment_method,
      reference_no: form.reference_no || undefined,
      notes: form.notes || undefined,
      submit: form.submit,
      idempotency_key: `ui-disb-${form.payroll_run_id}-${Date.now()}`,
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

function askApprove(disb: PayrollDisbursementRecord) {
  pendingDisb.value = disb;
  approveOpen.value = true;
}

async function confirmApprove() {
  if (!pendingDisb.value) return;
  saving.value = true;
  try {
    const res = await approveAndPostDisbursement(pendingDisb.value.id);
    notify.push(res.message, 'good');
    approveOpen.value = false;
    pendingDisb.value = null;
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

onMounted(loadData);
</script>

<template>
  <div class="space-y-4">
    <AppCard v-if="recon">
      <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h2 class="text-sm font-semibold text-[var(--ink)]">Kontrol Subledger Utang Honor vs GL Akun 2300</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Total Diakui: {{ formatRupiah(recon.subledger_accrued_payable) }} |
            Dicairkan: {{ formatRupiah(recon.subledger_disbursed) }} |
            Sisa Utang Subledger: {{ formatRupiah(recon.subledger_outstanding_balance) }} |
            Saldo GL 2300: {{ formatRupiah(recon.gl_2300_balance) }}
          </p>
        </div>
        <StatusPill :tone="recon.is_balanced ? 'good' : 'bad'">
          {{ recon.is_balanced ? '2300 SEIMBANG (0.00)' : `SELISIH ${formatRupiah(recon.discrepancy)}` }}
        </StatusPill>
      </div>
    </AppCard>

    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Daftar Pencairan Kas &amp; Transfer Bank Honor</h2>
          <p class="text-xs text-[var(--muted)]">
            Setiap persetujuan pencairan memposting jurnal pelunasan Dr 2300 / Cr 11xx melalui Single GL Core.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <AppButton size="sm" variant="ghost" :loading="loading" @click="loadData">
            <RefreshCw class="w-4 h-4 mr-1.5" /> Muat Ulang
          </AppButton>
          <AppButton v-if="canGenerate" size="sm" variant="primary" data-testid="btn-new-disbursement" @click="openCreate">
            <Banknote class="w-4 h-4 mr-1.5" /> Ajukan Pencairan
          </AppButton>
        </div>
      </div>

      <DataTable
        label="Daftar Pencairan Honor Staff"
        :columns="columns"
        :rows="disbursements as unknown as Record<string, unknown>[]"
        empty-text="Belum ada pengajuan pencairan honor."
      >
        <template #cell-disbursement_number="{ row }">
          <div>
            <p class="font-semibold text-[var(--ink)]">{{ row.disbursement_number }}</p>
            <p class="text-xs text-[var(--muted)]">Batch: {{ (row.payroll_run as any)?.run_number ?? '-' }}</p>
          </div>
        </template>
        <template #cell-bank_account="{ row }">
          {{ (row.bank_account as any)?.bank_name ?? '-' }} ({{ (row.bank_account as any)?.account_number ?? '' }})
        </template>
        <template #cell-total_amount="{ row }">
          {{ formatRupiah(row.total_amount as string) }}
        </template>
        <template #cell-status="{ row }">
          <StatusPill :tone="row.status === 'posted' ? 'good' : 'warn'">{{ row.status }}</StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <div class="flex items-center justify-end gap-1.5">
            <AppButton
              v-if="canExport"
              size="sm"
              variant="secondary"
              @click="downloadDisbursementXlsx(row.id as number, row.disbursement_number as string)"
            >
              <FileSpreadsheet class="w-3.5 h-3.5 mr-1" /> XLSX
            </AppButton>
            <AppButton
              v-if="['draft', 'pending_approval'].includes(row.status as string) && canApproveRecord('payroll.approve', row.created_by as number | null).allowed"
              size="sm"
              variant="primary"
              @click="askApprove(row as unknown as PayrollDisbursementRecord)"
            >
              <CheckCircle2 class="w-3.5 h-3.5 mr-1" /> Sahkan &amp; Cairkan
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppModal v-model:open="createOpen" title="Ajukan Pencairan Honor Staff">
      <form class="space-y-4" @submit.prevent="handleCreate">
        <AppField label="Batch Honor Siap Cair" required>
          <select
            v-model="form.payroll_run_id"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          >
            <option value="">-- Pilih batch honor approved --</option>
            <option v-for="r in payableRuns" :key="r.id" :value="r.id">
              {{ r.run_number }} &mdash; {{ r.description }}
            </option>
          </select>
        </AppField>
        <AppField label="Rekening Sumber Dana (11xx)" required>
          <select
            v-model="form.bank_account_id"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          >
            <option v-for="b in bankAccounts" :key="b.id" :value="b.id">
              {{ b.bank_name }} ({{ b.account_number }})
            </option>
          </select>
        </AppField>
        <div class="grid grid-cols-2 gap-3">
          <AppField label="Tanggal Pencairan" required>
            <input
              v-model="form.disbursement_date"
              type="date"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            />
          </AppField>
          <AppField label="Metode" required>
            <select
              v-model="form.payment_method"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            >
              <option value="bank_transfer">Transfer Bank</option>
              <option value="cash">Kas Tunai</option>
            </select>
          </AppField>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton variant="ghost" @click="createOpen = false">Tutup</AppButton>
          <AppButton type="submit" variant="primary" :loading="saving">Ajukan Pencairan Penuh</AppButton>
        </div>
      </form>
    </AppModal>

    <ConfirmDialog
      v-model:open="approveOpen"
      title="Sahkan Pencairan Honor?"
      :message="`Persetujuan ${pendingDisb?.disbursement_number ?? ''} (${formatRupiah(pendingDisb?.total_amount ?? '0.00')}) akan memposting Dr 2300 / Cr 11xx.`"
      confirm-label="Sahkan & Posting"
      :loading="saving"
      @confirm="confirmApprove"
    />
  </div>
</template>
