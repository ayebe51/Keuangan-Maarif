<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  CheckCircle2,
  Eye,
  FileCheck2,
  Plus,
  RefreshCw,
  Send,
  ShieldAlert,
  XCircle,
} from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppDrawer from '@/components/ui/AppDrawer.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import { fetchCounterparties } from '@/services/masterDataApi';
import {
  approveOrRejectWaiver,
  createReceivable,
  fetchBillingTypes,
  fetchReceivableDetail,
  fetchReceivables,
  fetchReceivableWaivers,
  proposeReceivableWaiver,
  transitionReceivable,
} from '@/services/receivablesApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { CounterpartyRecord } from '@/types/accounting';
import type { BillingTypeRecord, ReceivableRecord, ReceivableWaiverRecord } from '@/types/receivables';
import { formatDateId } from '@/utils/date';
import { resolveInvoiceStatusBadge } from '@/utils/invoiceStatus';

const emit = defineEmits<{
  changed: [];
}>();

const { formatRupiah } = useMoney();
const { hasPermission, hasAnyPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const busyId = ref<number | null>(null);
const statusFilter = ref('');
const searchQuery = ref('');
const invoices = ref<ReceivableRecord[]>([]);
const page = ref(1);
const totalPages = ref(1);
const counterparties = ref<CounterpartyRecord[]>([]);
const billingTypes = ref<BillingTypeRecord[]>([]);

const createOpen = ref(false);
const createSubmitting = ref(false);
const createError = ref<string | null>(null);
const form = reactive({
  counterparty_id: null as number | null,
  receivable_type: 'school_fee',
  billing_period: '2026-03',
  issue_date: new Date().toISOString().slice(0, 10),
  due_date: new Date(Date.now() + 14 * 86400000).toISOString().slice(0, 10),
  description: '',
  discount_amount: '0.00',
  items: [
    {
      billing_type_id: null as number | null,
      item_name: 'Iuran Rutin Madrasah',
      quantity: 1,
      unit_price: '250000.00',
    },
  ],
});

const detailOpen = ref(false);
const detailLoading = ref(false);
const detailInvoice = ref<ReceivableRecord | null>(null);
const waivers = ref<ReceivableWaiverRecord[]>([]);
const waiverForm = reactive({
  waiver_amount: '0.00',
  waiver_reason: '',
  legal_basis_document: '',
});
const waiverSubmitting = ref(false);
const waiverError = ref<string | null>(null);

// Mandatory ConfirmDialog for destructive actions (cancel invoice & reject waiver, min 10 trimmed chars)
type DestructiveDialogTarget =
  | { kind: 'cancel-invoice'; invoice: ReceivableRecord }
  | { kind: 'reject-waiver'; waiver: ReceivableWaiverRecord };

const destructiveOpen = ref(false);
const destructiveTarget = ref<DestructiveDialogTarget | null>(null);
const destructiveReason = ref('');
const destructiveError = ref<string | null>(null);
const destructiveSubmitting = ref(false);

const destructiveTrimmedLength = computed(() => destructiveReason.value.trim().length);
const destructiveReasonValid = computed(() => destructiveTrimmedLength.value >= 10);

const destructiveTitle = computed(() => {
  if (!destructiveTarget.value) return 'Konfirmasi Tindakan';
  return destructiveTarget.value.kind === 'cancel-invoice'
    ? 'Konfirmasi Pembatalan Tagihan Piutang'
    : 'Konfirmasi Penolakan Usulan Waiver';
});

const destructiveMessage = computed(() => {
  const t = destructiveTarget.value;
  if (!t) return '';
  if (t.kind === 'cancel-invoice') {
    const school = t.invoice.counterparty?.name ?? `Madrasah #${t.invoice.counterparty_id}`;
    return `Anda akan membatalkan tagihan ${t.invoice.receivable_number} (${school}) senilai ${formatRupiah(t.invoice.original_amount)}. Tagihan yang dibatalkan tidak dapat diterbitkan atau dialokasikan kembali.`;
  }
  return `Anda akan menolak usulan pembebasan piutang ${t.waiver.waiver_number} sebesar ${formatRupiah(t.waiver.waiver_amount)}. Saldo piutang tagihan terkait tidak akan dikurangi dan keputusan ini dicatat dalam audit trail.`;
});

const destructiveConfirmLabel = computed(() =>
  destructiveTarget.value?.kind === 'reject-waiver' ? 'Ya, Tolak Waiver' : 'Ya, Batalkan Tagihan'
);

function openDestructiveDialog(target: DestructiveDialogTarget) {
  destructiveTarget.value = target;
  destructiveReason.value = '';
  destructiveError.value = null;
  destructiveOpen.value = true;
}

function closeDestructiveDialog() {
  destructiveOpen.value = false;
  destructiveTarget.value = null;
  destructiveReason.value = '';
  destructiveError.value = null;
}

async function confirmDestructiveAction() {
  if (!destructiveTarget.value || destructiveSubmitting.value) return;
  const trimmed = destructiveReason.value.trim();
  if (trimmed.length < 10) {
    destructiveError.value = 'Alasan tindakan wajib diisi minimal 10 karakter (tidak termasuk spasi kosong).';
    return;
  }
  destructiveError.value = null;
  destructiveSubmitting.value = true;
  const target = destructiveTarget.value;
  try {
    if (target.kind === 'cancel-invoice') {
      const res = await transitionReceivable(target.invoice.id, 'cancel', { reason: trimmed });
      notify.push(res.message, 'good');
      closeDestructiveDialog();
      await loadInvoices(page.value);
      emit('changed');
    } else {
      const res = await approveOrRejectWaiver(target.waiver.id, 'reject', { rejection_reason: trimmed });
      notify.push(res.message, 'good');
      closeDestructiveDialog();
      if (detailInvoice.value) {
        await openInvoiceDetail(detailInvoice.value);
      }
      await loadInvoices(page.value);
      emit('changed');
    }
  } catch (err) {
    const msg = extractApiError(err).message;
    destructiveError.value = msg;
    notify.push(msg, 'bad');
  } finally {
    destructiveSubmitting.value = false;
  }
}

const canCreate = computed(() => hasPermission('receivable.create'));
const canApproveInvoice = computed(() =>
  hasAnyPermission(['journal.approve', 'journal.post', 'receivable.approve'])
);
const canProposeWaiver = computed(() =>
  hasAnyPermission(['receivable.adjust', 'receivable.create', 'journal.create'])
);
const canApproveWaiver = computed(() =>
  hasAnyPermission(['receivable.approve_waiver', 'journal.approve', 'reconciliation.approve_exception'])
);

const schoolCounterparties = computed(() =>
  counterparties.value.filter((c) => c.role === 'school' || c.is_active)
);

const columns: TableColumn[] = [
  { key: 'receivable_number', label: 'Nomor & Lembaga' },
  { key: 'issue_date', label: 'Tanggal & Jatuh Tempo' },
  { key: 'original_amount', label: 'Tagihan Awal', align: 'right', mono: true },
  { key: 'outstanding_amount', label: 'Sisa Piutang', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asInv(row: Record<string, unknown>): ReceivableRecord {
  return row as unknown as ReceivableRecord;
}

function statusBadge(inv: ReceivableRecord) {
  return resolveInvoiceStatusBadge(inv);
}

async function loadInvoices(targetPage = page.value) {
  loading.value = true;
  try {
    page.value = targetPage;
    const [invRes, cpList, btList] = await Promise.all([
      fetchReceivables({
        page: targetPage,
        status: statusFilter.value || undefined,
        search: searchQuery.value.trim() || undefined,
      }),
      counterparties.value.length > 0 ? Promise.resolve(counterparties.value) : fetchCounterparties(),
      billingTypes.value.length > 0 ? Promise.resolve(billingTypes.value) : fetchBillingTypes(),
    ]);
    invoices.value = invRes.data ?? [];
    totalPages.value = invRes.last_page ?? 1;
    counterparties.value = cpList;
    billingTypes.value = btList;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

function addItemRow() {
  form.items.push({
    billing_type_id: billingTypes.value[0]?.id ?? null,
    item_name: '',
    quantity: 1,
    unit_price: '0.00',
  });
}

function removeItemRow(idx: number) {
  if (form.items.length <= 1) return;
  form.items.splice(idx, 1);
}

async function submitCreateInvoice() {
  createError.value = null;
  if (!form.counterparty_id || form.items.some((it) => !it.billing_type_id || !it.item_name.trim())) {
    createError.value = 'Pilih lembaga/madrasah dan lengkapi minimal 1 item tagihan.';
    return;
  }
  createSubmitting.value = true;
  try {
    const res = await createReceivable({
      counterparty_id: form.counterparty_id,
      receivable_type: form.receivable_type,
      billing_period: form.billing_period || null,
      issue_date: form.issue_date,
      due_date: form.due_date,
      description: form.description.trim() || null,
      discount_amount: form.discount_amount || '0.00',
      items: form.items.map((it) => ({
        billing_type_id: Number(it.billing_type_id),
        item_name: it.item_name.trim(),
        quantity: Math.max(1, Number(it.quantity) || 1),
        unit_price: it.unit_price,
      })),
    });
    notify.push(res.message, 'good');
    createOpen.value = false;
    await loadInvoices(1);
    emit('changed');
  } catch (err) {
    createError.value = extractApiError(err).message;
  } finally {
    createSubmitting.value = false;
  }
}

async function runInvoiceAction(
  inv: ReceivableRecord,
  action: 'submit' | 'approve' | 'issue' | 'cancel'
) {
  if (action === 'cancel') {
    openDestructiveDialog({ kind: 'cancel-invoice', invoice: inv });
    return;
  }
  busyId.value = inv.id;
  try {
    const res = await transitionReceivable(inv.id, action);
    notify.push(res.message, 'good');
    await loadInvoices(page.value);
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
  }
}

async function openInvoiceDetail(inv: ReceivableRecord) {
  detailOpen.value = true;
  detailLoading.value = true;
  detailInvoice.value = inv;
  waiverError.value = null;
  try {
    const [full, wvList] = await Promise.all([
      fetchReceivableDetail(inv.id),
      fetchReceivableWaivers(inv.id),
    ]);
    detailInvoice.value = full;
    waivers.value = wvList;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    detailLoading.value = false;
  }
}

async function submitWaiverProposal() {
  if (!detailInvoice.value) return;
  waiverError.value = null;
  if (waiverForm.waiver_reason.trim().length < 5 || waiverForm.legal_basis_document.trim().length < 3) {
    waiverError.value = 'Alasan pembebasan (min 5 karakter) dan dasar hukum SK wajib diisi.';
    return;
  }
  waiverSubmitting.value = true;
  try {
    const res = await proposeReceivableWaiver(detailInvoice.value.id, {
      waiver_amount: waiverForm.waiver_amount,
      waiver_reason: waiverForm.waiver_reason.trim(),
      legal_basis_document: waiverForm.legal_basis_document.trim(),
    });
    notify.push(res.message, 'good');
    waiverForm.waiver_reason = '';
    waiverForm.legal_basis_document = '';
    waivers.value = await fetchReceivableWaivers(detailInvoice.value.id);
    emit('changed');
  } catch (err) {
    waiverError.value = extractApiError(err).message;
  } finally {
    waiverSubmitting.value = false;
  }
}

async function handleWaiverDecision(waiver: ReceivableWaiverRecord, decision: 'approve' | 'reject') {
  if (decision === 'reject') {
    openDestructiveDialog({ kind: 'reject-waiver', waiver });
    return;
  }
  try {
    const res = await approveOrRejectWaiver(waiver.id, decision);
    notify.push(res.message, 'good');
    if (detailInvoice.value) {
      await openInvoiceDetail(detailInvoice.value);
    }
    await loadInvoices(page.value);
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  }
}

onMounted(() => {
  loadInvoices(1);
});
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div class="flex flex-wrap items-center gap-2">
          <input
            v-model="searchQuery"
            type="search"
            aria-label="Cari nomor tagihan atau madrasah"
            class="maarif-input !w-auto min-w-[210px]"
            placeholder="Cari nomor tagihan..."
            @keyup.enter="loadInvoices(1)"
          />
          <select
            v-model="statusFilter"
            aria-label="Filter status tagihan"
            class="maarif-input !w-auto min-w-[160px]"
            @change="loadInvoices(1)"
          >
            <option value="">Semua Status</option>
            <option value="draft">Draft</option>
            <option value="pending_approval">Pending Approval</option>
            <option value="approved">Approved</option>
            <option value="issued">Issued</option>
            <option value="partially_paid">Partially Paid</option>
            <option value="paid">Lunas (Paid)</option>
            <option value="cancelled">Dibatalkan</option>
          </select>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <AppButton v-if="canCreate" variant="primary" size="sm" @click="createOpen = true">
            <Plus :size="15" />
            Buat Draf Tagihan
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadInvoices(page)">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="columns"
        :rows="invoices as unknown as Record<string, unknown>[]"
        label="Daftar tagihan piutang madrasah"
        empty-text="Belum ada tagihan piutang terdaftar."
      >
        <template #cell-receivable_number="{ row }">
          <div class="space-y-0.5">
            <p class="font-mono-num text-xs font-semibold text-[var(--ink)]">
              {{ asInv(row).receivable_number }}
            </p>
            <p class="text-xs text-[var(--ink-2)]">
              {{ asInv(row).counterparty?.name ?? `Madrasah #${asInv(row).counterparty_id}` }}
            </p>
          </div>
        </template>

        <template #cell-issue_date="{ row }">
          <div class="text-xs space-y-0.5 whitespace-nowrap">
            <p>Terbit: {{ formatDateId(asInv(row).issue_date) }}</p>
            <p class="text-[var(--muted)]">Jatuh Tempo: {{ formatDateId(asInv(row).due_date) }}</p>
          </div>
        </template>

        <template #cell-original_amount="{ row }">
          <span class="font-mono-num">{{ formatRupiah(asInv(row).original_amount) }}</span>
        </template>

        <template #cell-outstanding_amount="{ row }">
          <span class="font-mono-num font-semibold text-[var(--ink)]">
            {{ formatRupiah(asInv(row).outstanding_amount) }}
          </span>
        </template>

        <template #cell-status="{ row }">
          <div class="space-y-1">
            <StatusPill :tone="statusBadge(asInv(row)).tone">{{ statusBadge(asInv(row)).label }}</StatusPill>
            <p
              v-if="
                asInv(row).status === 'pending_approval' &&
                canApproveInvoice &&
                !canApproveRecord('journal.approve', asInv(row).created_by).allowed
              "
              class="text-xs text-[var(--warn)] flex items-center gap-1"
            >
              <ShieldAlert :size="13" class="shrink-0" />
              <span>Maker tidak bisa approve sendiri</span>
            </p>
          </div>
        </template>

        <template #cell-actions="{ row }">
          <div class="flex flex-wrap justify-end gap-1.5">
            <AppButton variant="ghost" size="sm" @click="openInvoiceDetail(asInv(row))">
              <Eye :size="14" />
              Detail
            </AppButton>

            <AppButton
              v-if="canCreate && asInv(row).status === 'draft'"
              variant="secondary"
              size="sm"
              :loading="busyId === asInv(row).id"
              @click="runInvoiceAction(asInv(row), 'submit')"
            >
              <Send :size="14" />
              Ajukan
            </AppButton>

            <AppButton
              v-if="canApproveInvoice && asInv(row).status === 'pending_approval'"
              variant="primary"
              size="sm"
              :disabled="!canApproveRecord('journal.approve', asInv(row).created_by).allowed"
              :loading="busyId === asInv(row).id"
              @click="runInvoiceAction(asInv(row), 'approve')"
            >
              <CheckCircle2 :size="14" />
              Setujui
            </AppButton>

            <AppButton
              v-if="(canApproveInvoice || canCreate) && asInv(row).status === 'approved'"
              variant="gold"
              size="sm"
              :loading="busyId === asInv(row).id"
              @click="runInvoiceAction(asInv(row), 'issue')"
            >
              <FileCheck2 :size="14" />
              Terbitkan (GL 1210)
            </AppButton>

            <AppButton
              v-if="canCreate && (asInv(row).status === 'draft' || asInv(row).status === 'pending_approval')"
              variant="ghost"
              size="sm"
              @click="runInvoiceAction(asInv(row), 'cancel')"
            >
              <XCircle :size="14" />
              Batal
            </AppButton>
          </div>
        </template>
      </DataTable>

      <div
        v-if="totalPages > 1"
        class="mt-4 flex items-center justify-between text-xs text-[var(--muted)]"
      >
        <span>Halaman {{ page }} dari {{ totalPages }}</span>
        <div class="flex gap-2">
          <AppButton variant="secondary" size="sm" :disabled="page <= 1" @click="loadInvoices(page - 1)">
            Sebelumnya
          </AppButton>
          <AppButton
            variant="secondary"
            size="sm"
            :disabled="page >= totalPages"
            @click="loadInvoices(page + 1)"
          >
            Berikutnya
          </AppButton>
        </div>
      </div>
    </AppCard>

    <AppModal :open="createOpen" wide title="Buat Draf Tagihan Piutang" @close="createOpen = false">
      <div class="space-y-4">
        <div
          v-if="createError"
          role="alert"
          class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]"
        >
          {{ createError }}
        </div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
          <AppField v-slot="{ id }" label="Lembaga / Madrasah" required>
            <select :id="id" v-model="form.counterparty_id" class="maarif-input">
              <option :value="null">-- Pilih Madrasah --</option>
              <option v-for="cp in schoolCounterparties" :key="cp.id" :value="cp.id">
                {{ cp.name }}
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Tanggal Terbit" required>
            <input :id="id" v-model="form.issue_date" type="date" class="maarif-input" />
          </AppField>
          <AppField v-slot="{ id }" label="Jatuh Tempo" required>
            <input :id="id" v-model="form.due_date" type="date" class="maarif-input" />
          </AppField>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Periode Tagihan (YYYY-MM)">
            <input :id="id" v-model="form.billing_period" type="text" class="maarif-input" placeholder="2026-03" />
          </AppField>
          <AppField v-slot="{ id }" label="Keterangan Umum">
            <input :id="id" v-model="form.description" type="text" class="maarif-input" placeholder="Tagihan iuran madrasah" />
          </AppField>
        </div>

        <div class="space-y-2.5">
          <div class="flex items-center justify-between">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">Item Tagihan</h3>
            <AppButton variant="secondary" size="sm" @click="addItemRow">
              <Plus :size="14" />
              Tambah Item
            </AppButton>
          </div>
          <div
            v-for="(item, idx) in form.items"
            :key="idx"
            class="grid grid-cols-1 md:grid-cols-12 gap-2 rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3"
          >
            <div class="md:col-span-4">
              <select v-model="item.billing_type_id" aria-label="Jenis tagihan" class="maarif-input">
                <option :value="null">-- Jenis Tagihan --</option>
                <option v-for="bt in billingTypes" :key="bt.id" :value="bt.id">{{ bt.name }}</option>
              </select>
            </div>
            <div class="md:col-span-4">
              <input v-model="item.item_name" type="text" aria-label="Nama item" class="maarif-input" placeholder="Nama item" />
            </div>
            <div class="md:col-span-1">
              <input v-model.number="item.quantity" type="number" min="1" aria-label="Qty" class="maarif-input text-right" />
            </div>
            <div class="md:col-span-3 flex gap-1.5">
              <input v-model="item.unit_price" type="text" inputmode="decimal" aria-label="Harga satuan" class="maarif-input font-mono-num text-right" />
              <AppButton v-if="form.items.length > 1" variant="ghost" size="sm" @click="removeItemRow(idx)">
                Hapus
              </AppButton>
            </div>
          </div>
        </div>
      </div>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="createSubmitting" @click="submitCreateInvoice">
          Simpan Draf Tagihan
        </AppButton>
      </template>
    </AppModal>

    <AppDrawer
      :open="detailOpen"
      :title="detailInvoice ? detailInvoice.receivable_number : 'Detail Tagihan'"
      subtitle="Rincian item tagihan, saldo piutang 1210, dan pengajuan waiver (penghapusan)"
      @close="detailOpen = false"
    >
      <div v-if="detailLoading" class="py-8 text-center text-sm text-[var(--muted)]">Memuat detail...</div>
      <div v-else-if="detailInvoice" class="space-y-5 text-sm">
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-4 space-y-2 text-xs">
          <div class="flex justify-between">
            <span class="text-[var(--muted)]">Madrasah</span>
            <span class="font-semibold">{{ detailInvoice.counterparty?.name ?? '-' }}</span>
          </div>
          <div class="flex justify-between">
            <span class="text-[var(--muted)]">Tagihan Awal</span>
            <span class="font-mono-num">{{ formatRupiah(detailInvoice.original_amount) }}</span>
          </div>
          <div class="flex justify-between">
            <span class="text-[var(--muted)]">Sisa Piutang (Outstanding)</span>
            <span class="font-mono-num font-bold text-[var(--ink)]">
              {{ formatRupiah(detailInvoice.outstanding_amount) }}
            </span>
          </div>
        </div>

        <div class="space-y-2">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
            Riwayat Waiver / Penghapusan Piutang
          </h3>
          <div v-if="waivers.length === 0" class="text-xs text-[var(--muted)]">
            Belum ada usulan waiver untuk tagihan ini.
          </div>
          <div
            v-for="wv in waivers"
            :key="wv.id"
            class="rounded-xl border border-[var(--line)] p-3 space-y-2 text-xs"
          >
            <div class="flex items-center justify-between">
              <span class="font-mono-num font-semibold">{{ wv.waiver_number }}</span>
              <StatusPill :tone="wv.status === 'approved' ? 'good' : wv.status === 'rejected' ? 'bad' : 'warn'">
                {{ wv.status }}
              </StatusPill>
            </div>
            <p class="font-mono-num font-semibold">{{ formatRupiah(wv.waiver_amount) }}</p>
            <p class="text-[var(--ink-2)]">{{ wv.waiver_reason }} (Dasar: {{ wv.legal_basis_document }})</p>
            <div v-if="wv.status === 'pending' && canApproveWaiver" class="flex gap-2">
              <AppButton
                variant="primary"
                size="sm"
                :disabled="!canApproveRecord('journal.approve', wv.proposed_by).allowed"
                @click="handleWaiverDecision(wv, 'approve')"
              >
                Setujui Waiver
              </AppButton>
              <AppButton variant="danger" size="sm" @click="handleWaiverDecision(wv, 'reject')">
                Tolak Waiver
              </AppButton>
            </div>
          </div>
        </div>

        <div
          v-if="canProposeWaiver && (detailInvoice.status === 'issued' || detailInvoice.status === 'partially_paid')"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-4 space-y-3"
        >
          <h3 class="text-xs font-semibold uppercase text-[var(--ink)]">Ajukan Waiver (Maker)</h3>
          <div v-if="waiverError" role="alert" class="text-xs text-[var(--bad)]">{{ waiverError }}</div>
          <AppField v-slot="{ id }" label="Nominal Pembebasan (Rp)" required>
            <input :id="id" v-model="waiverForm.waiver_amount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
          </AppField>
          <AppField v-slot="{ id }" label="Dasar Hukum / Nomor SK" required>
            <input :id="id" v-model="waiverForm.legal_basis_document" type="text" class="maarif-input" placeholder="SK-PCNU/WAIVER/2026" />
          </AppField>
          <AppField v-slot="{ id }" label="Alasan Pembebasan" required>
            <textarea :id="id" v-model="waiverForm.waiver_reason" rows="2" class="maarif-input" placeholder="Keringanan resmi madrasah terdampak bencana..." />
          </AppField>
          <AppButton variant="primary" size="sm" :loading="waiverSubmitting" @click="submitWaiverProposal">
            Ajukan Usulan Waiver
          </AppButton>
        </div>
      </div>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close()">Tutup</AppButton>
      </template>
    </AppDrawer>

    <ConfirmDialog
      :open="destructiveOpen"
      :title="destructiveTitle"
      :message="destructiveMessage"
      :confirm-label="destructiveConfirmLabel"
      variant="danger"
      :loading="destructiveSubmitting"
      :confirm-disabled="!destructiveReasonValid"
      @update:open="(v) => { if (!v) closeDestructiveDialog(); }"
      @cancel="closeDestructiveDialog"
      @confirm="confirmDestructiveAction"
    >
      <div class="mt-3 space-y-2">
        <div
          v-if="destructiveError"
          role="alert"
          class="rounded-xl bg-[var(--bad-soft)] p-2.5 text-xs text-[var(--bad)]"
        >
          {{ destructiveError }}
        </div>
        <AppField v-slot="{ id }" label="Alasan Tindakan (wajib minimal 10 karakter)" required>
          <textarea
            :id="id"
            v-model="destructiveReason"
            rows="3"
            class="maarif-input"
            placeholder="Jelaskan alasan pembatalan/penolakan secara jelas untuk jejak audit..."
          />
        </AppField>
        <p class="text-[11px] text-[var(--muted)]">
          Jumlah karakter terisi (setelah trim):
          <span :class="destructiveReasonValid ? 'font-semibold text-[var(--good)]' : 'font-semibold text-[var(--warn)]'">
            {{ destructiveTrimmedLength }}/10
          </span>
        </p>
      </div>
    </ConfirmDialog>
  </div>
</template>
