<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { CheckSquare, RefreshCw } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import { fetchUnappliedCashQueue, resolveUnappliedCash } from '@/services/journalsApi';
import { fetchAccounts, fetchCounterparties } from '@/services/masterDataApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { AccountRecord, CounterpartyRecord } from '@/types/accounting';
import type { BusinessTransactionRecord } from '@/types/journals';
import { formatDateId } from '@/utils/date';

const emit = defineEmits<{
  resolved: [];
}>();

const { formatRupiah } = useMoney();
const { hasAnyPermission } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const items = ref<BusinessTransactionRecord[]>([]);
const accounts = ref<AccountRecord[]>([]);
const counterparties = ref<CounterpartyRecord[]>([]);
const page = ref(1);
const totalPages = ref(1);

const resolveOpen = ref(false);
const resolveTarget = ref<BusinessTransactionRecord | null>(null);
const selectedType = ref('DIRECT_INCOME');
const selectedAccountId = ref<number | null>(null);
const selectedCounterpartyId = ref<number | null>(null);
const notes = ref('');
const formError = ref<string | null>(null);
const submitting = ref(false);

const canResolve = computed(() => hasAnyPermission(['journal.review', 'journal.approve']));

const columns: TableColumn[] = [
  { key: 'transaction_date', label: 'Tanggal' },
  { key: 'transaction_number', label: 'Nomor & Uraian Mutasi' },
  { key: 'bank', label: 'Rekening & Pihak Terkait' },
  { key: 'amount', label: 'Nominal Titipan', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const resolutionTypes = [
  { value: 'DIRECT_INCOME', label: 'Pendapatan Langsung' },
  { value: 'RECEIVABLE_PAYMENT', label: 'Pembayaran Piutang Madrasah' },
  { value: 'BANK_INTEREST', label: 'Bunga / Jasa Giro Bank' },
  { value: 'OPERATING_EXPENSE', label: 'Beban Operasional' },
  { value: 'BANK_FEE_TAX', label: 'Biaya Admin & Pajak Bank' },
  { value: 'ALLOCATION_DISBURSEMENT', label: 'Realisasi / Pencairan Dana' },
  { value: 'UNAPPLIED_CASH', label: 'Tetap Titipan (2200)' },
];

const postableAccounts = computed(() => accounts.value.filter((a) => a.is_postable));

function asTx(row: Record<string, unknown>): BusinessTransactionRecord {
  return row as unknown as BusinessTransactionRecord;
}

async function loadData(targetPage = page.value) {
  loading.value = true;
  try {
    page.value = targetPage;
    const [queueRes, accList, cpList] = await Promise.all([
      fetchUnappliedCashQueue({ page: targetPage, per_page: 20 }),
      accounts.value.length > 0 ? Promise.resolve(accounts.value) : fetchAccounts({ is_postable: true }),
      counterparties.value.length > 0 ? Promise.resolve(counterparties.value) : fetchCounterparties(),
    ]);
    items.value = queueRes.data ?? [];
    totalPages.value = queueRes.last_page ?? 1;
    accounts.value = accList;
    counterparties.value = cpList;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

function openResolveModal(tx: BusinessTransactionRecord) {
  resolveTarget.value = tx;
  selectedType.value = 'DIRECT_INCOME';
  selectedAccountId.value = tx.target_account_id ?? null;
  selectedCounterpartyId.value = tx.counterparty_id ?? null;
  notes.value = tx.notes ?? '';
  formError.value = null;
  resolveOpen.value = true;
}

async function submitResolve() {
  if (!resolveTarget.value) return;
  if (!selectedAccountId.value) {
    formError.value = 'Pilih akun tujuan COA untuk menyelesaikan titipan kas.';
    return;
  }

  submitting.value = true;
  formError.value = null;
  try {
    const res = await resolveUnappliedCash(resolveTarget.value.id, {
      transaction_type: selectedType.value,
      target_account_id: selectedAccountId.value,
      counterparty_id: selectedCounterpartyId.value,
      notes: notes.value.trim() || null,
    });
    notify.push(res.message, 'good');
    resolveOpen.value = false;
    await loadData(page.value);
    emit('resolved');
  } catch (err) {
    formError.value = extractApiError(err).message;
  } finally {
    submitting.value = false;
  }
}

onMounted(() => {
  loadData(1);
});
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">
            Antrean Titipan Kas Belum Teridentifikasi (Akun 2200)
          </h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Dana masuk atau mutasi yang sementara dicatat pada akun Titipan (2200) hingga reviewer mengidentifikasi madrasah atau akun tujuan.
          </p>
        </div>
        <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData(page)">
          <RefreshCw :size="15" />
          Muat Ulang
        </AppButton>
      </div>

      <DataTable
        :columns="columns"
        :rows="items as unknown as Record<string, unknown>[]"
        label="Antrean penyelesaian titipan kas 2200"
        :empty-text="
          loading
            ? 'Memuat antrean titipan kas...'
            : 'Tidak ada saldo titipan kas yang perlu diselesaikan.'
        "
      >
        <template #cell-transaction_date="{ row }">
          <span class="whitespace-nowrap">{{ formatDateId(asTx(row).transaction_date) }}</span>
        </template>

        <template #cell-transaction_number="{ row }">
          <div class="space-y-1">
            <p class="font-mono-num text-xs font-semibold">{{ asTx(row).transaction_number }}</p>
            <p class="text-xs text-[var(--ink-2)]">{{ asTx(row).description }}</p>
          </div>
        </template>

        <template #cell-bank="{ row }">
          <div class="space-y-0.5 text-xs">
            <p class="font-medium text-[var(--ink)]">
              {{
                asTx(row).bank_transaction?.bank_account?.account_name ??
                asTx(row).bank_transaction?.bank_account?.bank_name ??
                'Rekening Bank'
              }}
            </p>
            <p class="text-[var(--muted)]">
              {{ asTx(row).counterparty?.name ?? 'Pihak belum teridentifikasi' }}
            </p>
          </div>
        </template>

        <template #cell-amount="{ row }">
          <span class="font-mono-num font-semibold text-[var(--credit-text)]">
            {{ formatRupiah(asTx(row).amount) }}
          </span>
        </template>

        <template #cell-status="{ row }">
          <StatusPill tone="warn">{{ asTx(row).status }}</StatusPill>
        </template>

        <template #cell-actions="{ row }">
          <div class="flex justify-end">
            <AppButton
              v-if="canResolve"
              variant="primary"
              size="sm"
              @click="openResolveModal(asTx(row))"
            >
              <CheckSquare :size="14" />
              Selesaikan Titipan
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppModal
      :open="resolveOpen"
      title="Selesaikan Titipan Kas (2200)"
      :subtitle="
        resolveTarget
          ? `${resolveTarget.transaction_number} sebesar ${formatRupiah(resolveTarget.amount)}`
          : undefined
      "
      @close="resolveOpen = false"
    >
      <div class="space-y-4">
        <div
          v-if="formError"
          role="alert"
          class="rounded-xl border border-[var(--bad)]/30 bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]"
        >
          {{ formError }}
        </div>

        <AppField v-slot="{ id }" label="Jenis Transaksi Baru" required>
          <select :id="id" v-model="selectedType" class="maarif-input">
            <option v-for="opt in resolutionTypes" :key="opt.value" :value="opt.value">
              {{ opt.label }}
            </option>
          </select>
        </AppField>

        <AppField v-slot="{ id }" label="Akun COA Tujuan" required>
          <select :id="id" v-model="selectedAccountId" class="maarif-input">
            <option :value="null">-- Pilih Akun COA --</option>
            <option v-for="acc in postableAccounts" :key="acc.id" :value="acc.id">
              {{ acc.code }} - {{ acc.name }}
            </option>
          </select>
        </AppField>

        <AppField
          v-slot="{ id }"
          label="Pihak Terkait / Madrasah (Opsional)"
          hint="Wajib diisi jika transaksi merupakan pelunasan piutang madrasah."
        >
          <select :id="id" v-model="selectedCounterpartyId" class="maarif-input">
            <option :value="null">-- Tidak ditentukan --</option>
            <option v-for="cp in counterparties" :key="cp.id" :value="cp.id">
              {{ cp.name }} ({{ cp.role }})
            </option>
          </select>
        </AppField>

        <AppField v-slot="{ id }" label="Catatan Penyelesaian">
          <textarea
            :id="id"
            v-model="notes"
            rows="2"
            class="maarif-input"
            placeholder="Keterangan hasil verifikasi pengirim dana..."
          />
        </AppField>
      </div>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="submitting" @click="submitResolve">
          Simpan Penyelesaian
        </AppButton>
      </template>
    </AppModal>
  </div>
</template>
