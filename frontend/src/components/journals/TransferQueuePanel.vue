<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { Link2, RefreshCw, Sparkles, Unlink2 } from 'lucide-vue-next';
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
  detectTransferPairs,
  fetchTransferReviewQueue,
  pairTransferTransaction,
  unpairTransferTransaction,
} from '@/services/journalsApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { BusinessTransactionRecord, DetectTransferPairsResult } from '@/types/journals';
import { formatDateId } from '@/utils/date';

const emit = defineEmits<{
  updated: [];
}>();

const { formatRupiah, parseMoneyToCents } = useMoney();
const { hasAnyPermission } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const detecting = ref(false);
const items = ref<BusinessTransactionRecord[]>([]);
const page = ref(1);
const totalPages = ref(1);
const detectStats = ref<DetectTransferPairsResult | null>(null);

const pairModalOpen = ref(false);
const pairSource = ref<BusinessTransactionRecord | null>(null);
const selectedTargetId = ref<number | null>(null);
const pairSubmitting = ref(false);
const pairError = ref<string | null>(null);

const unpairConfirmOpen = ref(false);
const unpairTarget = ref<BusinessTransactionRecord | null>(null);
const unpairSubmitting = ref(false);

const canManageTransfer = computed(() => hasAnyPermission(['journal.review', 'journal.approve']));

