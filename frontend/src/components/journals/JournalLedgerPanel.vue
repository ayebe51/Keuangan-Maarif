<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  Bot,
  CheckCircle2,
  Eye,
  Plus,
  RefreshCw,
  RotateCcw,
  ShieldAlert,
} from 'lucide-vue-next';
import ManualJournalModal from '@/components/journals/ManualJournalModal.vue';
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
  fetchJournalEntries,
  fetchJournalEntryDetail,
  postJournalEntry,
  reverseJournalEntry,
} from '@/services/journalsApi';
import { useNotificationStore } from '@/stores/notificationStore';
import { useTenantStore } from '@/stores/tenantStore';
import {
  resolveJournalCreatorId,
  resolveJournalUserName,
  type JournalEntryRecord,
} from '@/types/journals';
import { formatDateId } from '@/utils/date';

const { parseMoneyToCents, centsToDecimalString, formatRupiah } = useMoney();
const { hasPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();
const tenant = useTenantStore();

const loading = ref(false);
const entries = ref<JournalEntryRecord[]>([]);
const page = ref(1);
const totalPages = ref(1);
const totalItems = ref(0);

const statusFilter = ref('');
const typeFilter = ref('');
const periodFilter = ref<string>('');
const busyId = ref<number | null>(null);

const createModalOpen = ref(false);
const detailOpen = ref(false);
const detailLoading = ref(false);
const detailEntry = ref<JournalEntryRecord | null>(null);
const reverseReason = ref('');
const reverseDate = ref('');
const reverseError = ref<string | null>(null);
const reverseSubmitting = ref(false);

const canCreateManual = computed(() => hasPermission('journal.create'));
const canReverse = computed(() => hasPermission('journal.reverse'));

const columns: TableColumn[] = [
  { key: 'entry_date', label: 'Tanggal' },
  { key: 'entry_number', label: 'Nomor & Uraian' },
  { key: 'total_amount', label: 'Nominal', align: 'right', mono: true },
  { key: 'actor', label: 'Maker / Checker' },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asEntry(row: Record<string, unknown>): JournalEntryRecord {
  return row as unknown as JournalEntryRecord;
}

function getEntryDebitTotal(entry: JournalEntryRecord): string {
  let acc = 0n;
  for (const line of entry.lines ?? []) {
    acc += parseMoneyToCents(line.debit);
  }
  return centsToDecimalString(acc);
}

function getDetailCreditTotal(entry: JournalEntryRecord): string {
  let acc = 0n;
  for (const line of entry.lines ?? []) {
    acc += parseMoneyToCents(line.credit);
  }
  return centsToDecimalString(acc);
}

function getPostGuard(entry: JournalEntryRecord): { allowed: boolean; reason: string | null } {
  const canPostPerm = hasPermission('journal.post') || hasPermission('journal.approve');
  if (!canPostPerm) {
    return {
      allowed: false,
      reason: 'Memerlukan izin journal.post atau journal.approve.',
    };
  }
  const creatorId = resolveJournalCreatorId(entry);
  return canApproveRecord('journal.post', creatorId);
}

function getStatusTone(status: string): 'good' | 'warn' | 'bad' | 'neutral' {
  switch (status) {
    case 'posted':
      return 'good';
    case 'reversed':
      return 'neutral';
    default:
      return 'warn';
  }
}

async function loadEntries(targetPage = page.value) {
  loading.value = true;
  try {
    page.value = targetPage;
    const res = await fetchJournalEntries({
      page: targetPage,
      status: statusFilter.value || undefined,
      entry_type: typeFilter.value || undefined,
      fiscal_period_id: periodFilter.value ? Number(periodFilter.value) : undefined,
    });
    entries.value = res.data ?? [];
    totalPages.value = res.last_page ?? 1;
    totalItems.value = res.total ?? 0;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function handlePostEntry(entry: JournalEntryRecord) {
  const guard = getPostGuard(entry);
  if (!guard.allowed) {
    notify.push(guard.reason ?? 'Posting diblokir Maker-Checker.', 'bad');
    return;
  }
  busyId.value = entry.id;
  try {
    const res = await postJournalEntry(entry.id);
    notify.push(res.message, 'good');
    await loadEntries(page.value);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

async function openDetailModal(entry: JournalEntryRecord) {
  detailOpen.value = true;
  detailLoading.value = true;
  detailEntry.value = entry;
  reverseReason.value = '';
  reverseDate.value = '';
  reverseError.value = null;
  try {
    detailEntry.value = await fetchJournalEntryDetail(entry.id);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    detailLoading.value = false;
  }
}

async function submitDetailReverse() {
  if (!detailEntry.value) return;
  const trimmed = reverseReason.value.trim();
  if (trimmed.length < 5) {
    reverseError.value = 'Alasan pembalikan jurnal minimal 5 karakter.';
    return;
  }
  reverseSubmitting.value = true;
  reverseError.value = null;
  try {
    const res = await reverseJournalEntry(detailEntry.value.id, {
      reason: trimmed,
      reversal_date: reverseDate.value || null,
    });
    notify.push(res.message, 'good');
    detailOpen.value = false;
    await loadEntries(page.value);
  } catch (err) {
    reverseError.value = extractApiError(err).message;
  } finally {
    reverseSubmitting.value = false;
  }
}

defineExpose({
  reload: () => loadEntries(1),
});

onMounted(() => {
  loadEntries(1);
});
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
          <select
            v-model="statusFilter"
            aria-label="Filter status jurnal"
            class="maarif-input !w-auto min-w-[140px]"
            @change="loadEntries(1)"
          >
            <option value="">Semua Status</option>
            <option value="draft">Draft</option>
            <option value="posted">Posted</option>
            <option value="reversed">Reversed</option>
          </select>

          <select
            v-model="typeFilter"
            aria-label="Filter tipe jurnal"
            class="maarif-input !w-auto min-w-[155px]"
            @change="loadEntries(1)"
          >
            <option value="">Semua Tipe</option>
            <option value="receipt">Penerimaan</option>
            <option value="payment">Pengeluaran</option>
            <option value="adjustment">Penyesuaian</option>
            <option value="opening_balance">Saldo Awal</option>
            <option value="reversal">Pembalikan</option>
          </select>

          <select
            v-if="tenant.fiscalPeriods.length > 0"
            v-model="periodFilter"
            aria-label="Filter periode akuntansi"
            class="maarif-input !w-auto min-w-[165px]"
            @change="loadEntries(1)"
          >
            <option value="">Semua Periode</option>
            <option v-for="fp in tenant.fiscalPeriods" :key="fp.id" :value="String(fp.id)">
              {{ fp.name }}
            </option>
          </select>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <AppButton
            v-if="canCreateManual"
            variant="primary"
            size="sm"
            @click="createModalOpen = true"
          >
            <Plus :size="15" />
            Buat Draft Manual
          </AppButton>

          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadEntries(page)">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <div class="mt-4">
        <DataTable
          :columns="columns"
          :rows="entries as unknown as Record<string, unknown>[]"
          label="Daftar buku jurnal umum"
          :empty-text="
            loading
              ? 'Memuat daftar jurnal umum...'
              : 'Belum ada entri jurnal yang sesuai filter.'
          "
        >
          <template #cell-entry_date="{ row }">
            <span class="whitespace-nowrap font-medium">
              {{ formatDateId(asEntry(row).entry_date) }}
            </span>
          </template>

          <template #cell-entry_number="{ row }">
            <div class="space-y-1">
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-mono-num text-xs font-semibold text-[var(--ink)]">
                  {{ asEntry(row).entry_number }}
                </span>
                <StatusPill plain tone="neutral">{{ asEntry(row).entry_type }}</StatusPill>
              </div>
              <p class="text-xs text-[var(--ink-2)] max-w-md">{{ asEntry(row).description }}</p>
              <p v-if="asEntry(row).reference" class="text-xs text-[var(--muted)]">
                Ref: {{ asEntry(row).reference }}
              </p>
            </div>
          </template>

          <template #cell-total_amount="{ row }">
            <span class="font-mono-num font-semibold text-[var(--ink)]">
              {{ formatRupiah(getEntryDebitTotal(asEntry(row))) }}
            </span>
          </template>

          <template #cell-actor="{ row }">
            <div class="space-y-1 text-xs">
              <p class="text-[var(--ink-2)]">
                Maker: {{ resolveJournalUserName(asEntry(row), 'creator') ?? 'Sistem' }}
              </p>
              <div v-if="asEntry(row).posted_by_rule_id" class="flex items-center gap-1 text-[var(--accent)] font-medium">
                <Bot :size="13" />
                <span>Auto-Post Rule #{{ asEntry(row).posted_by_rule_id }}</span>
              </div>
              <p v-else-if="resolveJournalUserName(asEntry(row), 'poster')" class="text-[var(--muted)]">
                Checker: {{ resolveJournalUserName(asEntry(row), 'poster') }}
              </p>
              <p
                v-if="asEntry(row).status === 'draft' && !getPostGuard(asEntry(row)).allowed"
                class="text-xs text-[var(--warn)] flex items-center gap-1 max-w-[210px]"
              >
                <ShieldAlert :size="13" class="shrink-0" />
                <span>{{ getPostGuard(asEntry(row)).reason }}</span>
              </p>
            </div>
          </template>

          <template #cell-status="{ row }">
            <StatusPill :tone="getStatusTone(asEntry(row).status)">
              {{ asEntry(row).status }}
            </StatusPill>
          </template>

          <template #cell-actions="{ row }">
            <div class="flex flex-wrap items-center justify-end gap-1.5">
              <AppButton variant="ghost" size="sm" @click="openDetailModal(asEntry(row))">
                <Eye :size="14" />
                Detail
              </AppButton>

              <AppButton
                v-if="asEntry(row).status === 'draft' && (hasPermission('journal.post') || hasPermission('journal.approve'))"
                variant="primary"
                size="sm"
                :loading="busyId === asEntry(row).id"
                :disabled="!getPostGuard(asEntry(row)).allowed"
                :title="getPostGuard(asEntry(row)).reason ?? 'Posting draft ke buku besar'"
                @click="handlePostEntry(asEntry(row))"
              >
                <CheckCircle2 :size="14" />
                Posting
              </AppButton>

              <AppButton
                v-if="asEntry(row).status === 'posted' && canReverse"
                variant="secondary"
                size="sm"
                @click="openDetailModal(asEntry(row))"
              >
                <RotateCcw :size="14" />
                Balik
              </AppButton>
            </div>
          </template>
        </DataTable>
      </div>

      <div
        v-if="totalPages > 1"
        class="mt-4 flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--muted)]"
      >
        <span>Halaman {{ page }} dari {{ totalPages }} ({{ totalItems }} jurnal)</span>
        <div class="flex items-center gap-2">
          <AppButton variant="secondary" size="sm" :disabled="page <= 1" @click="loadEntries(page - 1)">
            Sebelumnya
          </AppButton>
          <AppButton
            variant="secondary"
            size="sm"
            :disabled="page >= totalPages"
            @click="loadEntries(page + 1)"
          >
            Berikutnya
          </AppButton>
        </div>
      </div>
    </AppCard>

    <ManualJournalModal
      :open="createModalOpen"
      @close="createModalOpen = false"
      @created="loadEntries(1)"
    />

    <AppModal
      :open="detailOpen"
      wide
      :title="detailEntry ? `Jurnal ${detailEntry.entry_number}` : 'Detail Jurnal'"
      :subtitle="detailEntry ? `${formatDateId(detailEntry.entry_date)} (${detailEntry.entry_type})` : undefined"
      @close="detailOpen = false"
    >
      <div v-if="detailLoading" class="py-8 text-center text-sm text-[var(--muted)]">
        Memuat detail baris jurnal...
      </div>

      <div v-else-if="detailEntry" class="space-y-4">
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-4 flex flex-wrap items-start justify-between gap-4 text-xs">
          <div class="space-y-1">
            <p class="font-semibold text-sm text-[var(--ink)]">{{ detailEntry.description }}</p>
            <p v-if="detailEntry.reference" class="text-[var(--muted)]">
              Referensi: {{ detailEntry.reference }}
            </p>
            <p class="text-[var(--ink-2)]">
              Maker: {{ resolveJournalUserName(detailEntry, 'creator') ?? 'Sistem' }}
            </p>
            <p v-if="detailEntry.posted_by_rule_id" class="text-[var(--accent)] font-medium">
              Diposting oleh Rule Otomatis #{{ detailEntry.posted_by_rule_id }}
            </p>
            <p v-else-if="resolveJournalUserName(detailEntry, 'poster')" class="text-[var(--ink-2)]">
              Checker: {{ resolveJournalUserName(detailEntry, 'poster') }}
            </p>
          </div>
          <StatusPill :tone="getStatusTone(detailEntry.status)">
            {{ detailEntry.status }}
          </StatusPill>
        </div>

        <div class="maarif-table-wrapper">
          <table class="maarif-table">
            <thead>
              <tr>
                <th scope="col">Akun COA</th>
                <th scope="col">Keterangan</th>
                <th scope="col" class="!text-right">Debit</th>
                <th scope="col" class="!text-right">Kredit</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="line in detailEntry.lines ?? []" :key="line.id">
                <td>
                  <span class="font-mono-num font-semibold">{{ line.account?.code ?? line.account_id }}</span>
                  <span v-if="line.account?.name" class="text-[var(--ink-2)]"> {{ line.account.name }}</span>
                </td>
                <td class="text-xs text-[var(--muted)]">{{ line.description ?? '-' }}</td>
                <td class="text-right font-mono-num text-[var(--debit-text)]">
                  {{ formatRupiah(line.debit) }}
                </td>
                <td class="text-right font-mono-num text-[var(--credit-text)]">
                  {{ formatRupiah(line.credit) }}
                </td>
              </tr>
            </tbody>
            <tfoot>
              <tr class="bg-[var(--card-2)] font-semibold">
                <td colspan="2">Total Baris Jurnal</td>
                <td class="text-right font-mono-num text-[var(--debit-text)]">
                  {{ formatRupiah(getEntryDebitTotal(detailEntry)) }}
                </td>
                <td class="text-right font-mono-num text-[var(--credit-text)]">
                  {{ formatRupiah(getDetailCreditTotal(detailEntry)) }}
                </td>
              </tr>
            </tfoot>
          </table>
        </div>

        <div
          v-if="detailEntry.status === 'posted' && canReverse"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-4 space-y-3"
        >
          <h3 class="text-xs font-semibold uppercase tracking-wide text-[var(--ink)]">
            Balik Jurnal (Reversal)
          </h3>

          <AppField
            v-slot="{ id, describedBy, invalid }"
            label="Alasan Pembalikan"
            required
            :error="reverseError ?? undefined"
            hint="Minimal 5 karakter. Sistem akan menerbitkan entri pembalik otomatis."
          >
            <textarea
              :id="id"
              v-model="reverseReason"
              rows="2"
              class="maarif-input"
              :aria-invalid="invalid"
              :aria-describedby="describedBy"
              placeholder="Contoh: Koreksi pembebanan biaya ke akun yang tepat"
            />
          </AppField>

          <div class="flex flex-wrap items-end justify-between gap-3">
            <AppField v-slot="{ id }" label="Tanggal Reversal (Opsional)">
              <input :id="id" v-model="reverseDate" type="date" class="maarif-input" />
            </AppField>

            <AppButton
              variant="danger"
              :loading="reverseSubmitting"
              @click="submitDetailReverse"
            >
              <RotateCcw :size="15" />
              Proses Reversal Jurnal
            </AppButton>
          </div>
        </div>
      </div>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Tutup</AppButton>
      </template>
    </AppModal>
  </div>
</template>
