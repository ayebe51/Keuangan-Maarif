<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { CheckCircle2, Plus, RefreshCw, RotateCcw, Send, ShieldAlert, XCircle } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  createFundAllocation,
  fetchFundAllocations,
  fetchFunds,
  transitionFundAllocation,
} from '@/services/fundsApi';
import { fetchBankAccounts } from '@/services/masterDataApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { BankAccountRecord } from '@/types/accounting';
import type { FundAllocationRecord, FundRecord } from '@/types/funds';
import { formatDateId } from '@/utils/date';

const emit = defineEmits<{
  changed: [];
}>();

const { formatRupiah } = useMoney();
const { hasPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const busyId = ref<number | null>(null);
const allocations = ref<FundAllocationRecord[]>([]);
const funds = ref<FundRecord[]>([]);
const bankAccounts = ref<BankAccountRecord[]>([]);

const createOpen = ref(false);
const submitting = ref(false);
const formError = ref<string | null>(null);
const form = reactive({
  fund_id: null as number | null,
  allocation_date: new Date().toISOString().slice(0, 10),
  source_type: 'cash_receipt',
  bank_account_id: null as number | null,
  allocated_amount: '0.00',
  description: '',
});

const canAllocate = computed(() => hasPermission('fund.allocate'));
const canApprove = computed(() => hasPermission('fund.approve'));
const canReverse = computed(() => hasPermission('fund.reverse'));

const columns: TableColumn[] = [
  { key: 'allocation_date', label: 'Tanggal' },
  { key: 'allocation_number', label: 'Nomor & Dana' },
  { key: 'allocated_amount', label: 'Nominal Alokasi', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asAlloc(row: Record<string, unknown>): FundAllocationRecord {
  return row as unknown as FundAllocationRecord;
}

function statusTone(status: string): 'good' | 'warn' | 'bad' | 'info' | 'neutral' {
  switch (status) {
    case 'approved':
    case 'active':
      return 'good';
    case 'submitted':
      return 'warn';
    case 'rejected':
    case 'cancelled':
      return 'bad';
    default:
      return 'neutral';
  }
}

async function loadData() {
  loading.value = true;
  try {
    const [allocList, fundList, bankList] = await Promise.all([
      fetchFundAllocations(),
      funds.value.length > 0 ? Promise.resolve(funds.value) : fetchFunds(),
      bankAccounts.value.length > 0 ? Promise.resolve(bankAccounts.value) : fetchBankAccounts(),
    ]);
    allocations.value = allocList;
    funds.value = fundList;
    bankAccounts.value = bankList;
    if (!form.fund_id && fundList.length > 0) form.fund_id = fundList[0].id;
    if (!form.bank_account_id && bankList.length > 0) form.bank_account_id = bankList[0].id;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function submitCreate() {
  formError.value = null;
  if (!form.fund_id || !form.allocation_date) {
    formError.value = 'Pilih dana dan tanggal alokasi.';
    return;
  }
  submitting.value = true;
  try {
    const res = await createFundAllocation({
      fund_id: form.fund_id,
      allocation_date: form.allocation_date,
      source_type: form.source_type,
      bank_account_id: form.bank_account_id,
      allocated_amount: form.allocated_amount,
      description: form.description.trim() || null,
    });
    notify.push(res.message, 'good');
    createOpen.value = false;
    form.description = '';
    await loadData();
    emit('changed');
  } catch (err) {
    formError.value = extractApiError(err).message;
  } finally {
    submitting.value = false;
  }
}

async function runAction(
  row: FundAllocationRecord,
  action: 'submit' | 'approve' | 'reject' | 'cancel' | 'reverse'
) {
  busyId.value = row.id;
  try {
    const body =
      action === 'reject' || action === 'reverse'
        ? { reason: 'Penyesuaian / pembatalan alokasi dana' }
        : undefined;
    const res = await transitionFundAllocation(row.id, action, body);
    notify.push(res.message, 'good');
    await loadData();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

onMounted(() => {
  loadData();
});
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Alokasi Dana (GL 21xx)</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Penetapan alokasi penerimaan dana terikat/program dengan persetujuan Maker-Checker.
          </p>
        </div>
        <div class="flex flex-wrap gap-2">
          <AppButton v-if="canAllocate" variant="primary" size="sm" @click="createOpen = true">
            <Plus :size="15" />
            Buat Draf Alokasi
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="columns"
        :rows="allocations as unknown as Record<string, unknown>[]"
        label="Daftar alokasi dana"
        empty-text="Belum ada alokasi dana tercatat."
      >
        <template #cell-allocation_date="{ row }">
          <span class="whitespace-nowrap">{{ formatDateId(asAlloc(row).allocation_date) }}</span>
        </template>
        <template #cell-allocation_number="{ row }">
          <div class="text-xs">
            <p class="font-mono-num font-semibold">{{ asAlloc(row).allocation_number }}</p>
            <p class="text-[var(--ink-2)]">{{ asAlloc(row).fund?.name ?? `Fund #${asAlloc(row).fund_id}` }}</p>
          </div>
        </template>
        <template #cell-allocated_amount="{ row }">
          <span class="font-mono-num font-semibold">{{ formatRupiah(asAlloc(row).allocated_amount) }}</span>
        </template>
        <template #cell-status="{ row }">
          <div class="space-y-1">
            <StatusPill :tone="statusTone(asAlloc(row).status)">{{ asAlloc(row).status }}</StatusPill>
            <p
              v-if="
                asAlloc(row).status === 'submitted' &&
                canApprove &&
                !canApproveRecord('fund.approve', asAlloc(row).created_by).allowed
              "
              class="text-xs text-[var(--warn)] flex items-center gap-1"
            >
              <ShieldAlert :size="13" class="shrink-0" />
              <span>Maker tidak boleh menyetujui sendiri</span>
            </p>
          </div>
        </template>
        <template #cell-actions="{ row }">
          <div class="flex flex-wrap justify-end gap-1.5">
            <AppButton
              v-if="canAllocate && asAlloc(row).status === 'draft'"
              variant="secondary"
              size="sm"
              :loading="busyId === asAlloc(row).id"
              @click="runAction(asAlloc(row), 'submit')"
            >
              <Send :size="14" />
              Ajukan
            </AppButton>
            <AppButton
              v-if="canApprove && asAlloc(row).status === 'submitted'"
              variant="primary"
              size="sm"
              :disabled="!canApproveRecord('fund.approve', asAlloc(row).created_by).allowed"
              :loading="busyId === asAlloc(row).id"
              @click="runAction(asAlloc(row), 'approve')"
            >
              <CheckCircle2 :size="14" />
              Setujui
            </AppButton>
            <AppButton
              v-if="canApprove && asAlloc(row).status === 'submitted'"
              variant="danger"
              size="sm"
              @click="runAction(asAlloc(row), 'reject')"
            >
              <XCircle :size="14" />
              Tolak
            </AppButton>
            <AppButton
              v-if="canReverse && asAlloc(row).status === 'approved'"
              variant="ghost"
              size="sm"
              @click="runAction(asAlloc(row), 'reverse')"
            >
              <RotateCcw :size="14" />
              Reverse
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppModal :open="createOpen" title="Buat Draf Alokasi Dana" @close="createOpen = false">
      <div class="space-y-3.5">
        <div v-if="formError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ formError }}
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Master Dana" required>
            <select :id="id" v-model="form.fund_id" class="maarif-input">
              <option v-for="f in funds" :key="f.id" :value="f.id">{{ f.code }} - {{ f.name }}</option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Tanggal Alokasi" required>
            <input :id="id" v-model="form.allocation_date" type="date" class="maarif-input" />
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Sumber Alokasi" required>
            <select :id="id" v-model="form.source_type" class="maarif-input">
              <option value="cash_receipt">Penerimaan Kas / Bank</option>
              <option value="internal_transfer">Transfer Dana Internal</option>
              <option value="budget_appropriation">Penetapan Anggaran</option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Rekening Bank">
            <select :id="id" v-model="form.bank_account_id" class="maarif-input">
              <option v-for="b in bankAccounts" :key="b.id" :value="b.id">
                {{ b.account_name }} ({{ b.account_number }})
              </option>
            </select>
          </AppField>
        </div>
        <AppField v-slot="{ id }" label="Nominal Alokasi (Rp)" required>
          <input :id="id" v-model="form.allocated_amount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
        </AppField>
        <AppField v-slot="{ id }" label="Keterangan">
          <input :id="id" v-model="form.description" type="text" class="maarif-input" placeholder="Alokasi penerimaan dana program..." />
        </AppField>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="submitting" @click="submitCreate">
          Simpan Draf Alokasi
        </AppButton>
      </template>
    </AppModal>
  </div>
</template>
