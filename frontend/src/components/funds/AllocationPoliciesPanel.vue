<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  Calculator,
  CheckCircle2,
  Lock,
  Plus,
  RefreshCw,
  Send,
  ShieldAlert,
  Trash2,
  Wallet,
  XCircle,
} from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { centsToDecimalString, parseMoneyToCents, useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  accrueAllocationEntitlements,
  createAllocationPolicy,
  fetchAllocationEntitlements,
  fetchAllocationPolicies,
  fetchFundAllocations,
  fetchFunds,
  previewAllocationPolicyCalculation,
  transitionAllocationPolicy,
} from '@/services/fundsApi';
import { fetchAccounts } from '@/services/masterDataApi';
import { fetchReceivables } from '@/services/receivablesApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { AccountRecord } from '@/types/accounting';
import type {
  AllocationCalculationPreview,
  AllocationEntitlementRecord,
  AllocationModelCode,
  AllocationPolicyRecord,
  FundAllocationRecord,
  FundRecord,
} from '@/types/funds';
import type { ReceivableRecord } from '@/types/receivables';
import { formatDateId } from '@/utils/date';

const emit = defineEmits<{
  changed: [];
  'realize-entitlement': [entitlementId: number];
}>();

const { formatRupiah } = useMoney();
const { hasPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const subTab = ref<'policies' | 'entitlements'>('policies');
const gateFilter = ref<string>('ALL');
const loading = ref(false);
const busyId = ref<number | null>(null);

const policies = ref<AllocationPolicyRecord[]>([]);
const entitlements = ref<AllocationEntitlementRecord[]>([]);
const funds = ref<FundRecord[]>([]);
const allocations = ref<FundAllocationRecord[]>([]);
const accounts = ref<AccountRecord[]>([]);
const receivables = ref<ReceivableRecord[]>([]);

const canAllocate = computed(() => hasPermission('fund.allocate') || hasPermission('fund.manage'));
const canApprove = computed(() => hasPermission('fund.approve'));
const canRealize = computed(() => hasPermission('fund.realize'));

const createModalOpen = ref(false);
const createSubmitting = ref(false);
const createError = ref<string | null>(null);

const calcModalOpen = ref(false);
const activePolicy = ref<AllocationPolicyRecord | null>(null);
const previewResult = ref<AllocationCalculationPreview | null>(null);
const previewLoading = ref(false);
const accrueSubmitting = ref(false);
const calcError = ref<string | null>(null);

// Mandatory ConfirmDialog for rejecting allocation policy (min 10 trimmed chars)
const rejectDialogOpen = ref(false);
const rejectTarget = ref<AllocationPolicyRecord | null>(null);
const rejectReason = ref('');
const rejectError = ref<string | null>(null);
const rejectSubmitting = ref(false);

const rejectTrimmedLength = computed(() => rejectReason.value.trim().length);
const rejectReasonValid = computed(() => rejectTrimmedLength.value >= 10);

function openRejectPolicyDialog(row: AllocationPolicyRecord) {
  rejectTarget.value = row;
  rejectReason.value = '';
  rejectError.value = null;
  rejectDialogOpen.value = true;
}

function closeRejectPolicyDialog() {
  rejectDialogOpen.value = false;
  rejectTarget.value = null;
  rejectReason.value = '';
  rejectError.value = null;
}

async function confirmRejectPolicy() {
  if (!rejectTarget.value || rejectSubmitting.value) return;
  const trimmed = rejectReason.value.trim();
  if (trimmed.length < 10) {
    rejectError.value = 'Alasan penolakan kebijakan wajib diisi minimal 10 karakter (tidak termasuk spasi kosong).';
    return;
  }
  rejectError.value = null;
  rejectSubmitting.value = true;
  const target = rejectTarget.value;
  try {
    const res = await transitionAllocationPolicy(target.id, 'reject', { reason: trimmed });
    notify.push(res.message, 'good');
    closeRejectPolicyDialog();
    await loadAll();
    emit('changed');
  } catch (err) {
    const msg = extractApiError(err).message;
    rejectError.value = msg;
    notify.push(msg, 'bad');
  } finally {
    rejectSubmitting.value = false;
  }
}

const MODEL_OPTIONS: Array<{ value: AllocationModelCode; label: string; basis: string; rateMode: 'FIXED_PER_UNIT' | 'PERCENTAGE' }> = [
  { value: 'per_unit_tariff', label: 'Model A — Tarif Per Siswa / Unit', basis: 'UNIT_QUANTITY', rateMode: 'FIXED_PER_UNIT' },
  { value: 'gross_revenue_percent', label: 'Model B — Persentase Pendapatan Bruto', basis: 'GROSS_REVENUE', rateMode: 'PERCENTAGE' },
  { value: 'sub_allocation_internal', label: 'Model C — Sub-Alokasi Internal', basis: 'BASE_POOL', rateMode: 'PERCENTAGE' },
  { value: 'supplier_discount_cashback', label: 'Model D — Diskon / Cashback Pemasok', basis: 'BASE_POOL', rateMode: 'PERCENTAGE' },
  { value: 'commercial_margin', label: 'Model E — Margin Komersial Bersih', basis: 'NET_PROFIT', rateMode: 'PERCENTAGE' },
];

const policyForm = reactive({
  policy_code: '',
  name: '',
  academic_year: '2026/2027',
  effective_from: new Date().toISOString().slice(0, 10),
  effective_to: '',
  source_type: 'MODUL_MI',
  allocation_model: 'per_unit_tariff' as AllocationModelCode,
  calculation_basis: 'UNIT_QUANTITY',
  requires_full_settlement: true,
  allow_supplier_advance: true,
  notes: '',
  rules: [
    {
      layer_level: 1,
      grade_band: 'ALL',
      recipient_code: 'KAMAD',
      recipient_name: 'Kepala Madrasah',
      is_supplier_advance_eligible: false,
      rate_mode: 'FIXED_PER_UNIT' as 'FIXED_PER_UNIT' | 'PERCENTAGE',
      rate_value: '5000.0000',
      target_fund_id: '',
      target_account_id: '',
    },
  ],
});

const calcForm = reactive({
  fund_allocation_id: null as number | null,
  receivable_id: '' as string,
  batch_key: '',
  units_count: 100,
  grade_band: 'ALL',
  gross_revenue: '0.00',
  cost_of_goods: '0.00',
  direct_costs: '0.00',
  pool_amount: '0.00',
});

const approvedAllocations = computed(() =>
  allocations.value.filter((a) => a.status === 'approved' || a.status === 'active')
);

const filteredEntitlements = computed(() => {
  if (gateFilter.value === 'ALL') return entitlements.value;
  return entitlements.value.filter((e) => e.settlement_gate_status === gateFilter.value);
});

const policyColumns: TableColumn[] = [
  { key: 'policy', label: 'Kode & Nama Kebijakan' },
  { key: 'period', label: 'Tahun Ajaran & Efektif' },
  { key: 'model', label: 'Model & Aturan' },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const entitlementColumns: TableColumn[] = [
  { key: 'recipient', label: 'Penerima & Kebijakan' },
  { key: 'receivable', label: 'Piutang Madrasah' },
  { key: 'entitled', label: 'Hak Alokasi', align: 'right', mono: true },
  { key: 'remaining', label: 'Sisa Belum Cair', align: 'right', mono: true },
  { key: 'gate', label: 'Status Gate' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asPolicy(row: Record<string, unknown>): AllocationPolicyRecord {
  return row as unknown as AllocationPolicyRecord;
}

function asEntitlement(row: Record<string, unknown>): AllocationEntitlementRecord {
  return row as unknown as AllocationEntitlementRecord;
}

function statusTone(status: string): 'good' | 'warn' | 'bad' | 'info' | 'neutral' {
  switch (status) {
    case 'approved':
    case 'ELIGIBLE':
    case 'DISBURSED':
      return 'good';
    case 'pending_approval':
    case 'WAITING_SETTLEMENT':
      return 'warn';
    case 'rejected':
      return 'bad';
    case 'ADVANCE_PAID':
      return 'info';
    default:
      return 'neutral';
  }
}

function modelLabel(code: string): string {
  return MODEL_OPTIONS.find((m) => m.value === code)?.label ?? code;
}

function remainingEntitlementStr(e: AllocationEntitlementRecord): string {
  const rem = parseMoneyToCents(e.entitled_amount) - parseMoneyToCents(e.disbursed_amount);
  return centsToDecimalString(rem > 0n ? rem : 0n);
}

function canRealizeEntitlement(e: AllocationEntitlementRecord): boolean {
  const rem = parseMoneyToCents(e.entitled_amount) - parseMoneyToCents(e.disbursed_amount);
  if (rem <= 0n) return false;
  return e.settlement_gate_status === 'ELIGIBLE' || (e.is_supplier_advance_eligible && e.settlement_gate_status === 'ADVANCE_PAID');
}

function applyModelDefaults(model: AllocationModelCode) {
  const spec = MODEL_OPTIONS.find((m) => m.value === model);
  if (!spec) return;
  policyForm.calculation_basis = spec.basis;
  for (const r of policyForm.rules) {
    r.rate_mode = spec.rateMode;
  }
}

function addRuleRow() {
  const spec = MODEL_OPTIONS.find((m) => m.value === policyForm.allocation_model);
  policyForm.rules.push({
    layer_level: 1,
    grade_band: 'ALL',
    recipient_code: '',
    recipient_name: '',
    is_supplier_advance_eligible: false,
    rate_mode: spec?.rateMode ?? 'FIXED_PER_UNIT',
    rate_value: spec?.rateMode === 'PERCENTAGE' ? '10.0000' : '1000.0000',
    target_fund_id: '',
    target_account_id: '',
  });
}

function removeRuleRow(index: number) {
  if (policyForm.rules.length <= 1) return;
  policyForm.rules.splice(index, 1);
}

async function loadAll() {
  loading.value = true;
  try {
    const [pList, eList, fList, aList] = await Promise.all([
      fetchAllocationPolicies(),
      fetchAllocationEntitlements(),
      funds.value.length > 0 ? Promise.resolve(funds.value) : fetchFunds(),
      allocations.value.length > 0 ? Promise.resolve(allocations.value) : fetchFundAllocations(),
    ]);
    policies.value = pList;
    entitlements.value = eList;
    funds.value = fList;
    allocations.value = aList;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function openCreatePolicyModal() {
  createError.value = null;
  if (accounts.value.length === 0) {
    try {
      accounts.value = await fetchAccounts({ is_postable: true });
    } catch {
      accounts.value = [];
    }
  }
  createModalOpen.value = true;
}

async function submitNewPolicy() {
  createError.value = null;
  createSubmitting.value = true;
  try {
    const res = await createAllocationPolicy({
      policy_code: policyForm.policy_code.trim(),
      name: policyForm.name.trim(),
      academic_year: policyForm.academic_year.trim(),
      effective_from: policyForm.effective_from,
      effective_to: policyForm.effective_to || null,
      source_type: policyForm.source_type.trim().toUpperCase(),
      allocation_model: policyForm.allocation_model,
      calculation_basis: policyForm.calculation_basis,
      requires_full_settlement: policyForm.requires_full_settlement,
      allow_supplier_advance: policyForm.allow_supplier_advance,
      notes: policyForm.notes.trim() || null,
      rules: policyForm.rules.map((r) => ({
        layer_level: r.layer_level,
        grade_band: r.grade_band.trim() || 'ALL',
        recipient_code: r.recipient_code.trim().toUpperCase(),
        recipient_name: r.recipient_name.trim(),
        is_supplier_advance_eligible: r.is_supplier_advance_eligible,
        rate_mode: r.rate_mode,
        rate_value: r.rate_value.trim(),
        target_fund_id: r.target_fund_id ? Number(r.target_fund_id) : null,
        target_account_id: Number(r.target_account_id),
      })),
    });
    notify.push(res.message, 'good');
    createModalOpen.value = false;
    await loadAll();
    emit('changed');
  } catch (err) {
    createError.value = extractApiError(err).message;
  } finally {
    createSubmitting.value = false;
  }
}

async function runPolicyAction(row: AllocationPolicyRecord, action: 'submit' | 'approve' | 'reject') {
  if (action === 'reject') {
    openRejectPolicyDialog(row);
    return;
  }
  busyId.value = row.id;
  try {
    const res = await transitionAllocationPolicy(row.id, action);
    notify.push(res.message, 'good');
    await loadAll();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

async function openCalcModal(policy: AllocationPolicyRecord) {
  activePolicy.value = policy;
  previewResult.value = null;
  calcError.value = null;
  calcForm.batch_key = `${policy.policy_code}-${new Date().toISOString().slice(0, 10)}`;
  if (!calcForm.fund_allocation_id && approvedAllocations.value.length > 0) {
    calcForm.fund_allocation_id = approvedAllocations.value[0].id;
  }
  if (receivables.value.length === 0) {
    try {
      const recRes = await fetchReceivables({ per_page: 50 });
      receivables.value = recRes.data ?? [];
    } catch {
      receivables.value = [];
    }
  }
  calcModalOpen.value = true;
}

function buildCalculationInput() {
  return {
    units_count: Number(calcForm.units_count || 0),
    grade_band: calcForm.grade_band.trim() || 'ALL',
    gross_revenue: calcForm.gross_revenue.trim() || '0.00',
    cost_of_goods: calcForm.cost_of_goods.trim() || '0.00',
    direct_costs: calcForm.direct_costs.trim() || '0.00',
    pool_amount: calcForm.pool_amount.trim() || '0.00',
  };
}

async function handlePreviewCalculation() {
  if (!activePolicy.value) return;
  previewLoading.value = true;
  calcError.value = null;
  try {
    previewResult.value = await previewAllocationPolicyCalculation(activePolicy.value.id, buildCalculationInput());
  } catch (err) {
    calcError.value = extractApiError(err).message;
  } finally {
    previewLoading.value = false;
  }
}

async function handleAccrueEntitlements() {
  if (!activePolicy.value || !calcForm.fund_allocation_id || calcForm.batch_key.trim().length < 2) {
    calcError.value = 'Pilih alokasi dana dan isi Batch Key idempoten minimal 2 karakter.';
    return;
  }
  accrueSubmitting.value = true;
  calcError.value = null;
  try {
    const res = await accrueAllocationEntitlements(activePolicy.value.id, {
      ...buildCalculationInput(),
      fund_allocation_id: calcForm.fund_allocation_id,
      receivable_id: calcForm.receivable_id ? Number(calcForm.receivable_id) : null,
      batch_key: calcForm.batch_key.trim(),
    });
    notify.push(`${res.message} (${res.data.length} hak penerima)`, 'good');
    calcModalOpen.value = false;
    subTab.value = 'entitlements';
    await loadAll();
    emit('changed');
  } catch (err) {
    calcError.value = extractApiError(err).message;
  } finally {
    accrueSubmitting.value = false;
  }
}

onMounted(() => {
  loadAll();
});
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <SegmentedControl
          v-model="subTab"
          aria-label="Pilih sub-tab kebijakan atau hak alokasi"
          :options="[
            { value: 'policies', label: 'Kebijakan & Tarif Alokasi' },
            { value: 'entitlements', label: 'Hak Alokasi & Gate Pencairan' },
          ]"
        />

        <div class="flex flex-wrap items-center gap-2">
          <select v-if="subTab === 'entitlements'" v-model="gateFilter" class="maarif-input !min-h-[36px] text-xs w-[190px]">
            <option value="ALL">Semua Status Gate</option>
            <option value="ELIGIBLE">Siap Cair (ELIGIBLE)</option>
            <option value="WAITING_SETTLEMENT">Menunggu Lunas</option>
            <option value="ADVANCE_PAID">Advance Percetakan</option>
            <option value="DISBURSED">Selesai Dicairkan</option>
          </select>
          <AppButton variant="ghost" size="sm" :loading="loading" @click="loadAll">
            <RefreshCw :size="14" />
            Muat Ulang
          </AppButton>
          <AppButton v-if="subTab === 'policies' && canAllocate" variant="primary" size="sm" @click="openCreatePolicyModal">
            <Plus :size="15" />
            Buat Kebijakan Baru
          </AppButton>
        </div>
      </div>

      <!-- Sub-tab 1: Policies Table -->
      <DataTable
        v-if="subTab === 'policies'"
        label="Daftar kebijakan dan tarif alokasi"
        :columns="policyColumns"
        :rows="policies as unknown as Record<string, unknown>[]"
        :loading="loading"
        empty-text="Belum ada kebijakan tarif alokasi per tahun ajaran."
      >
        <template #cell-policy="{ row }">
          <div class="space-y-0.5">
            <div class="font-semibold text-[var(--ink)]">
              <span class="font-mono-num text-[var(--accent-text)]">{{ asPolicy(row).policy_code }}</span>
              · {{ asPolicy(row).name }}
            </div>
            <div class="text-xs text-[var(--muted)]">
              Sumber: {{ asPolicy(row).source_type }}
              <span v-if="asPolicy(row).requires_full_settlement"> · Gate Lunas Aktif</span>
              <span v-if="asPolicy(row).allow_supplier_advance"> · Advance Pemasok Diizinkan</span>
            </div>
          </div>
        </template>

        <template #cell-period="{ row }">
          <div class="text-xs space-y-0.5">
            <div class="font-semibold text-[var(--ink)]">TP {{ asPolicy(row).academic_year }}</div>
            <div class="text-[var(--muted)]">
              {{ formatDateId(asPolicy(row).effective_from) }}
              s.d. {{ asPolicy(row).effective_to ? formatDateId(asPolicy(row).effective_to) : 'Seterusnya' }}
            </div>
          </div>
        </template>

        <template #cell-model="{ row }">
          <div class="text-xs space-y-0.5">
            <div class="font-medium text-[var(--ink)]">{{ modelLabel(asPolicy(row).allocation_model) }}</div>
            <div class="text-[var(--muted)]">{{ asPolicy(row).rules?.length ?? 0 }} penerima terdaftar</div>
          </div>
        </template>

        <template #cell-status="{ row }">
          <StatusPill :tone="statusTone(asPolicy(row).status)">{{ asPolicy(row).status }}</StatusPill>
        </template>

        <template #cell-actions="{ row }">
          <div class="inline-flex flex-wrap justify-end gap-1.5">
            <AppButton
              v-if="canAllocate && asPolicy(row).status === 'draft'"
              variant="secondary"
              size="sm"
              :loading="busyId === asPolicy(row).id"
              @click="runPolicyAction(asPolicy(row), 'submit')"
            >
              <Send :size="14" />
              Ajukan
            </AppButton>
            <template v-if="canApprove && asPolicy(row).status === 'pending_approval'">
              <AppButton
                variant="primary"
                size="sm"
                :loading="busyId === asPolicy(row).id"
                :disabled="!canApproveRecord('fund.approve', asPolicy(row).created_by).allowed"
                :title="canApproveRecord('fund.approve', asPolicy(row).created_by).reason ?? undefined"
                @click="runPolicyAction(asPolicy(row), 'approve')"
              >
                <CheckCircle2 :size="14" />
                Setujui
              </AppButton>
              <AppButton
                variant="ghost"
                size="sm"
                :loading="busyId === asPolicy(row).id"
                :disabled="!canApproveRecord('fund.approve', asPolicy(row).created_by).allowed"
                @click="runPolicyAction(asPolicy(row), 'reject')"
              >
                <XCircle :size="14" />
                Tolak
              </AppButton>
            </template>
            <AppButton
              v-if="asPolicy(row).status === 'approved'"
              variant="secondary"
              size="sm"
              @click="openCalcModal(asPolicy(row))"
            >
              <Calculator :size="14" />
              Hitung &amp; Catat Hak
            </AppButton>
          </div>
        </template>
      </DataTable>

      <!-- Sub-tab 2: Entitlements & Gate Monitoring -->
      <DataTable
        v-else
        label="Daftar hak alokasi dan status gate pencairan"
        :columns="entitlementColumns"
        :rows="filteredEntitlements as unknown as Record<string, unknown>[]"
        :loading="loading"
        empty-text="Belum ada hak alokasi penerima yang tercatat."
      >
        <template #cell-recipient="{ row }">
          <div class="space-y-0.5">
            <div class="font-semibold text-[var(--ink)]">
              {{ asEntitlement(row).recipient_code }}
              <span v-if="asEntitlement(row).is_supplier_advance_eligible" class="text-[11px] font-semibold text-[var(--info)]">
                (Advance Pemasok)
              </span>
            </div>
            <div class="text-xs text-[var(--muted)]">
              {{ asEntitlement(row).policy?.policy_code }} · {{ asEntitlement(row).fund_allocation?.allocation_number ?? 'Tanpa Alokasi' }}
            </div>
          </div>
        </template>

        <template #cell-receivable="{ row }">
          <div v-if="asEntitlement(row).receivable" class="text-xs space-y-0.5">
            <div class="font-mono-num font-semibold text-[var(--ink)]">{{ asEntitlement(row).receivable?.receivable_number }}</div>
            <div class="text-[var(--muted)]">Status: {{ asEntitlement(row).receivable?.status }}</div>
          </div>
          <span v-else class="text-xs text-[var(--muted)]">Tanpa Faktur Piutang</span>
        </template>

        <template #cell-entitled="{ row }">
          {{ formatRupiah(asEntitlement(row).entitled_amount) }}
        </template>

        <template #cell-remaining="{ row }">
          {{ formatRupiah(remainingEntitlementStr(asEntitlement(row))) }}
        </template>

        <template #cell-gate="{ row }">
          <StatusPill :tone="statusTone(asEntitlement(row).settlement_gate_status)">
            <Lock v-if="asEntitlement(row).settlement_gate_status === 'WAITING_SETTLEMENT'" class="w-3 h-3" aria-hidden="true" />
            {{ asEntitlement(row).settlement_gate_status }}
          </StatusPill>
        </template>

        <template #cell-actions="{ row }">
          <AppButton
            v-if="canRealize && canRealizeEntitlement(asEntitlement(row))"
            variant="primary"
            size="sm"
            @click="emit('realize-entitlement', asEntitlement(row).id)"
          >
            <Wallet :size="14" />
            Cairkan Hak
          </AppButton>
          <span
            v-else-if="asEntitlement(row).settlement_gate_status === 'WAITING_SETTLEMENT'"
            class="text-[11px] font-semibold text-[var(--warn)]"
          >
            Menunggu Piutang PAID
          </span>
        </template>
      </DataTable>
    </AppCard>

    <!-- Create Policy Modal -->
    <AppModal :open="createModalOpen" title="Buat Kebijakan Tarif Alokasi Baru" @close="createModalOpen = false">
      <div class="space-y-3 text-xs">
        <div v-if="createError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-[var(--bad)] font-semibold">
          {{ createError }}
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Kode Kebijakan" required>
            <input :id="id" v-model="policyForm.policy_code" type="text" class="maarif-input" placeholder="MODUL-MI-2627" />
          </AppField>
          <AppField v-slot="{ id }" label="Tahun Ajaran" required>
            <input :id="id" v-model="policyForm.academic_year" type="text" class="maarif-input" placeholder="2026/2027" />
          </AppField>
        </div>

        <AppField v-slot="{ id }" label="Nama Kebijakan" required>
          <input :id="id" v-model="policyForm.name" type="text" class="maarif-input" placeholder="Tarif Bagi Hasil Modul MI Semester 1" />
        </AppField>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <AppField v-slot="{ id }" label="Jenis Sumber" required>
            <input :id="id" v-model="policyForm.source_type" type="text" class="maarif-input" placeholder="MODUL_MI / SK" />
          </AppField>
          <AppField v-slot="{ id }" label="Berlaku Mulai" required>
            <input :id="id" v-model="policyForm.effective_from" type="date" class="maarif-input" />
          </AppField>
          <AppField v-slot="{ id }" label="Berlaku Hingga (Opsional)">
            <input :id="id" v-model="policyForm.effective_to" type="date" class="maarif-input" />
          </AppField>
        </div>

        <AppField v-slot="{ id }" label="Model Perhitungan Alokasi" required>
          <select
            :id="id"
            v-model="policyForm.allocation_model"
            class="maarif-input"
            @change="applyModelDefaults(policyForm.allocation_model)"
          >
            <option v-for="m in MODEL_OPTIONS" :key="m.value" :value="m.value">{{ m.label }}</option>
          </select>
        </AppField>

        <div class="flex flex-wrap gap-4 py-1">
          <label class="inline-flex items-center gap-2 font-semibold text-[var(--ink-2)] cursor-pointer">
            <input v-model="policyForm.requires_full_settlement" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
            Wajib Lunas Piutang (Full-Settlement Gate)
          </label>
          <label class="inline-flex items-center gap-2 font-semibold text-[var(--ink-2)] cursor-pointer">
            <input v-model="policyForm.allow_supplier_advance" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
            Izinkan Advance Pemasok / Percetakan
          </label>
        </div>

        <div class="space-y-2.5 pt-2 border-t border-[var(--line)]">
          <div class="flex items-center justify-between">
            <span class="font-semibold text-[var(--ink)]">Aturan Penerima (Rules)</span>
            <AppButton size="sm" variant="secondary" @click="addRuleRow">
              <Plus :size="14" />
              Tambah Penerima
            </AppButton>
          </div>

          <div
            v-for="(rule, idx) in policyForm.rules"
            :key="idx"
            class="maarif-card-sub p-3 space-y-2 border border-[var(--line)]"
          >
            <div class="flex items-center justify-between">
              <span class="font-semibold">Penerima #{{ idx + 1 }}</span>
              <button v-if="policyForm.rules.length > 1" type="button" class="text-[var(--bad)]" @click="removeRuleRow(idx)">
                <Trash2 :size="14" />
              </button>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
              <input v-model="rule.recipient_code" type="text" class="maarif-input" placeholder="Kode (KAMAD)" />
              <input v-model="rule.recipient_name" type="text" class="maarif-input" placeholder="Nama Penerima" />
              <select v-model="rule.rate_mode" class="maarif-input">
                <option value="FIXED_PER_UNIT">Tarif / Unit (Rp)</option>
                <option value="PERCENTAGE">Persentase (%)</option>
              </select>
              <input v-model="rule.rate_value" type="text" class="maarif-input font-mono-num" placeholder="5000.0000" />
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
              <select v-model="rule.target_account_id" class="maarif-input">
                <option value="">Pilih Akun COA...</option>
                <option v-for="acc in accounts" :key="acc.id" :value="String(acc.id)">
                  {{ acc.code }} - {{ acc.name }}
                </option>
              </select>
              <select v-model="rule.target_fund_id" class="maarif-input">
                <option value="">Tanpa Fund Tujuan</option>
                <option v-for="f in funds" :key="f.id" :value="String(f.id)">{{ f.code }} - {{ f.name }}</option>
              </select>
            </div>
            <label class="inline-flex items-center gap-2 text-[11px] font-semibold text-[var(--ink-2)] cursor-pointer">
              <input v-model="rule.is_supplier_advance_eligible" type="checkbox" class="w-3.5 h-3.5 accent-[var(--accent)]" />
              Boleh dicairkan duluan sebagai Advance Pemasok (sebelum madrasah lunas)
            </label>
          </div>
        </div>
      </div>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="createSubmitting" @click="submitNewPolicy">
          Simpan Draf Kebijakan
        </AppButton>
      </template>
    </AppModal>

    <!-- Calculate Preview & Accrue Entitlements Modal -->
    <AppModal
      :open="calcModalOpen"
      :title="`Simulasi & Catat Hak — ${activePolicy?.policy_code ?? ''}`"
      @close="calcModalOpen = false"
    >
      <div v-if="activePolicy" class="space-y-3 text-xs">
        <div v-if="calcError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-[var(--bad)] font-semibold flex items-start gap-2">
          <ShieldAlert class="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
          <span>{{ calcError }}</span>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Alokasi Dana Sumber" required>
            <select :id="id" v-model="calcForm.fund_allocation_id" class="maarif-input">
              <option v-for="al in approvedAllocations" :key="al.id" :value="al.id">
                {{ al.allocation_number }} ({{ al.fund?.name }})
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Tautkan Faktur Piutang (Opsional)">
            <select :id="id" v-model="calcForm.receivable_id" class="maarif-input">
              <option value="">Tanpa Faktur Piutang</option>
              <option v-for="rec in receivables" :key="rec.id" :value="String(rec.id)">
                {{ rec.receivable_number }} ({{ rec.status }} · {{ formatRupiah(rec.original_amount) }})
              </option>
            </select>
          </AppField>
        </div>

        <!-- Model-specific Input Parameters -->
        <div v-if="activePolicy.allocation_model === 'per_unit_tariff'" class="grid grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Jumlah Unit / Siswa" required>
            <input :id="id" v-model.number="calcForm.units_count" type="number" min="0" class="maarif-input font-mono-num" />
          </AppField>
          <AppField v-slot="{ id }" label="Kelompok Kelas (Grade Band)">
            <input :id="id" v-model="calcForm.grade_band" type="text" class="maarif-input" placeholder="ALL / I-III / IV-VI" />
          </AppField>
        </div>
        <div v-else-if="activePolicy.allocation_model === 'gross_revenue_percent'">
          <AppField v-slot="{ id }" label="Total Pendapatan Bruto (Rp)" required>
            <input :id="id" v-model="calcForm.gross_revenue" type="text" class="maarif-input font-mono-num" />
          </AppField>
        </div>
        <div
          v-else-if="activePolicy.allocation_model === 'sub_allocation_internal' || activePolicy.allocation_model === 'supplier_discount_cashback'"
        >
          <AppField v-slot="{ id }" label="Nilai Pool Dasar / Nilai Cetak (Rp)" required>
            <input :id="id" v-model="calcForm.pool_amount" type="text" class="maarif-input font-mono-num" />
          </AppField>
        </div>
        <div v-else class="grid grid-cols-3 gap-2">
          <AppField v-slot="{ id }" label="Penjualan Bruto">
            <input :id="id" v-model="calcForm.gross_revenue" type="text" class="maarif-input font-mono-num" />
          </AppField>
          <AppField v-slot="{ id }" label="Harga Pokok (HPP)">
            <input :id="id" v-model="calcForm.cost_of_goods" type="text" class="maarif-input font-mono-num" />
          </AppField>
          <AppField v-slot="{ id }" label="Biaya Langsung">
            <input :id="id" v-model="calcForm.direct_costs" type="text" class="maarif-input font-mono-num" />
          </AppField>
        </div>

        <AppField v-slot="{ id }" label="Batch Key Idempoten" required>
          <input :id="id" v-model="calcForm.batch_key" type="text" class="maarif-input font-mono-num" />
        </AppField>

        <div class="flex justify-end">
          <AppButton variant="secondary" size="sm" :loading="previewLoading" @click="handlePreviewCalculation">
            <Calculator :size="14" />
            Pratinjau Perhitungan (BCMath)
          </AppButton>
        </div>

        <div v-if="previewResult" class="maarif-card-sub p-3 space-y-2 border border-[var(--line)]">
          <div class="flex items-center justify-between font-bold text-[var(--ink)]">
            <span>Total Hak Dialokasikan</span>
            <span class="font-mono-num">{{ formatRupiah(previewResult.total_allocated) }}</span>
          </div>
          <div v-for="line in previewResult.lines" :key="line.rule_id" class="flex items-center justify-between">
            <span>
              {{ line.recipient_code }} ({{ line.recipient_name }})
              <span v-if="line.is_supplier_advance_eligible" class="text-[var(--info)]">[Advance]</span>
            </span>
            <span class="font-mono-num font-semibold">{{ formatRupiah(line.computed_amount) }}</span>
          </div>
        </div>
      </div>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Tutup</AppButton>
        <AppButton variant="primary" :loading="accrueSubmitting" @click="handleAccrueEntitlements">
          Catat Hak Penerima (Accrue)
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      :open="rejectDialogOpen"
      title="Konfirmasi Penolakan Kebijakan Alokasi"
      :message="rejectTarget ? `Anda akan menolak kebijakan alokasi ${rejectTarget.policy_code} (${rejectTarget.name}) untuk TP ${rejectTarget.academic_year}. Kebijakan akan dikembalikan dan tidak dapat dipakai untuk perhitungan hak alokasi.` : ''"
      confirm-label="Ya, Tolak Kebijakan"
      variant="danger"
      :loading="rejectSubmitting"
      :confirm-disabled="!rejectReasonValid"
      @update:open="(v) => { if (!v) closeRejectPolicyDialog(); }"
      @cancel="closeRejectPolicyDialog"
      @confirm="confirmRejectPolicy"
    >
      <div class="mt-3 space-y-2">
        <div
          v-if="rejectError"
          role="alert"
          class="rounded-xl bg-[var(--bad-soft)] p-2.5 text-xs text-[var(--bad)]"
        >
          {{ rejectError }}
        </div>
        <AppField v-slot="{ id }" label="Alasan Penolakan (wajib minimal 10 karakter)" required>
          <textarea
            :id="id"
            v-model="rejectReason"
            rows="3"
            class="maarif-input"
            placeholder="Jelaskan alasan penolakan tarif atau penerima kebijakan alokasi..."
          />
        </AppField>
        <p class="text-[11px] text-[var(--muted)]">
          Jumlah karakter terisi (setelah trim):
          <span :class="rejectReasonValid ? 'font-semibold text-[var(--good)]' : 'font-semibold text-[var(--warn)]'">
            {{ rejectTrimmedLength }}/10
          </span>
        </p>
      </div>
    </ConfirmDialog>
  </div>
</template>
