<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { CheckCircle2, Plus, ShieldAlert, Split, Trash2 } from 'lucide-vue-next';
import AppDrawer from '@/components/ui/AppDrawer.vue';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { fetchAccounts, fetchCounterparties } from '@/services/masterDataApi';
import {
  approveBankTransactionSplits,
  cancelBankTransactionSplits,
  fetchBankTransactionSplits,
  saveBankTransactionSplits,
} from '@/services/transactionsApi';
import { extractApiError } from '@/services/api';
import { centsToDecimalString, parseMoneyToCents, useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import { formatDateId } from '@/utils/date';
import type { BankTransactionRecord } from '@/types/transactions';

interface SplitLineDraft {
  amount: string;
  target_account_id: string;
  counterparty_id: string;
  classification_type: string;
  description: string;
}

const props = defineProps<{
  open: boolean;
  transaction: BankTransactionRecord | null;
}>();

const emit = defineEmits<{
  'update:open': [value: boolean];
  saved: [];
}>();

const queryClient = useQueryClient();
const tenant = useTenantStore();
const notifications = useNotificationStore();
const { hasAnyPermission, hasPermission, canApproveRecord } = usePermission();
const { formatRupiah } = useMoney();

const canDraftSplit = computed(() => hasAnyPermission(['classification.review', 'classification.override']));
const canApproveSplit = computed(() => hasPermission('journal.approve') && hasPermission('journal.post'));
const canViewCoa = computed(() => hasAnyPermission(['coa.view', 'coa.manage']));
const canViewMaster = computed(() => hasAnyPermission(['master_data.view', 'master_data.manage']));

const drawerOpen = computed({
  get: () => props.open,
  set: (v: boolean) => emit('update:open', v),
});

const lines = ref<SplitLineDraft[]>([]);
const notes = ref('');
const formError = ref<string | null>(null);

const splitsQuery = useQuery({
  queryKey: computed(() => ['bank-tx-splits', props.transaction?.id]),
  queryFn: () => fetchBankTransactionSplits(props.transaction!.id),
  enabled: computed(() => props.open && props.transaction !== null),
});

const accountsQuery = useQuery({
  queryKey: computed(() => ['split-coa-accounts', tenant.activeOrganizationId]),
  queryFn: () => fetchAccounts({ is_postable: true }),
  enabled: computed(() => props.open && canDraftSplit.value && canViewCoa.value),
});

const counterpartiesQuery = useQuery({
  queryKey: computed(() => ['split-counterparties', tenant.activeOrganizationId]),
  queryFn: () => fetchCounterparties({ is_active: true }),
  enabled: computed(() => props.open && canDraftSplit.value && canViewMaster.value),
});

// COA Control Isolation: exclude 1210 (Receivables subledger) & 21xx (Fund subledger)
const allowedAccounts = computed(() =>
  (accountsQuery.data.value ?? []).filter((acc) => acc.code !== '1210' && !acc.code.startsWith('21'))
);

const existingSplits = computed(() => splitsQuery.data.value?.data ?? []);
const isPosted = computed(() => existingSplits.value.some((s) => s.status === 'posted'));
const hasDraft = computed(() => !isPosted.value && existingSplits.value.some((s) => s.status === 'draft'));
const draftMakerId = computed(() => existingSplits.value.find((s) => s.status === 'draft')?.created_by ?? null);
const checkerPassesSod = computed(
  () =>
    canApproveRecord('journal.approve', draftMakerId.value).allowed &&
    canApproveRecord('journal.post', draftMakerId.value).allowed
);

function makeEmptyLines(tx: BankTransactionRecord | null): SplitLineDraft[] {
  const desc = tx?.description ?? '';
  return [
    {
      amount: tx?.amount ?? '0.00',
      target_account_id: '',
      counterparty_id: tx?.counterparty_id ? String(tx.counterparty_id) : '',
      classification_type: tx?.direction === 'IN' ? 'DIRECT_INCOME' : 'OPERATING_EXPENSE',
      description: desc ? `${desc} (Bagian 1)` : 'Bagian 1',
    },
    {
      amount: '0.00',
      target_account_id: '',
      counterparty_id: '',
      classification_type: tx?.direction === 'IN' ? 'DIRECT_INCOME' : 'OPERATING_EXPENSE',
      description: desc ? `${desc} (Bagian 2)` : 'Bagian 2',
    },
  ];
}

watch(
  () => [props.open, props.transaction?.id, splitsQuery.data.value],
  ([isOpen]) => {
    if (!isOpen) return;
    formError.value = null;
    const rows = splitsQuery.data.value?.data ?? [];
    if (rows.length >= 2) {
      lines.value = rows.map((r) => ({
        amount: String(r.amount),
        target_account_id: String(r.target_account_id),
        counterparty_id: r.counterparty_id ? String(r.counterparty_id) : '',
        classification_type: r.classification_type || 'SPLIT_ITEM',
        description: r.description || '',
      }));
    } else if (lines.value.length < 2 || props.transaction) {
      lines.value = makeEmptyLines(props.transaction);
    }
  },
  { immediate: true }
);

const parentAmountCents = computed(() => parseMoneyToCents(props.transaction?.amount ?? '0.00'));
const splitTotalCents = computed(() =>
  lines.value.reduce((acc, row) => acc + parseMoneyToCents(row.amount || '0'), 0n)
);
const varianceCents = computed(() => parentAmountCents.value - splitTotalCents.value);

const isLinesValid = computed(() => {
  if (lines.value.length < 2) return false;
  if (varianceCents.value !== 0n) return false;
  return lines.value.every(
    (l) => parseMoneyToCents(l.amount) > 0n && l.target_account_id.trim() !== ''
  );
});

function addLine() {
  const idx = lines.value.length + 1;
  lines.value.push({
    amount: varianceCents.value > 0n ? centsToDecimalString(varianceCents.value) : '0.00',
    target_account_id: '',
    counterparty_id: '',
    classification_type: props.transaction?.direction === 'IN' ? 'DIRECT_INCOME' : 'OPERATING_EXPENSE',
    description: props.transaction?.description ? `${props.transaction.description} (Bagian ${idx})` : `Bagian ${idx}`,
  });
}

function removeLine(index: number) {
  if (lines.value.length <= 2) return;
  lines.value.splice(index, 1);
}

async function invalidateAfterMutation() {
  await Promise.all([
    queryClient.invalidateQueries({ queryKey: ['bank-tx-splits', props.transaction?.id] }),
    queryClient.invalidateQueries({ queryKey: ['bank-transactions'] }),
    queryClient.invalidateQueries({ queryKey: ['unclassified-transactions'] }),
    queryClient.invalidateQueries({ queryKey: ['dashboard-report'] }),
  ]);
  emit('saved');
}

const saveDraftMutation = useMutation({
  mutationFn: async () => {
    if (!props.transaction) throw new Error('Mutasi bank tidak dipilih.');
    return saveBankTransactionSplits(props.transaction.id, {
      lines: lines.value.map((l) => ({
        amount: l.amount.trim(),
        target_account_id: Number(l.target_account_id),
        counterparty_id: l.counterparty_id ? Number(l.counterparty_id) : null,
        classification_type: l.classification_type || 'SPLIT_ITEM',
        description: l.description.trim() || undefined,
      })),
      notes: notes.value.trim() || undefined,
    });
  },
  onSuccess: async (res) => {
    formError.value = null;
    notifications.push(res.message, 'good');
    await invalidateAfterMutation();
  },
  onError: (err) => {
    formError.value = extractApiError(err).message;
  },
});

const approveMutation = useMutation({
  mutationFn: async () => {
    if (!props.transaction) throw new Error('Mutasi bank tidak dipilih.');
    return approveBankTransactionSplits(props.transaction.id);
  },
  onSuccess: async (res) => {
    formError.value = null;
    notifications.push(`${res.message} (${res.data.journal_entry.entry_number})`, 'good');
    await invalidateAfterMutation();
    drawerOpen.value = false;
  },
  onError: (err) => {
    formError.value = extractApiError(err).message;
  },
});

const cancelMutation = useMutation({
  mutationFn: async () => {
    if (!props.transaction) throw new Error('Mutasi bank tidak dipilih.');
    return cancelBankTransactionSplits(props.transaction.id);
  },
  onSuccess: async (res) => {
    formError.value = null;
    notifications.push(res.message, 'info');
    await invalidateAfterMutation();
    lines.value = makeEmptyLines(props.transaction);
  },
  onError: (err) => {
    formError.value = extractApiError(err).message;
  },
});
</script>

<template>
  <AppDrawer
    v-model:open="drawerOpen"
    title="Pecah Mutasi Bank (Split 1-to-N)"
    :subtitle="transaction ? `Mutasi #${transaction.id} · ${formatDateId(transaction.transaction_date)}` : undefined"
  >
    <div v-if="transaction" class="space-y-4 text-xs">
      <!-- Parent Transaction Summary -->
      <div class="maarif-card-sub p-4 space-y-2">
        <div class="flex items-center justify-between gap-2">
          <span class="font-semibold text-[var(--ink)] flex items-center gap-1.5">
            <Split class="w-4 h-4 text-[var(--accent-text)]" aria-hidden="true" />
            Mutasi Induk ({{ transaction.direction === 'IN' ? 'Kredit Masuk' : 'Debet Keluar' }})
          </span>
          <StatusPill :tone="isPosted ? 'good' : hasDraft ? 'gold' : 'neutral'" plain>
            {{ isPosted ? 'Posted Split' : hasDraft ? 'Draft Split' : 'Belum Split' }}
          </StatusPill>
        </div>
        <div class="font-mono-num text-base font-bold text-[var(--ink)]">
          {{ formatRupiah(transaction.amount) }}
        </div>
        <p class="text-[var(--muted)] leading-snug">{{ transaction.description }}</p>
      </div>

      <div v-if="formError" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-3 font-semibold">
        {{ formError }}
      </div>

      <!-- Read-only Posted View -->
      <div v-if="isPosted" class="space-y-2.5">
        <div class="rounded-xl bg-[var(--good-soft)] text-[var(--good)] p-3 font-semibold flex items-center gap-2">
          <CheckCircle2 class="w-4 h-4 shrink-0" aria-hidden="true" />
          Split telah diposting menjadi Jurnal Komposit (nominal induk tetap utuh).
        </div>
        <div v-for="s in existingSplits" :key="s.id" class="maarif-card-sub p-3 space-y-1">
          <div class="flex items-center justify-between gap-2 font-semibold text-[var(--ink)]">
            <span>#{{ s.split_sequence }} · {{ s.target_account?.code }} - {{ s.target_account?.name }}</span>
            <span class="font-mono-num">{{ formatRupiah(s.amount) }}</span>
          </div>
          <p class="text-[var(--muted)]">{{ s.description }}</p>
        </div>
      </div>

      <!-- Draft / Editable Form -->
      <template v-else>
        <div
          v-if="hasDraft && canApproveSplit && !checkerPassesSod"
          class="rounded-xl bg-[var(--warn-soft)] text-[var(--warn)] p-3 font-semibold flex items-start gap-2"
        >
          <ShieldAlert class="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
          <span>Segregation of Duties (DEC-002): Akun pemeriksa berbeda wajib menyetujui &amp; memposting draft split ini.</span>
        </div>

        <div class="space-y-3">
          <div class="flex items-center justify-between">
            <span class="font-semibold text-[var(--ink)]">Rincian Baris Pecahan (Min. 2 Baris)</span>
            <AppButton
              v-if="canDraftSplit"
              size="sm"
              variant="secondary"
              @click="addLine"
            >
              <Plus class="w-3.5 h-3.5" aria-hidden="true" />
              Tambah Baris
            </AppButton>
          </div>

          <div
            v-for="(line, idx) in lines"
            :key="idx"
            class="maarif-card-sub p-3 space-y-2.5 border border-[var(--line)]"
          >
            <div class="flex items-center justify-between">
              <span class="font-semibold text-[var(--ink-2)]">Baris #{{ idx + 1 }}</span>
              <button
                v-if="lines.length > 2 && canDraftSplit"
                type="button"
                class="text-[var(--bad)] hover:underline inline-flex items-center gap-1"
                @click="removeLine(idx)"
              >
                <Trash2 class="w-3.5 h-3.5" aria-hidden="true" />
                Hapus
              </button>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <div>
                <label class="block text-[11px] font-semibold text-[var(--muted)] mb-1">Nominal (Rp)</label>
                <input
                  v-model="line.amount"
                  type="text"
                  inputmode="decimal"
                  class="maarif-input font-mono-num"
                  placeholder="0.00"
                  :disabled="!canDraftSplit"
                />
              </div>
              <div>
                <label class="block text-[11px] font-semibold text-[var(--muted)] mb-1">Akun COA Tujuan</label>
                <select
                  v-model="line.target_account_id"
                  class="maarif-input"
                  :disabled="!canDraftSplit"
                >
                  <option value="">Pilih Akun COA...</option>
                  <option v-for="acc in allowedAccounts" :key="acc.id" :value="String(acc.id)">
                    {{ acc.code }} - {{ acc.name }}
                  </option>
                </select>
              </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
              <div>
                <label class="block text-[11px] font-semibold text-[var(--muted)] mb-1">Pihak / Madrasah (Opsional)</label>
                <select
                  v-model="line.counterparty_id"
                  class="maarif-input"
                  :disabled="!canDraftSplit"
                >
                  <option value="">Tanpa Pihak Khusus</option>
                  <option v-for="cp in counterpartiesQuery.data.value ?? []" :key="cp.id" :value="String(cp.id)">
                    {{ cp.name }}
                  </option>
                </select>
              </div>
              <div>
                <label class="block text-[11px] font-semibold text-[var(--muted)] mb-1">Uraian Baris</label>
                <input
                  v-model="line.description"
                  type="text"
                  class="maarif-input"
                  placeholder="Keterangan peruntukan..."
                  :disabled="!canDraftSplit"
                />
              </div>
            </div>
          </div>

          <p class="text-[11px] text-[var(--muted)]">
            Catatan isolasi COA: Akun kontrol Piutang (1210) dan Dana Terikat (21xx) eksklusif dikelola melalui modul subledger masing-masing.
          </p>

          <!-- Balance Totals Footer Check -->
          <div class="maarif-card-sub p-3 space-y-1">
            <div class="flex items-center justify-between">
              <span class="text-[var(--muted)]">Total Pecahan</span>
              <span class="font-mono-num font-bold text-[var(--ink)]">{{ formatRupiah(centsToDecimalString(splitTotalCents)) }}</span>
            </div>
            <div class="flex items-center justify-between">
              <span class="text-[var(--muted)]">Selisih terhadap Mutasi Induk</span>
              <span
                :class="[
                  'font-mono-num font-bold',
                  varianceCents === 0n ? 'text-[var(--good)]' : 'text-[var(--bad)]',
                ]"
              >
                {{ formatRupiah(centsToDecimalString(varianceCents)) }}
              </span>
            </div>
          </div>
        </div>
      </template>
    </div>

    <template #footer="{ close }">
      <AppButton variant="ghost" @click="close()">Tutup</AppButton>
      <template v-if="transaction && !isPosted">
        <AppButton
          v-if="hasDraft && canDraftSplit"
          variant="secondary"
          :loading="cancelMutation.isPending.value"
          @click="cancelMutation.mutate()"
        >
          Batalkan Draft
        </AppButton>
        <AppButton
          v-if="canDraftSplit"
          variant="primary"
          :disabled="!isLinesValid"
          :loading="saveDraftMutation.isPending.value"
          @click="saveDraftMutation.mutate()"
        >
          Simpan Draft Split
        </AppButton>
        <AppButton
          v-if="hasDraft && canApproveSplit"
          variant="primary"
          :disabled="!checkerPassesSod"
          :loading="approveMutation.isPending.value"
          @click="approveMutation.mutate()"
        >
          Setujui &amp; Posting
        </AppButton>
      </template>
    </template>
  </AppDrawer>
</template>
