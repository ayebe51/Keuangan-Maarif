<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { CheckCircle2, Play, Plus, RefreshCw, Send, ShieldAlert, XCircle } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import { fetchAccounts } from '@/services/masterDataApi';
import {
  createBillingType,
  createTariff,
  fetchBillingTypes,
  fetchTariffs,
  toggleBillingTypeActive,
  transitionTariff,
} from '@/services/receivablesApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { AccountRecord } from '@/types/accounting';
import type { BillingTypeRecord, TariffVersionRecord } from '@/types/receivables';
import { formatDateId } from '@/utils/date';

const { formatRupiah } = useMoney();
const { hasPermission, hasAnyPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const busyId = ref<number | null>(null);
const billingTypes = ref<BillingTypeRecord[]>([]);
const tariffs = ref<TariffVersionRecord[]>([]);
const accounts = ref<AccountRecord[]>([]);

const btModalOpen = ref(false);
const btSubmitting = ref(false);
const btError = ref<string | null>(null);
const btForm = reactive({
  code: '',
  name: '',
  category: 'routine',
  billing_cycle: 'monthly',
  target_account_id: null as number | null,
  receivable_account_id: null as number | null,
  description: '',
});

const tariffModalOpen = ref(false);
const tariffSubmitting = ref(false);
const tariffError = ref<string | null>(null);
const tariffForm = reactive({
  billing_type_id: null as number | null,
  school_level: 'MI',
  amount: '0.00',
  effective_from: new Date().toISOString().slice(0, 10),
  effective_to: '',
  sk_reference: '',
  description: '',
});

const canCreate = computed(() => hasPermission('receivable.create'));
const canApprove = computed(() =>
  hasAnyPermission(['journal.approve', 'journal.post', 'receivable.approve'])
);

const btColumns: TableColumn[] = [
  { key: 'code', label: 'Kode & Nama Jenis Tagihan' },
  { key: 'category', label: 'Kategori & Siklus' },
  { key: 'accounts', label: 'Akun Piutang & Pendapatan' },
  { key: 'is_active', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const tariffColumns: TableColumn[] = [
  { key: 'billing_type', label: 'Jenis Tagihan & Jenjang' },
  { key: 'amount', label: 'Nominal Tarif', align: 'right', mono: true },
  { key: 'effective_from', label: 'Berlaku' },
  { key: 'status', label: 'Status & Maker-Checker' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const receivableAccounts = computed(() =>
  accounts.value.filter((a) => a.is_postable && a.code.startsWith('12'))
);
const revenueAccounts = computed(() =>
  accounts.value.filter((a) => a.is_postable && a.account_type === 'revenue')
);

function asBt(row: Record<string, unknown>): BillingTypeRecord {
  return row as unknown as BillingTypeRecord;
}

function asTariff(row: Record<string, unknown>): TariffVersionRecord {
  return row as unknown as TariffVersionRecord;
}

function tariffTone(status: string): 'good' | 'warn' | 'bad' | 'info' | 'neutral' {
  switch (status) {
    case 'active':
      return 'good';
    case 'approved':
      return 'info';
    case 'pending_approval':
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
    const [btList, trList, accList] = await Promise.all([
      fetchBillingTypes(),
      fetchTariffs(),
      accounts.value.length > 0 ? Promise.resolve(accounts.value) : fetchAccounts({ is_postable: true }),
    ]);
    billingTypes.value = btList;
    tariffs.value = trList;
    accounts.value = accList;
    if (!btForm.receivable_account_id && receivableAccounts.value.length > 0) {
      btForm.receivable_account_id = receivableAccounts.value[0].id;
    }
    if (!btForm.target_account_id && revenueAccounts.value.length > 0) {
      btForm.target_account_id = revenueAccounts.value[0].id;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function submitBillingType() {
  btError.value = null;
  if (!btForm.code.trim() || !btForm.name.trim() || !btForm.target_account_id || !btForm.receivable_account_id) {
    btError.value = 'Lengkapi kode, nama, akun piutang (12xx), dan akun pendapatan.';
    return;
  }
  btSubmitting.value = true;
  try {
    const res = await createBillingType({
      code: btForm.code.trim(),
      name: btForm.name.trim(),
      category: btForm.category,
      billing_cycle: btForm.billing_cycle,
      target_account_id: btForm.target_account_id,
      receivable_account_id: btForm.receivable_account_id,
      description: btForm.description.trim() || null,
    });
    notify.push(res.message, 'good');
    btModalOpen.value = false;
    btForm.code = '';
    btForm.name = '';
    btForm.description = '';
    await loadData();
  } catch (err) {
    btError.value = extractApiError(err).message;
  } finally {
    btSubmitting.value = false;
  }
}

async function handleToggleActive(bt: BillingTypeRecord) {
  busyId.value = bt.id;
  try {
    const res = await toggleBillingTypeActive(bt.id);
    notify.push(res.message, 'good');
    await loadData();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

async function submitTariff() {
  tariffError.value = null;
  if (!tariffForm.billing_type_id || !tariffForm.effective_from) {
    tariffError.value = 'Pilih jenis tagihan dan tanggal berlaku.';
    return;
  }
  tariffSubmitting.value = true;
  try {
    const res = await createTariff({
      billing_type_id: tariffForm.billing_type_id,
      school_level: tariffForm.school_level || null,
      amount: tariffForm.amount,
      effective_from: tariffForm.effective_from,
      effective_to: tariffForm.effective_to || null,
      sk_reference: tariffForm.sk_reference.trim() || null,
      description: tariffForm.description.trim() || null,
    });
    notify.push(res.message, 'good');
    tariffModalOpen.value = false;
    await loadData();
  } catch (err) {
    tariffError.value = extractApiError(err).message;
  } finally {
    tariffSubmitting.value = false;
  }
}

async function runTariffAction(
  tariff: TariffVersionRecord,
  action: 'submit' | 'approve' | 'activate' | 'expire' | 'cancel'
) {
  busyId.value = tariff.id;
  try {
    const body = action === 'cancel' ? { reason: 'Dibatalkan oleh reviewer tarif' } : undefined;
    const res = await transitionTariff(tariff.id, action, body);
    notify.push(res.message, 'good');
    await loadData();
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
  <div class="space-y-5">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Master Jenis Tagihan (Billing Types)</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Definisi jenis tagihan rutin dan insidentil madrasah beserta pemetaan akun piutang 12xx dan pendapatan.
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <AppButton v-if="canCreate" variant="primary" size="sm" @click="btModalOpen = true">
            <Plus :size="15" />
            Tambah Jenis Tagihan
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="btColumns"
        :rows="billingTypes as unknown as Record<string, unknown>[]"
        label="Daftar jenis tagihan piutang madrasah"
        empty-text="Belum ada jenis tagihan terdaftar."
      >
        <template #cell-code="{ row }">
          <div>
            <p class="font-mono-num text-xs font-semibold text-[var(--ink)]">{{ asBt(row).code }}</p>
            <p class="text-xs text-[var(--ink-2)]">{{ asBt(row).name }}</p>
          </div>
        </template>
        <template #cell-category="{ row }">
          <span class="text-xs text-[var(--ink-2)]">
            {{ asBt(row).category }} ({{ asBt(row).billing_cycle }})
          </span>
        </template>
        <template #cell-accounts="{ row }">
          <div class="text-xs space-y-0.5">
            <p>Piutang: {{ asBt(row).receivable_account?.code ?? asBt(row).receivable_account_id }}</p>
            <p class="text-[var(--muted)]">
              Pendapatan: {{ asBt(row).target_account?.code ?? asBt(row).target_account_id }}
            </p>
          </div>
        </template>
        <template #cell-is_active="{ row }">
          <StatusPill :tone="asBt(row).is_active ? 'good' : 'neutral'">
            {{ asBt(row).is_active ? 'Aktif' : 'Nonaktif' }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <AppButton
            v-if="canCreate"
            variant="ghost"
            size="sm"
            :loading="busyId === asBt(row).id"
            @click="handleToggleActive(asBt(row))"
          >
            {{ asBt(row).is_active ? 'Nonaktifkan' : 'Aktifkan' }}
          </AppButton>
        </template>
      </DataTable>
    </AppCard>

    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Versi Tarif Berlaku (Tariff Rules)</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Tarif per jenjang madrasah dengan persetujuan Maker-Checker sebelum diaktifkan untuk penagihan.
          </p>
        </div>
        <AppButton v-if="canCreate" variant="primary" size="sm" @click="tariffModalOpen = true">
          <Plus :size="15" />
          Buat Draf Tarif
        </AppButton>
      </div>

      <DataTable
        :columns="tariffColumns"
        :rows="tariffs as unknown as Record<string, unknown>[]"
        label="Daftar versi tarif tagihan"
        empty-text="Belum ada versi tarif terdaftar."
      >
        <template #cell-billing_type="{ row }">
          <div>
            <p class="text-xs font-semibold text-[var(--ink)]">
              {{ asTariff(row).billing_type?.name ?? `Billing #${asTariff(row).billing_type_id}` }}
            </p>
            <p class="text-xs text-[var(--muted)]">
              Jenjang: {{ asTariff(row).school_level ?? 'Semua' }} (Versi {{ asTariff(row).version }})
            </p>
          </div>
        </template>
        <template #cell-amount="{ row }">
          <span class="font-mono-num font-semibold">{{ formatRupiah(asTariff(row).amount) }}</span>
        </template>
        <template #cell-effective_from="{ row }">
          <span class="text-xs whitespace-nowrap">
            {{ formatDateId(asTariff(row).effective_from) }}
            <span v-if="asTariff(row).effective_to">
              s.d. {{ formatDateId(asTariff(row).effective_to) }}
            </span>
          </span>
        </template>
        <template #cell-status="{ row }">
          <div class="space-y-1">
            <StatusPill :tone="tariffTone(asTariff(row).status)">
              {{ asTariff(row).status }}
            </StatusPill>
            <p
              v-if="
                asTariff(row).status === 'pending_approval' &&
                canApprove &&
                !canApproveRecord('journal.approve', asTariff(row).created_by).allowed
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
              v-if="canCreate && asTariff(row).status === 'draft'"
              variant="secondary"
              size="sm"
              :loading="busyId === asTariff(row).id"
              @click="runTariffAction(asTariff(row), 'submit')"
            >
              <Send :size="14" />
              Ajukan
            </AppButton>

            <AppButton
              v-if="canApprove && asTariff(row).status === 'pending_approval'"
              variant="primary"
              size="sm"
              :disabled="!canApproveRecord('journal.approve', asTariff(row).created_by).allowed"
              :loading="busyId === asTariff(row).id"
              @click="runTariffAction(asTariff(row), 'approve')"
            >
              <CheckCircle2 :size="14" />
              Setujui
            </AppButton>

            <AppButton
              v-if="(canApprove || canCreate) && asTariff(row).status === 'approved'"
              variant="gold"
              size="sm"
              :loading="busyId === asTariff(row).id"
              @click="runTariffAction(asTariff(row), 'activate')"
            >
              <Play :size="14" />
              Aktifkan
            </AppButton>

            <AppButton
              v-if="canCreate && (asTariff(row).status === 'draft' || asTariff(row).status === 'pending_approval')"
              variant="ghost"
              size="sm"
              @click="runTariffAction(asTariff(row), 'cancel')"
            >
              <XCircle :size="14" />
              Batalkan
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppModal :open="btModalOpen" title="Tambah Jenis Tagihan" @close="btModalOpen = false">
      <div class="space-y-3.5">
        <div
          v-if="btError"
          role="alert"
          class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]"
        >
          {{ btError }}
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Kode Jenis Tagihan" required>
            <input :id="id" v-model="btForm.code" type="text" class="maarif-input" placeholder="IURAN-MI" />
          </AppField>
          <AppField v-slot="{ id }" label="Nama Jenis Tagihan" required>
            <input :id="id" v-model="btForm.name" type="text" class="maarif-input" placeholder="Iuran Bulanan MI" />
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Kategori" required>
            <select :id="id" v-model="btForm.category" class="maarif-input">
              <option value="routine">Rutin (routine)</option>
              <option value="tuition">SPP / Pendidikan (tuition)</option>
              <option value="mandatory_contribution">Iuran Wajib</option>
              <option value="incidental">Insidentil</option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Siklus Penagihan" required>
            <select :id="id" v-model="btForm.billing_cycle" class="maarif-input">
              <option value="monthly">Bulanan</option>
              <option value="semester">Semester</option>
              <option value="annual">Tahunan</option>
              <option value="one_time">Sekali Bayar</option>
            </select>
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Akun Piutang (12xx)" required>
            <select :id="id" v-model="btForm.receivable_account_id" class="maarif-input">
              <option v-for="acc in receivableAccounts" :key="acc.id" :value="acc.id">
                {{ acc.code }} - {{ acc.name }}
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Akun Pendapatan (4xxx)" required>
            <select :id="id" v-model="btForm.target_account_id" class="maarif-input">
              <option v-for="acc in revenueAccounts" :key="acc.id" :value="acc.id">
                {{ acc.code }} - {{ acc.name }}
              </option>
            </select>
          </AppField>
        </div>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="btSubmitting" @click="submitBillingType">
          Simpan Jenis Tagihan
        </AppButton>
      </template>
    </AppModal>

    <AppModal :open="tariffModalOpen" title="Buat Draf Versi Tarif" @close="tariffModalOpen = false">
      <div class="space-y-3.5">
        <div
          v-if="tariffError"
          role="alert"
          class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]"
        >
          {{ tariffError }}
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Jenis Tagihan" required>
            <select :id="id" v-model="tariffForm.billing_type_id" class="maarif-input">
              <option :value="null">-- Pilih Jenis Tagihan --</option>
              <option v-for="bt in billingTypes" :key="bt.id" :value="bt.id">
                {{ bt.code }} - {{ bt.name }}
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Jenjang Madrasah">
            <select :id="id" v-model="tariffForm.school_level" class="maarif-input">
              <option value="RA">RA</option>
              <option value="MI">MI</option>
              <option value="MTs">MTs</option>
              <option value="MA">MA</option>
              <option value="SMK">SMK</option>
              <option value="ALL">Semua Jenjang</option>
            </select>
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Nominal Tarif (Rp)" required>
            <input
              :id="id"
              v-model="tariffForm.amount"
              type="text"
              inputmode="decimal"
              class="maarif-input font-mono-num text-right"
            />
          </AppField>
          <AppField v-slot="{ id }" label="Nomor SK Referensi">
            <input :id="id" v-model="tariffForm.sk_reference" type="text" class="maarif-input" placeholder="SK-01/PCNU/2026" />
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Berlaku Mulai" required>
            <input :id="id" v-model="tariffForm.effective_from" type="date" class="maarif-input" />
          </AppField>
          <AppField v-slot="{ id }" label="Berlaku Sampai (Opsional)">
            <input :id="id" v-model="tariffForm.effective_to" type="date" class="maarif-input" />
          </AppField>
        </div>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="tariffSubmitting" @click="submitTariff">
          Simpan Draf Tarif
        </AppButton>
      </template>
    </AppModal>
  </div>
</template>
