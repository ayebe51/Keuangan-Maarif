<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { CheckCircle2, Plus, RefreshCw, RotateCcw, Send, ShieldAlert, Sparkles } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { centsToDecimalString, parseMoneyToCents, useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  createFundCommitment,
  createFundRealization,
  createFundReturn,
  fetchAllocationEntitlements,
  fetchFundAllocations,
  fetchFundCommitments,
  fetchFundRealizations,
  fetchFundReturns,
  matchBankFundRealizations,
  transitionFundCommitment,
  transitionFundRealization,
  transitionFundReturn,
} from '@/services/fundsApi';
import { fetchBankAccounts } from '@/services/masterDataApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { BankAccountRecord } from '@/types/accounting';
import type {
  AllocationEntitlementRecord,
  FundAllocationRecord,
  FundCommitmentRecord,
  FundRealizationRecord,
  FundReturnRecord,
} from '@/types/funds';
import { formatDateId } from '@/utils/date';

const props = defineProps<{
  preselectedEntitlementId?: number | null;
}>();

const emit = defineEmits<{
  changed: [];
  'clear-preselected-entitlement': [];
}>();

const { formatRupiah } = useMoney();
const { hasPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const mode = ref<'realizations' | 'commitments' | 'returns'>('realizations');
const loading = ref(false);
const matching = ref(false);
const busyId = ref<number | null>(null);

const commitments = ref<FundCommitmentRecord[]>([]);
const realizations = ref<FundRealizationRecord[]>([]);
const returns = ref<FundReturnRecord[]>([]);
const allocations = ref<FundAllocationRecord[]>([]);
const bankAccounts = ref<BankAccountRecord[]>([]);
const entitlements = ref<AllocationEntitlementRecord[]>([]);

const modalOpen = ref(false);
const submitting = ref(false);
const formError = ref<string | null>(null);

const commForm = reactive({
  fund_allocation_id: null as number | null,
  commitment_date: new Date().toISOString().slice(0, 10),
  committed_amount: '0.00',
  description: '',
});

const realForm = reactive({
  fund_allocation_id: null as number | null,
  allocation_entitlement_id: null as number | null,
  realization_date: new Date().toISOString().slice(0, 10),
  bank_account_id: null as number | null,
  amount: '0.00',
  description: '',
});

const retForm = reactive({
  fund_realization_id: null as number | null,
  return_date: new Date().toISOString().slice(0, 10),
  bank_account_id: null as number | null,
  amount: '0.00',
  reason: '',
});

const canAllocate = computed(() => hasPermission('fund.allocate'));
const canRealize = computed(() => hasPermission('fund.realize'));
const canReturn = computed(() => hasPermission('fund.return'));
const canApprove = computed(() => hasPermission('fund.approve'));
const canReverse = computed(() => hasPermission('fund.reverse'));

const approvedAllocations = computed(() =>
  allocations.value.filter((a) => a.status === 'approved' || a.status === 'active')
);
const approvedRealizations = computed(() =>
  realizations.value.filter((r) => r.status === 'approved')
);

const columns: TableColumn[] = [
  { key: 'date', label: 'Tanggal' },
  { key: 'number', label: 'Nomor & Keterangan' },
  { key: 'amount', label: 'Nominal', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const modeOptions = [
  { value: 'realizations', label: 'Realisasi Pencairan' },
  { value: 'commitments', label: 'Komitmen (Encumbrance)' },
  { value: 'returns', label: 'Pengembalian / LPJ Sisa' },
];

function asCommit(row: Record<string, unknown>): FundCommitmentRecord {
  return row as unknown as FundCommitmentRecord;
}
function asReal(row: Record<string, unknown>): FundRealizationRecord {
  return row as unknown as FundRealizationRecord;
}
function asRet(row: Record<string, unknown>): FundReturnRecord {
  return row as unknown as FundReturnRecord;
}

function statusTone(status: string): 'good' | 'warn' | 'bad' | 'neutral' {
  switch (status) {
    case 'approved':
    case 'active':
      return 'good';
    case 'submitted':
    case 'draft':
      return 'warn';
    case 'rejected':
    case 'cancelled':
      return 'bad';
    default:
      return 'neutral';
  }
}

async function loadAll() {
  loading.value = true;
  try {
    const [cList, rList, retList, allocList, bankList, entList] = await Promise.all([
      fetchFundCommitments(),
      fetchFundRealizations(),
      fetchFundReturns(),
      fetchFundAllocations(),
      bankAccounts.value.length > 0 ? Promise.resolve(bankAccounts.value) : fetchBankAccounts(),
      fetchAllocationEntitlements().catch(() => [] as AllocationEntitlementRecord[]),
    ]);
    commitments.value = cList;
    realizations.value = rList;
    returns.value = retList;
    allocations.value = allocList;
    bankAccounts.value = bankList;
    entitlements.value = entList;
    if (!commForm.fund_allocation_id && approvedAllocations.value.length > 0) {
      commForm.fund_allocation_id = approvedAllocations.value[0].id;
      realForm.fund_allocation_id = approvedAllocations.value[0].id;
    }
    if (!realForm.bank_account_id && bankList.length > 0) {
      realForm.bank_account_id = bankList[0].id;
      retForm.bank_account_id = bankList[0].id;
    }
    if (props.preselectedEntitlementId) {
      applyPreselectedEntitlement(props.preselectedEntitlementId);
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

function applyPreselectedEntitlement(entId: number | null | undefined) {
  if (!entId) return;
  const ent = entitlements.value.find((e) => e.id === entId);
  if (!ent) return;
  mode.value = 'realizations';
  realForm.allocation_entitlement_id = ent.id;
  onSelectEntitlement(ent.id);
  modalOpen.value = true;
  emit('clear-preselected-entitlement');
}

function onSelectEntitlement(entId: number | null) {
  if (!entId) return;
  const ent = entitlements.value.find((e) => e.id === entId);
  if (!ent) return;
  if (ent.fund_allocation_id) {
    realForm.fund_allocation_id = ent.fund_allocation_id;
  }
  const rem = parseMoneyToCents(ent.entitled_amount) - parseMoneyToCents(ent.disbursed_amount);
  realForm.amount = centsToDecimalString(rem > 0n ? rem : 0n);
  if (!realForm.description.trim()) {
    realForm.description = `Pencairan hak ${ent.recipient_code} (${ent.policy?.policy_code ?? 'Alokasi'})`;
  }
}

watch(
  () => props.preselectedEntitlementId,
  (entId) => {
    if (entId && entitlements.value.length > 0) {
      applyPreselectedEntitlement(entId);
    }
  }
);

async function handleMatchBank() {
  matching.value = true;
  try {
    const res = await matchBankFundRealizations();
    notify.push(res.message, 'good');
    await loadAll();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    matching.value = false;
  }
}

async function submitCreate() {
  formError.value = null;
  submitting.value = true;
  try {
    if (mode.value === 'commitments') {
      if (!commForm.fund_allocation_id || commForm.description.trim().length < 3) {
        formError.value = 'Pilih alokasi sumber dan isi deskripsi minimal 3 karakter.';
        submitting.value = false;
        return;
      }
      const res = await createFundCommitment({
        fund_allocation_id: commForm.fund_allocation_id,
        commitment_date: commForm.commitment_date,
        committed_amount: commForm.committed_amount,
        description: commForm.description.trim(),
      });
      notify.push(res.message, 'good');
    } else if (mode.value === 'realizations') {
      if (!realForm.fund_allocation_id || !realForm.bank_account_id || realForm.description.trim().length < 3) {
        formError.value = 'Pilih alokasi sumber, rekening bank, dan deskripsi minimal 3 karakter.';
        submitting.value = false;
        return;
      }
      const res = await createFundRealization({
        fund_allocation_id: realForm.fund_allocation_id,
        allocation_entitlement_id: realForm.allocation_entitlement_id,
        realization_date: realForm.realization_date,
        bank_account_id: realForm.bank_account_id,
        amount: realForm.amount,
        description: realForm.description.trim(),
      });
      notify.push(res.message, 'good');
    } else {
      if (!retForm.fund_realization_id || !retForm.bank_account_id || retForm.reason.trim().length < 3) {
        formError.value = 'Pilih realisasi asal, rekening bank, dan alasan minimal 3 karakter.';
        submitting.value = false;
        return;
      }
      const res = await createFundReturn({
        fund_realization_id: retForm.fund_realization_id,
        return_date: retForm.return_date,
        bank_account_id: retForm.bank_account_id,
        amount: retForm.amount,
        reason: retForm.reason.trim(),
      });
      notify.push(res.message, 'good');
    }
    modalOpen.value = false;
    await loadAll();
    emit('changed');
  } catch (err) {
    formError.value = extractApiError(err).message;
  } finally {
    submitting.value = false;
  }
}

async function runCommitmentAction(row: FundCommitmentRecord, action: 'approve' | 'release' | 'cancel') {
  busyId.value = row.id;
  try {
    const res = await transitionFundCommitment(row.id, action);
    notify.push(res.message, 'good');
    await loadAll();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

async function runRealizationAction(row: FundRealizationRecord, action: 'submit' | 'approve' | 'reject' | 'reverse') {
  busyId.value = row.id;
  try {
    const body = action === 'reject' || action === 'reverse' ? { reason: 'Penyesuaian pencairan dana' } : undefined;
    const res = await transitionFundRealization(row.id, action, body);
    notify.push(res.message, 'good');
    await loadAll();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

async function runReturnAction(row: FundReturnRecord, action: 'submit' | 'approve' | 'reject' | 'reverse') {
  busyId.value = row.id;
  try {
    const body = action === 'reject' || action === 'reverse' ? { reason: 'Penyesuaian pengembalian dana' } : undefined;
    const res = await transitionFundReturn(row.id, action, body);
    notify.push(res.message, 'good');
    await loadAll();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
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
          v-model="mode"
          aria-label="Pilih sub-alur operasional dana"
          :options="modeOptions"
        />

        <div class="flex flex-wrap items-center gap-2">
          <AppButton
            v-if="mode === 'realizations' && (canRealize || canApprove)"
            variant="gold"
            size="sm"
            :loading="matching"
            @click="handleMatchBank"
          >
            <Sparkles :size="15" />
            Cocokkan Mutasi Bank OUT
          </AppButton>
          <AppButton
            v-if="
              (mode === 'realizations' && canRealize) ||
              (mode === 'commitments' && canAllocate) ||
              (mode === 'returns' && canReturn)
            "
            variant="primary"
            size="sm"
            @click="modalOpen = true"
          >
            <Plus :size="15" />
            Buat Draf Baru
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadAll">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <DataTable
        v-if="mode === 'realizations'"
        :columns="columns"
        :rows="realizations as unknown as Record<string, unknown>[]"
        label="Daftar realisasi pencairan dana"
        empty-text="Belum ada realisasi pencairan dana."
      >
        <template #cell-date="{ row }">{{ formatDateId(asReal(row).realization_date) }}</template>
        <template #cell-number="{ row }">
          <div class="text-xs">
            <p class="font-mono-num font-semibold">{{ asReal(row).realization_number }}</p>
            <p class="text-[var(--ink-2)]">{{ asReal(row).description }}</p>
          </div>
        </template>
        <template #cell-amount="{ row }">{{ formatRupiah(asReal(row).amount) }}</template>
        <template #cell-status="{ row }">
          <div class="space-y-1">
            <StatusPill :tone="statusTone(asReal(row).status)">{{ asReal(row).status }}</StatusPill>
            <p
              v-if="asReal(row).status === 'submitted' && canApprove && !canApproveRecord('fund.approve', asReal(row).created_by).allowed"
              class="text-xs text-[var(--warn)] flex items-center gap-1"
            >
              <ShieldAlert :size="13" />
              <span>Maker tidak bisa approve sendiri</span>
            </p>
          </div>
        </template>
        <template #cell-actions="{ row }">
          <div class="flex justify-end gap-1.5">
            <AppButton
              v-if="canRealize && asReal(row).status === 'draft'"
              variant="secondary"
              size="sm"
              @click="runRealizationAction(asReal(row), 'submit')"
            >
              <Send :size="14" />
              Ajukan
            </AppButton>
            <AppButton
              v-if="canApprove && asReal(row).status === 'submitted'"
              variant="primary"
              size="sm"
              :disabled="!canApproveRecord('fund.approve', asReal(row).created_by).allowed"
              @click="runRealizationAction(asReal(row), 'approve')"
            >
              <CheckCircle2 :size="14" />
              Setujui
            </AppButton>
            <AppButton
              v-if="canReverse && asReal(row).status === 'approved'"
              variant="ghost"
              size="sm"
              @click="runRealizationAction(asReal(row), 'reverse')"
            >
              <RotateCcw :size="14" />
              Reverse
            </AppButton>
          </div>
        </template>
      </DataTable>

      <DataTable
        v-else-if="mode === 'commitments'"
        :columns="columns"
        :rows="commitments as unknown as Record<string, unknown>[]"
        label="Daftar komitmen encumbrance dana"
        empty-text="Belum ada komitmen dana."
      >
        <template #cell-date="{ row }">{{ formatDateId(asCommit(row).commitment_date) }}</template>
        <template #cell-number="{ row }">
          <div class="text-xs">
            <p class="font-mono-num font-semibold">{{ asCommit(row).commitment_number }}</p>
            <p class="text-[var(--ink-2)]">{{ asCommit(row).description }}</p>
          </div>
        </template>
        <template #cell-amount="{ row }">{{ formatRupiah(asCommit(row).committed_amount) }}</template>
        <template #cell-status="{ row }">
          <StatusPill :tone="statusTone(asCommit(row).status)">{{ asCommit(row).status }}</StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <div class="flex justify-end gap-1.5">
            <AppButton
              v-if="canApprove && asCommit(row).status === 'draft'"
              variant="primary"
              size="sm"
              :disabled="!canApproveRecord('fund.approve', asCommit(row).created_by).allowed"
              @click="runCommitmentAction(asCommit(row), 'approve')"
            >
              <CheckCircle2 :size="14" />
              Setujui
            </AppButton>
            <AppButton
              v-if="canAllocate && asCommit(row).status === 'active'"
              variant="ghost"
              size="sm"
              @click="runCommitmentAction(asCommit(row), 'release')"
            >
              Lepaskan
            </AppButton>
          </div>
        </template>
      </DataTable>

      <DataTable
        v-else
        :columns="columns"
        :rows="returns as unknown as Record<string, unknown>[]"
        label="Daftar pengembalian sisa dana LPJ"
        empty-text="Belum ada pengembalian sisa dana."
      >
        <template #cell-date="{ row }">{{ formatDateId(asRet(row).return_date) }}</template>
        <template #cell-number="{ row }">
          <div class="text-xs">
            <p class="font-mono-num font-semibold">{{ asRet(row).return_number }}</p>
            <p class="text-[var(--ink-2)]">{{ asRet(row).reason }}</p>
          </div>
        </template>
        <template #cell-amount="{ row }">{{ formatRupiah(asRet(row).amount) }}</template>
        <template #cell-status="{ row }">
          <StatusPill :tone="statusTone(asRet(row).status)">{{ asRet(row).status }}</StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <div class="flex justify-end gap-1.5">
            <AppButton
              v-if="canReturn && asRet(row).status === 'draft'"
              variant="secondary"
              size="sm"
              @click="runReturnAction(asRet(row), 'submit')"
            >
              <Send :size="14" />
              Ajukan
            </AppButton>
            <AppButton
              v-if="canApprove && asRet(row).status === 'submitted'"
              variant="primary"
              size="sm"
              :disabled="!canApproveRecord('fund.approve', asRet(row).created_by).allowed"
              @click="runReturnAction(asRet(row), 'approve')"
            >
              <CheckCircle2 :size="14" />
              Setujui
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppModal
      :open="modalOpen"
      :title="mode === 'realizations' ? 'Buat Draf Realisasi Pencairan' : mode === 'commitments' ? 'Buat Draf Komitmen Dana' : 'Buat Draf Pengembalian Sisa Dana'"
      @close="modalOpen = false"
    >
      <div class="space-y-3.5">
        <div v-if="formError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ formError }}
        </div>

        <template v-if="mode === 'realizations'">
          <AppField v-slot="{ id }" label="Tautkan ke Hak Alokasi / Entitlement (Opsional)">
            <select
              :id="id"
              v-model="realForm.allocation_entitlement_id"
              class="maarif-input"
              @change="onSelectEntitlement(realForm.allocation_entitlement_id)"
            >
              <option :value="null">Pencairan Umum (Tanpa Entitlement Policy)</option>
              <option v-for="ent in entitlements" :key="ent.id" :value="ent.id">
                {{ ent.recipient_code }} · {{ formatRupiah(ent.entitled_amount) }} [{{ ent.settlement_gate_status }}]
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Alokasi Sumber" required>
            <select :id="id" v-model="realForm.fund_allocation_id" class="maarif-input">
              <option v-for="al in approvedAllocations" :key="al.id" :value="al.id">
                {{ al.allocation_number }} ({{ al.fund?.name }})
              </option>
            </select>
          </AppField>
          <div class="grid grid-cols-2 gap-3">
            <AppField v-slot="{ id }" label="Tanggal" required>
              <input :id="id" v-model="realForm.realization_date" type="date" class="maarif-input" />
            </AppField>
            <AppField v-slot="{ id }" label="Rekening Bank" required>
              <select :id="id" v-model="realForm.bank_account_id" class="maarif-input">
                <option v-for="b in bankAccounts" :key="b.id" :value="b.id">{{ b.account_name }}</option>
              </select>
            </AppField>
          </div>
          <AppField v-slot="{ id }" label="Nominal (Rp)" required>
            <input :id="id" v-model="realForm.amount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
          </AppField>
          <AppField v-slot="{ id }" label="Deskripsi" required>
            <input :id="id" v-model="realForm.description" type="text" class="maarif-input" />
          </AppField>
        </template>

        <template v-else-if="mode === 'commitments'">
          <AppField v-slot="{ id }" label="Alokasi Sumber" required>
            <select :id="id" v-model="commForm.fund_allocation_id" class="maarif-input">
              <option v-for="al in approvedAllocations" :key="al.id" :value="al.id">
                {{ al.allocation_number }} ({{ al.fund?.name }})
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Tanggal Komitmen" required>
            <input :id="id" v-model="commForm.commitment_date" type="date" class="maarif-input" />
          </AppField>
          <AppField v-slot="{ id }" label="Nominal Komitmen (Rp)" required>
            <input :id="id" v-model="commForm.committed_amount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
          </AppField>
          <AppField v-slot="{ id }" label="Deskripsi" required>
            <input :id="id" v-model="commForm.description" type="text" class="maarif-input" />
          </AppField>
        </template>

        <template v-else>
          <AppField v-slot="{ id }" label="Realisasi Asal" required>
            <select :id="id" v-model="retForm.fund_realization_id" class="maarif-input">
              <option v-for="rl in approvedRealizations" :key="rl.id" :value="rl.id">
                {{ rl.realization_number }} ({{ formatRupiah(rl.amount) }})
              </option>
            </select>
          </AppField>
          <div class="grid grid-cols-2 gap-3">
            <AppField v-slot="{ id }" label="Tanggal" required>
              <input :id="id" v-model="retForm.return_date" type="date" class="maarif-input" />
            </AppField>
            <AppField v-slot="{ id }" label="Rekening Bank" required>
              <select :id="id" v-model="retForm.bank_account_id" class="maarif-input">
                <option v-for="b in bankAccounts" :key="b.id" :value="b.id">{{ b.account_name }}</option>
              </select>
            </AppField>
          </div>
          <AppField v-slot="{ id }" label="Nominal Pengembalian (Rp)" required>
            <input :id="id" v-model="retForm.amount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
          </AppField>
          <AppField v-slot="{ id }" label="Alasan Pengembalian / LPJ" required>
            <input :id="id" v-model="retForm.reason" type="text" class="maarif-input" />
          </AppField>
        </template>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="submitting" @click="submitCreate">
          Simpan Draf
        </AppButton>
      </template>
    </AppModal>
  </div>
</template>
