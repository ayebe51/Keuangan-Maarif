<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { Lock, Plus, RefreshCw } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AnimatedMoney from '@/components/ui/AnimatedMoney.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePageMotion } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  closeFund,
  createFund,
  fetchFundGlReconciliation,
  fetchFundPosition,
  fetchFunds,
} from '@/services/fundsApi';
import { fetchAccounts, fetchPrograms } from '@/services/masterDataApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { AccountRecord, ProgramRecord } from '@/types/accounting';
import type { FundGlReconciliationReport, FundPositionRow, FundRecord } from '@/types/funds';

const { parseMoneyToCents, centsToDecimalString, formatRupiah } = useMoney();
const { hasPermission } = usePermission();
const notify = useNotificationStore();

const panelRef = ref<HTMLElement | null>(null);
const loading = ref(false);
const funds = ref<FundRecord[]>([]);
const positionRows = ref<FundPositionRow[]>([]);

usePageMotion(panelRef, [positionRows, funds]);

function pickPosAmount(
  row: FundPositionRow,
  canonical: 'allocated' | 'committed' | 'disbursed' | 'returned',
  legacy: 'allocated_amount' | 'committed_amount' | 'disbursed_amount' | 'returned_amount'
): string {
  return row[canonical] ?? row[legacy] ?? '0.00';
}

const isFundGlBalanced = computed(() => {
  const rec = reconciliation.value;
  if (!rec) return false;
  return rec.is_reconciled === true || rec.summary?.is_balanced === true || rec.reconciliation_status === 'BALANCED';
});

const fundTotals = computed(() => {
  let allocCents = 0n;
  let disbursedCents = 0n;
  let availCents = 0n;
  for (const r of positionRows.value) {
    const a = parseMoneyToCents(pickPosAmount(r, 'allocated', 'allocated_amount'));
    const c = parseMoneyToCents(pickPosAmount(r, 'committed', 'committed_amount'));
    const d = parseMoneyToCents(pickPosAmount(r, 'disbursed', 'disbursed_amount'));
    const ret = parseMoneyToCents(pickPosAmount(r, 'returned', 'returned_amount'));
    allocCents += a;
    disbursedCents += d;
    availCents += a - c - d + ret;
  }
  return {
    allocated: centsToDecimalString(allocCents),
    disbursed: centsToDecimalString(disbursedCents),
    available: centsToDecimalString(availCents),
  };
});

function disbursementRatio(row: FundPositionRow): number {
  const a = parseMoneyToCents(pickPosAmount(row, 'allocated', 'allocated_amount'));
  if (a <= 0n) return 0;
  const d = parseMoneyToCents(pickPosAmount(row, 'disbursed', 'disbursed_amount'));
  if (d <= 0n) return 0;
  return Math.max(0.05, Math.min(1, Number((d * 100n) / a) / 100));
}
const reconciliation = ref<FundGlReconciliationReport | null>(null);
const accounts = ref<AccountRecord[]>([]);
const programs = ref<ProgramRecord[]>([]);

const createOpen = ref(false);
const submitting = ref(false);
const formError = ref<string | null>(null);
const form = reactive({
  code: '',
  name: '',
  fund_type: 'restricted',
  account_id: null as number | null,
  program_id: null as number | null,
  academic_year: '2026/2027',
  budget_amount: '0.00',
  description: '',
});

const closeConfirmOpen = ref(false);
const closeTarget = ref<FundRecord | null>(null);
const closeSubmitting = ref(false);

const canManage = computed(() => hasPermission('fund.manage'));

// Fund control accounts MUST be 21xx excluding 2200 (Titipan)
const fundControlAccounts = computed(() =>
  accounts.value.filter(
    (a) => a.is_postable && a.is_active !== false && a.code.startsWith('21') && a.code !== '2200'
  )
);