const columns: TableColumn[] = [
  { key: 'transaction_date', label: 'Tanggal' },
  { key: 'transaction_number', label: 'Transaksi & Rekening' },
  { key: 'direction', label: 'Arah' },
  { key: 'amount', label: 'Nominal', align: 'right', mono: true },
  { key: 'transfer_pairing_status', label: 'Status Pairing' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asTx(row: Record<string, unknown>): BusinessTransactionRecord {
  return row as unknown as BusinessTransactionRecord;
}

function getPairingTone(status: string | null): 'good' | 'warn' | 'bad' | 'neutral' {
  switch (status) {
    case 'PAIRED':
      return 'good';
    case 'PAIRING_AMBIGUOUS':
      return 'bad';
    case 'PENDING_PAIRING':
      return 'warn';
    default:
      return 'neutral';
  }
}

const candidatePairs = computed(() => {
  const source = pairSource.value;
  if (!source) return [];
  const sourceCents = parseMoneyToCents(source.amount);
  return items.value.filter(
    (candidate) =>
      candidate.id !== source.id &&
      candidate.direction !== source.direction &&
      candidate.transfer_pairing_status !== 'PAIRED' &&
      parseMoneyToCents(candidate.amount) === sourceCents
  );
});

async function loadQueue(targetPage = page.value) {
  loading.value = true;
  try {
    page.value = targetPage;
    const res = await fetchTransferReviewQueue({ page: targetPage, per_page: 25 });
    items.value = res.data ?? [];
    totalPages.value = res.last_page ?? 1;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function handleDetectPairs() {
  detecting.value = true;
  try {
    const res = await detectTransferPairs();
    detectStats.value = res.data;
    notify.push(res.message, 'good');
    await loadQueue(1);
    emit('updated');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    detecting.value = false;
  }
}

function openPairModal(tx: BusinessTransactionRecord) {
  pairSource.value = tx;
  selectedTargetId.value = null;
  pairError.value = null;
  pairModalOpen.value = true;
}

async function submitPair() {
  if (!pairSource.value || !selectedTargetId.value) {
    pairError.value = 'Pilih transaksi pasangan lawan arah terlebih dahulu.';
    return;
  }
  pairSubmitting.value = true;
  pairError.value = null;
  try {
    const res = await pairTransferTransaction(pairSource.value.id, selectedTargetId.value);
    notify.push(res.message, 'good');
    pairModalOpen.value = false;
    await loadQueue(page.value);
    emit('updated');
  } catch (err) {
    pairError.value = extractApiError(err).message;
  } finally {
    pairSubmitting.value = false;
  }
}

function askUnpair(tx: BusinessTransactionRecord) {
  unpairTarget.value = tx;
  unpairConfirmOpen.value = true;
}

async function confirmUnpair() {
  if (!unpairTarget.value) return;
  unpairSubmitting.value = true;
  try {
    const res = await unpairTransferTransaction(unpairTarget.value.id);
    notify.push(res.message, 'good');
    unpairConfirmOpen.value = false;
    await loadQueue(page.value);
    emit('updated');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    unpairSubmitting.value = false;
  }
}

onMounted(() => {
  loadQueue(1);
});
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">
            Antrean Pairing Transfer Antar Rekening (2:1)
          </h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Deteksi dan pasangkan mutasi keluar (OUT) dan mutasi masuk (IN) antar rekening internal sebelum disetujui menjadi jurnal majemuk.
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <AppButton
            v-if="canManageTransfer"
            variant="primary"
            size="sm"
            :loading="detecting"
            @click="handleDetectPairs"
          >
            <Sparkles :size="15" />
            Deteksi Pasangan Otomatis
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadQueue(page)">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <div
        v-if="detectStats"
        role="status"
        aria-live="polite"
        class="mb-4 rounded-xl border border-[var(--accent)]/25 bg-[var(--accent-soft)] p-3.5 text-xs flex flex-wrap items-center justify-between gap-2"
      >
        <span class="font-semibold text-[var(--ink)]">Ringkasan Deteksi Pasangan Transfer</span>
        <div class="flex flex-wrap items-center gap-3 font-mono-num">
          <span>Diperiksa: {{ detectStats.total_checked }}</span>
          <span class="text-[var(--good)] font-semibold">
            Terpasang: {{ detectStats.paired_count }}
          </span>
          <span class="text-[var(--bad)]">Ambigu: {{ detectStats.ambiguous_count }}</span>
          <span class="text-[var(--warn)]">Menunggu: {{ detectStats.pending_count }}</span>
        </div>
      </div>

      <DataTable
        :columns="columns"
        :rows="items as unknown as Record<string, unknown>[]"
        label="Antrean review pairing transfer internal"
        :empty-text="
          loading
            ? 'Memuat antrean transfer...'
            : 'Tidak ada transfer internal yang menunggu review pairing.'
        "
      >
        <template #cell-transaction_date="{ row }">
          <span class="whitespace-nowrap">{{ formatDateId(asTx(row).transaction_date) }}</span>
        </template>

        <template #cell-transaction_number="{ row }">
          <div class="space-y-1">
            <p class="font-mono-num text-xs font-semibold text-[var(--ink)]">
              {{ asTx(row).transaction_number }}
            </p>
            <p class="text-xs text-[var(--ink-2)]">
              {{
                asTx(row).bank_transaction?.bank_account?.account_name ??
                asTx(row).bank_transaction?.bank_account?.bank_name ??
                'Rekening Bank'
              }}
            </p>
            <p class="text-xs text-[var(--muted)]">{{ asTx(row).description }}</p>
          </div>
        </template>

        <template #cell-direction="{ row }">
          <StatusPill plain :tone="asTx(row).direction === 'IN' ? 'good' : 'info'">
            {{ asTx(row).direction === 'IN' ? 'Masuk (IN)' : 'Keluar (OUT)' }}
          </StatusPill>
        </template>

        <template #cell-amount="{ row }">
          <span class="font-mono-num font-semibold">{{ formatRupiah(asTx(row).amount) }}</span>
        </template>

        <template #cell-transfer_pairing_status="{ row }">
          <div class="space-y-1">
            <StatusPill :tone="getPairingTone(asTx(row).transfer_pairing_status)">
              {{ asTx(row).transfer_pairing_status ?? 'PENDING_PAIRING' }}
            </StatusPill>
            <p v-if="asTx(row).paired_transaction" class="text-xs text-[var(--muted)]">
              Pasangan: {{ asTx(row).paired_transaction?.transaction_number }}
            </p>
          </div>
        </template>

        <template #cell-actions="{ row }">
          <div class="flex items-center justify-end gap-1.5">
            <AppButton
              v-if="canManageTransfer && asTx(row).transfer_pairing_status !== 'PAIRED'"
              variant="secondary"
              size="sm"
              @click="openPairModal(asTx(row))"
            >
              <Link2 :size="14" />
              Pasangkan
            </AppButton>
            <AppButton
              v-if="canManageTransfer && asTx(row).transfer_pairing_status === 'PAIRED'"
              variant="ghost"
              size="sm"
              @click="askUnpair(asTx(row))"
            >
              <Unlink2 :size="14" />
              Unpair
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppModal
      :open="pairModalOpen"
      title="Pasangkan Transfer Antar Rekening"
      :subtitle="
        pairSource
          ? `Pilih mutasi lawan untuk ${pairSource.transaction_number} (${formatRupiah(pairSource.amount)})`
          : undefined
      "
      @close="pairModalOpen = false"
    >
      <div class="space-y-4">
        <AppField
          v-slot="{ id, describedBy, invalid }"
          label="Kandidat Pasangan Lawan Arah"
          required
          :error="pairError ?? undefined"
          hint="Menampilkan transaksi antrean dengan arah berlawanan dan nominal persis sama."
        >
          <select
            :id="id"
            v-model="selectedTargetId"
            class="maarif-input"
            :aria-invalid="invalid"
            :aria-describedby="describedBy"
          >
            <option :value="null">-- Pilih Transaksi Pasangan --</option>
            <option v-for="cand in candidatePairs" :key="cand.id" :value="cand.id">
              {{ cand.transaction_number }} ({{ cand.direction }}) - {{ formatDateId(cand.transaction_date) }} - {{ cand.bank_transaction?.bank_account?.account_name ?? cand.description }}
            </option>
          </select>
        </AppField>

        <p
          v-if="candidatePairs.length === 0"
          class="rounded-xl bg-[var(--warn-soft)] p-3 text-xs text-[var(--warn)]"
        >
          Belum ditemukan kandidat transaksi berlawanan arah dengan nominal persis sama pada halaman antrean saat ini.
        </p>
      </div>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton
          variant="primary"
          :loading="pairSubmitting"
          :disabled="candidatePairs.length === 0"
          @click="submitPair"
        >
          Simpan Pasangan
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      :open="unpairConfirmOpen"
      title="Batalkan Pasangan Transfer?"
      :message="
        unpairTarget
          ? `Transaksi ${unpairTarget.transaction_number} dan pasangannya akan dikembalikan ke status PENDING_PAIRING.`
          : ''
      "
      confirm-label="Ya, Batalkan Pasangan"
      variant="danger"
      :loading="unpairSubmitting"
      @close="unpairConfirmOpen = false"
      @confirm="confirmUnpair"
    />
  </div>
</template>