const positionColumns: TableColumn[] = [
  { key: 'fund_code', label: 'Kode & Nama Dana' },
  { key: 'allocated_amount', label: 'Dialokasikan', align: 'right', mono: true },
  { key: 'committed_amount', label: 'Komitmen', align: 'right', mono: true },
  { key: 'disbursed_amount', label: 'Dicairkan', align: 'right', mono: true },
  { key: 'returned_amount', label: 'Pengembalian', align: 'right', mono: true },
  { key: 'available_amount', label: 'Saldo Tersedia', align: 'right', mono: true },
];

const masterColumns: TableColumn[] = [
  { key: 'code', label: 'Kode & Nama Dana' },
  { key: 'fund_type', label: 'Tipe & Program' },
  { key: 'account', label: 'Akun Kontrol (21xx)' },
  { key: 'budget_amount', label: 'Pagu Anggaran', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asPos(row: Record<string, unknown>): FundPositionRow {
  return row as unknown as FundPositionRow;
}

function asFund(row: Record<string, unknown>): FundRecord {
  return row as unknown as FundRecord;
}

/**
 * Computes `available = allocated - committed - disbursed + returned` via exact BigInt cents.
 */
function computeAvailable(pos: FundPositionRow): string {
  if (pos.available_amount !== undefined && pos.available_amount !== null) {
    return pos.available_amount;
  }
  const alloc = parseMoneyToCents(pickPosAmount(pos, 'allocated', 'allocated_amount'));
  const comm = parseMoneyToCents(pickPosAmount(pos, 'committed', 'committed_amount'));
  const disb = parseMoneyToCents(pickPosAmount(pos, 'disbursed', 'disbursed_amount'));
  const ret = parseMoneyToCents(pickPosAmount(pos, 'returned', 'returned_amount'));
  return centsToDecimalString(alloc - comm - disb + ret);
}

async function loadData() {
  loading.value = true;
  try {
    const [fundList, posReport, reconReport, accList, progList] = await Promise.all([
      fetchFunds(),
      fetchFundPosition(),
      fetchFundGlReconciliation().catch(() => null),
      accounts.value.length > 0 ? Promise.resolve(accounts.value) : fetchAccounts({ is_postable: true }),
      programs.value.length > 0 ? Promise.resolve(programs.value) : fetchPrograms(),
    ]);
    funds.value = fundList;
    positionRows.value = posReport.by_fund ?? [];
    reconciliation.value = reconReport;
    accounts.value = accList;
    programs.value = progList;
    if (!form.account_id && fundControlAccounts.value.length > 0) {
      form.account_id = fundControlAccounts.value[0].id;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function submitCreateFund() {
  formError.value = null;
  if (!form.code.trim() || !form.name.trim() || !form.account_id) {
    formError.value = 'Lengkapi kode dana, nama dana, dan akun pengendali GL 21xx.';
    return;
  }
  submitting.value = true;
  try {
    const res = await createFund({
      code: form.code.trim(),
      name: form.name.trim(),
      fund_type: form.fund_type,
      account_id: form.account_id,
      program_id: form.program_id,
      academic_year: form.academic_year.trim() || null,
      budget_amount: form.budget_amount || '0.00',
      description: form.description.trim() || null,
    });
    notify.push(res.message, 'good');
    createOpen.value = false;
    form.code = '';
    form.name = '';
    form.description = '';
    await loadData();
  } catch (err) {
    formError.value = extractApiError(err).message;
  } finally {
    submitting.value = false;
  }
}

function askCloseFund(f: FundRecord) {
  closeTarget.value = f;
  closeConfirmOpen.value = true;
}

async function confirmCloseFund() {
  if (!closeTarget.value) return;
  closeSubmitting.value = true;
  try {
    const res = await closeFund(closeTarget.value.id, 'Penutupan resmi masa program dana');
    notify.push(res.message, 'good');
    closeConfirmOpen.value = false;
    await loadData();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    closeSubmitting.value = false;
  }
}

onMounted(() => {
  loadData();
});
</script>

<template>
  <div ref="panelRef" class="space-y-5">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">
            Posisi Saldo Dana &amp; Tie-Out GL (21xx)
          </h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Rumus ketersediaan dana: Tersedia = Dialokasikan - Komitmen - Dicairkan + Pengembalian (Zero Deficit).
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <AppButton v-if="canManage" variant="primary" size="sm" @click="createOpen = true">
            <Plus :size="15" />
            Tambah Master Dana
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <div
        v-if="reconciliation"
        role="status"
        class="mb-4 rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 flex flex-wrap items-center justify-between gap-3 text-xs"
      >
        <span class="font-semibold text-[var(--ink)]">
          Rekonsiliasi Subledger Dana vs Akun Kontrol GL 21xx
        </span>
        <StatusPill :tone="isFundGlBalanced ? 'good' : 'bad'">
          {{ isFundGlBalanced ? 'Tie-Out 100% Seimbang (21xx)' : 'Terdapat Selisih GL 21xx' }}
        </StatusPill>
      </div>

      <div v-if="positionRows.length > 0" class="grid grid-cols-1 md:grid-cols-3 gap-3 mb-4">
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">Total Dana Dialokasikan</p>
          <p class="font-mono-num text-base font-bold text-[var(--ink)] mt-1">
            <AnimatedMoney :value="fundTotals.allocated" />
          </p>
        </div>
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">Total Dicairkan (Realisasi)</p>
          <p class="font-mono-num text-base font-bold text-[var(--warn)] mt-1">
            <AnimatedMoney :value="fundTotals.disbursed" />
          </p>
        </div>
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3.5 transition-[transform] duration-200 ease-[var(--ease)] hover:-translate-y-0.5"
        >
          <p class="text-xs text-[var(--accent-text)] font-semibold">Saldo Tersedia (Zero Deficit)</p>
          <p class="font-mono-num text-base font-bold text-[var(--ink)] mt-1">
            <AnimatedMoney :value="fundTotals.available" />
          </p>
        </div>
      </div>

      <DataTable
        :columns="positionColumns"
        :rows="positionRows as unknown as Record<string, unknown>[]"
        label="Tabel posisi ketersediaan saldo dana"
        empty-text="Belum ada mutasi subledger dana."
      >
        <template #cell-fund_code="{ row }">
          <div>
            <p class="font-mono-num text-xs font-semibold">{{ asPos(row).fund_code }}</p>
            <p class="text-xs text-[var(--ink-2)]">{{ asPos(row).fund_name }}</p>
          </div>
        </template>
        <template #cell-allocated_amount="{ row }">
          {{ formatRupiah(pickPosAmount(asPos(row), 'allocated', 'allocated_amount')) }}
        </template>
        <template #cell-committed_amount="{ row }">
          {{ formatRupiah(pickPosAmount(asPos(row), 'committed', 'committed_amount')) }}
        </template>
        <template #cell-disbursed_amount="{ row }">
          <div class="space-y-1">
            <span>{{ formatRupiah(pickPosAmount(asPos(row), 'disbursed', 'disbursed_amount')) }}</span>
            <span class="meter" aria-hidden="true">
              <i :data-ratio="disbursementRatio(asPos(row))" />
            </span>
          </div>
        </template>
        <template #cell-returned_amount="{ row }">
          {{ formatRupiah(pickPosAmount(asPos(row), 'returned', 'returned_amount')) }}
        </template>
        <template #cell-available_amount="{ row }">
          <span class="font-bold text-[var(--good)]">
            {{ formatRupiah(computeAvailable(asPos(row))) }}
          </span>
        </template>
      </DataTable>
    </AppCard>

    <AppCard>
      <h2 class="text-base font-semibold text-[var(--ink)] mb-3">Daftar Master Dana (Funds)</h2>
      <div v-if="positionRows.length > 0" class="grid grid-cols-1 md:grid-cols-3 gap-3 mb-4">
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">Total Dana Dialokasikan</p>
          <p class="font-mono-num text-base font-bold text-[var(--ink)] mt-1">
            <AnimatedMoney :value="fundTotals.allocated" />
          </p>
        </div>
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
        >
          <p class="text-xs text-[var(--muted)]">Total Dicairkan (Realisasi)</p>
          <p class="font-mono-num text-base font-bold text-[var(--warn)] mt-1">
            <AnimatedMoney :value="fundTotals.disbursed" />
          </p>
        </div>
        <div
          data-animate="tile"
          class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3.5 transition-[transform] duration-200 ease-[var(--ease)] hover:-translate-y-0.5"
        >
          <p class="text-xs text-[var(--accent-text)] font-semibold">Saldo Tersedia (Zero Deficit)</p>
          <p class="font-mono-num text-base font-bold text-[var(--ink)] mt-1">
            <AnimatedMoney :value="fundTotals.available" />
          </p>
        </div>
      </div>

      <DataTable
        :columns="masterColumns"
        :rows="funds as unknown as Record<string, unknown>[]"
        label="Daftar master dana terikat dan tidak terikat"
        empty-text="Belum ada master dana terdaftar."
      >
        <template #cell-code="{ row }">
          <div>
            <p class="font-mono-num text-xs font-semibold">{{ asFund(row).code }}</p>
            <p class="text-xs text-[var(--ink-2)]">{{ asFund(row).name }}</p>
          </div>
        </template>
        <template #cell-fund_type="{ row }">
          <div class="text-xs">
            <p class="font-medium">{{ asFund(row).fund_type }}</p>
            <p class="text-[var(--muted)]">{{ asFund(row).program?.name ?? 'Umum' }}</p>
          </div>
        </template>
        <template #cell-account="{ row }">
          <span class="font-mono-num text-xs">
            {{ asFund(row).account ? `${asFund(row).account?.code} ${asFund(row).account?.name}` : asFund(row).account_id }}
          </span>
        </template>
        <template #cell-budget_amount="{ row }">{{ formatRupiah(asFund(row).budget_amount) }}</template>
        <template #cell-status="{ row }">
          <StatusPill :tone="asFund(row).status === 'active' ? 'good' : 'neutral'">
            {{ asFund(row).status }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <AppButton
            v-if="canManage && asFund(row).status === 'active'"
            variant="ghost"
            size="sm"
            @click="askCloseFund(asFund(row))"
          >
            <Lock :size="14" />
            Tutup Dana
          </AppButton>
        </template>
      </DataTable>
    </AppCard>

    <AppModal :open="createOpen" title="Tambah Master Dana (Fund)" @close="createOpen = false">
      <div class="space-y-3.5">
        <div v-if="formError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ formError }}
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Kode Dana" required>
            <input :id="id" v-model="form.code" type="text" class="maarif-input" placeholder="DANA-BOS-2026" />
          </AppField>
          <AppField v-slot="{ id }" label="Nama Dana" required>
            <input :id="id" v-model="form.name" type="text" class="maarif-input" placeholder="Dana Bantuan Pendidikan" />
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Jenis Pembatasan Dana" required>
            <select :id="id" v-model="form.fund_type" class="maarif-input">
              <option value="restricted">Terikat (Restricted)</option>
              <option value="temporarily_restricted">Terikat Temporer</option>
              <option value="unrestricted">Tidak Terikat</option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Akun Kontrol GL (21xx)" required>
            <select :id="id" v-model="form.account_id" class="maarif-input">
              <option v-for="acc in fundControlAccounts" :key="acc.id" :value="acc.id">
                {{ acc.code }} - {{ acc.name }}
              </option>
            </select>
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Program Terkait (Opsional)">
            <select :id="id" v-model="form.program_id" class="maarif-input">
              <option :value="null">-- Tidak terikat program --</option>
              <option v-for="p in programs" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Pagu Anggaran (Rp)">
            <input :id="id" v-model="form.budget_amount" type="text" inputmode="decimal" class="maarif-input font-mono-num text-right" />
          </AppField>
        </div>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="submitting" @click="submitCreateFund">
          Simpan Master Dana
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      :open="closeConfirmOpen"
      title="Tutup Master Dana?"
      :message="closeTarget ? `Dana ${closeTarget.code} (${closeTarget.name}) akan ditutup permanen jika tidak memiliki saldo aktif.` : ''"
      confirm-label="Ya, Tutup Dana"
      variant="danger"
      :loading="closeSubmitting"
      @close="closeConfirmOpen = false"
      @confirm="confirmCloseFund"
    />
  </div>
</template>
