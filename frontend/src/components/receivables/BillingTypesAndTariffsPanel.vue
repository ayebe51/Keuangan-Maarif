<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  CheckCircle2,
  Eye,
  EyeOff,
  Layers,
  Package,
  Play,
  Plus,
  RefreshCw,
  Send,
  ShieldAlert,
  Trash2,
  XCircle,
} from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import { fetchAccounts, fetchMasterSchools, fetchPrograms } from '@/services/masterDataApi';
import {
  createBillingType,
  createCatalogProduct,
  createTariff,
  fetchBillingTypes,
  fetchCatalogProducts,
  fetchTariffs,
  toggleBillingTypeActive,
  toggleCatalogProductActive,
  transitionTariff,
} from '@/services/receivablesApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { AccountRecord, ProgramRecord } from '@/types/accounting';
import type {
  BillingTypeRecord,
  CatalogProductRecord,
  TariffComponentRecord,
  TariffVersionRecord,
} from '@/types/receivables';
import type { SchoolProfileRecord } from '@/types/tuition';
import { formatDateId } from '@/utils/date';

const { formatRupiah } = useMoney();
const { hasPermission, hasAnyPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const busyId = ref<number | null>(null);
const catalogProducts = ref<CatalogProductRecord[]>([]);
const billingTypes = ref<BillingTypeRecord[]>([]);
const tariffs = ref<TariffVersionRecord[]>([]);
const accounts = ref<AccountRecord[]>([]);
const programs = ref<ProgramRecord[]>([]);
const schools = ref<SchoolProfileRecord[]>([]);

const productModalOpen = ref(false);
const productSubmitting = ref(false);
const productError = ref<string | null>(null);
const productForm = reactive({
  code: '',
  name: '',
  billing_type_id: null as number | null,
  default_program_id: null as number | null,
  unit_measure: 'per_eksemplar',
  school_level_scope: 'ALL',
  product_group: 'group_1',
  description: '',
});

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
  default_program_id: null as number | null,
  description: '',
});

const tariffModalOpen = ref(false);
const tariffSubmitting = ref(false);
const tariffError = ref<string | null>(null);
const tariffForm = reactive({
  billing_type_id: null as number | null,
  catalog_product_id: null as number | null,
  unit_measure: 'per_siswa',
  school_level: 'MI',
  affiliation_status: 'ALL',
  grade_band: 'ALL',
  counterparty_id: null as number | null,
  program_id: null as number | null,
  amount: '0.00',
  effective_from: new Date().toISOString().slice(0, 10),
  effective_to: '',
  sk_reference: '',
  description: '',
  components: [] as TariffComponentRecord[],
});

const canCreate = computed(() => hasPermission('receivable.create'));
const canApprove = computed(() =>
  hasAnyPermission(['journal.approve', 'journal.post', 'receivable.approve'])
);

const productColumns: TableColumn[] = [
  { key: 'code', label: 'Kode & Nama Produk' },
  { key: 'unit_measure', label: 'Satuan & Jenjang' },
  { key: 'billing_type', label: 'Jenis Tagihan & Program' },
  { key: 'product_group', label: 'Kelompok' },
  { key: 'is_active', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const btColumns: TableColumn[] = [
  { key: 'code', label: 'Kode & Nama Jenis Tagihan' },
  { key: 'category', label: 'Kategori & Siklus' },
  { key: 'accounts', label: 'Akun Piutang, Pendapatan & Program' },
  { key: 'is_active', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const tariffColumns: TableColumn[] = [
  { key: 'billing_type', label: 'Produk / Jenis Tagihan & Cakupan' },
  { key: 'amount', label: 'Nominal Tarif & Rincian', align: 'right', mono: true },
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

const componentTotal = computed(() => {
  const sum = tariffForm.components.reduce((acc, row) => {
    const val = Number.parseFloat(String(row.amount || '0'));
    return acc + (Number.isFinite(val) ? Math.round(val * 100) : 0);
  }, 0);
  return (sum / 100).toFixed(2);
});

const tariffAmountCents = computed(() => {
  const val = Number.parseFloat(String(tariffForm.amount || '0'));
  return Number.isFinite(val) ? Math.round(val * 100) : 0;
});

const componentDeltaCents = computed(() => {
  const compCents = tariffForm.components.reduce((acc, row) => {
    const val = Number.parseFloat(String(row.amount || '0'));
    return acc + (Number.isFinite(val) ? Math.round(val * 100) : 0);
  }, 0);
  return tariffAmountCents.value - compCents;
});

function asProduct(row: Record<string, unknown>): CatalogProductRecord {
  return row as unknown as CatalogProductRecord;
}

function asBt(row: Record<string, unknown>): BillingTypeRecord {
  return row as unknown as BillingTypeRecord;
}

function asTariff(row: Record<string, unknown>): TariffVersionRecord {
  return row as unknown as TariffVersionRecord;
}

function unitLabel(unit: string | undefined): string {
  switch (unit) {
    case 'per_siswa':
      return 'Per Siswa';
    case 'per_eksemplar':
      return 'Per Eksemplar';
    case 'per_dokumen':
      return 'Per Dokumen';
    case 'flat_per_madrasah':
      return 'Flat / Madrasah';
    default:
      return unit || '-';
  }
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

function onCatalogProductChange() {
  const selected = catalogProducts.value.find((p) => p.id === tariffForm.catalog_product_id);
  if (selected) {
    tariffForm.billing_type_id = selected.billing_type_id;
    tariffForm.unit_measure = selected.unit_measure || 'per_eksemplar';
    if (!tariffForm.program_id && selected.default_program_id) {
      tariffForm.program_id = selected.default_program_id;
    }
    if (selected.school_level_scope) {
      tariffForm.school_level = selected.school_level_scope;
    }
  }
}

function addComponentRow(visibility: 'public_layer1' | 'internal_layer2' = 'public_layer1') {
  const nextIndex = tariffForm.components.length + 1;
  tariffForm.components.push({
    component_code: `KOMP_${nextIndex}`,
    component_name: '',
    recipient_label: '',
    layer_visibility: visibility,
    amount: '0.00',
    sort_order: nextIndex,
  });
}

function removeComponentRow(idx: number) {
  tariffForm.components.splice(idx, 1);
}

async function loadData() {
  loading.value = true;
  try {
    const [prodRes, btList, trList, accList, progRes, schRes] = await Promise.all([
      fetchCatalogProducts().catch(() => [] as CatalogProductRecord[]),
      fetchBillingTypes(),
      fetchTariffs(),
      accounts.value.length > 0 ? Promise.resolve(accounts.value) : fetchAccounts({ is_postable: true }),
      programs.value.length > 0 ? Promise.resolve(programs.value) : fetchPrograms({ is_active: true }).catch(() => []),
      schools.value.length > 0 ? Promise.resolve(schools.value) : fetchMasterSchools({ is_active: true }).catch(() => []),
    ]);
    catalogProducts.value = prodRes;
    billingTypes.value = btList;
    tariffs.value = trList;
    accounts.value = accList;
    programs.value = progRes;
    schools.value = schRes;

    if (!btForm.receivable_account_id && receivableAccounts.value.length > 0) {
      btForm.receivable_account_id = receivableAccounts.value[0].id;
    }
    if (!btForm.target_account_id && revenueAccounts.value.length > 0) {
      btForm.target_account_id = revenueAccounts.value[0].id;
    }
    if (!productForm.billing_type_id && btList.length > 0) {
      productForm.billing_type_id = btList[0].id;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function submitCatalogProduct() {
  productError.value = null;
  if (!productForm.code.trim() || !productForm.name.trim() || !productForm.billing_type_id) {
    productError.value = 'Lengkapi kode, nama produk, dan jenis tagihan.';
    return;
  }
  productSubmitting.value = true;
  try {
    const res = await createCatalogProduct({
      code: productForm.code.trim().toUpperCase(),
      name: productForm.name.trim(),
      billing_type_id: productForm.billing_type_id,
      default_program_id: productForm.default_program_id,
      unit_measure: productForm.unit_measure,
      school_level_scope: productForm.school_level_scope,
      product_group: productForm.product_group,
      description: productForm.description.trim() || null,
    });
    notify.push(res.message, 'good');
    productModalOpen.value = false;
    productForm.code = '';
    productForm.name = '';
    productForm.description = '';
    await loadData();
  } catch (err) {
    productError.value = extractApiError(err).message;
  } finally {
    productSubmitting.value = false;
  }
}

async function handleToggleProductActive(prod: CatalogProductRecord) {
  busyId.value = prod.id;
  try {
    const res = await toggleCatalogProductActive(prod.id);
    notify.push(res.message, 'good');
    await loadData();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    busyId.value = null;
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
      default_program_id: btForm.default_program_id,
      description: btForm.description.trim() || null,
    });
    notify.push(res.message, 'good');
    btModalOpen.value = false;
    btForm.code = '';
    btForm.name = '';
    btForm.default_program_id = null;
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
  if (tariffForm.components.length > 0 && componentDeltaCents.value !== 0) {
    tariffError.value = `Total rincian komponen (${formatRupiah(componentTotal.value)}) harus sama dengan nominal tarif (${formatRupiah(tariffForm.amount)}).`;
    return;
  }
  tariffSubmitting.value = true;
  try {
    const res = await createTariff({
      billing_type_id: tariffForm.billing_type_id,
      catalog_product_id: tariffForm.catalog_product_id,
      unit_measure: tariffForm.unit_measure,
      school_level: tariffForm.school_level || null,
      affiliation_status: tariffForm.affiliation_status || 'ALL',
      grade_band: tariffForm.grade_band || 'ALL',
      counterparty_id: tariffForm.counterparty_id,
      program_id: tariffForm.program_id,
      amount: tariffForm.amount,
      effective_from: tariffForm.effective_from,
      effective_to: tariffForm.effective_to || null,
      sk_reference: tariffForm.sk_reference.trim() || null,
      description: tariffForm.description.trim() || null,
      components: tariffForm.components.length > 0 ? tariffForm.components : undefined,
    });
    notify.push(res.message, 'good');
    tariffModalOpen.value = false;
    tariffForm.components = [];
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
    <!-- Section 1: Katalog Produk & Layanan (P22.2) -->
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)] flex items-center gap-2">
            <Package :size="17" class="text-[var(--emerald)]" />
            Katalog Produk &amp; Layanan
          </h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Daftar resmi produk kegiatan/pengadaan (satuan per siswa/eksemplar/dokumen/flat) beserta tautan jenis tagihan &amp; program.
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <AppButton v-if="canCreate" variant="primary" size="sm" @click="productModalOpen = true">
            <Plus :size="15" />
            Tambah Produk
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="productColumns"
        :rows="catalogProducts as unknown as Record<string, unknown>[]"
        label="Daftar produk katalog LP Ma'arif"
        empty-text="Belum ada produk katalog terdaftar."
      >
        <template #cell-code="{ row }">
          <div>
            <p class="font-mono-num text-xs font-semibold text-[var(--ink)]">{{ asProduct(row).code }}</p>
            <p class="text-xs text-[var(--ink-2)]">{{ asProduct(row).name }}</p>
          </div>
        </template>
        <template #cell-unit_measure="{ row }">
          <div class="text-xs space-y-0.5">
            <p class="font-medium text-[var(--ink)]">{{ unitLabel(asProduct(row).unit_measure) }}</p>
            <p class="text-[var(--muted)]">Jenjang: {{ asProduct(row).school_level_scope }}</p>
          </div>
        </template>
        <template #cell-billing_type="{ row }">
          <div class="text-xs space-y-0.5">
            <p>{{ asProduct(row).billing_type?.code ?? `#${asProduct(row).billing_type_id}` }}</p>
            <p v-if="asProduct(row).default_program" class="text-[var(--muted)]">
              Program: {{ asProduct(row).default_program?.code }}
            </p>
          </div>
        </template>
        <template #cell-product_group="{ row }">
          <StatusPill :tone="asProduct(row).product_group === 'group_1' ? 'info' : 'warn'">
            {{ asProduct(row).product_group === 'group_1' ? 'Kelompok 1 (4xxx)' : 'Kelompok 2' }}
          </StatusPill>
        </template>
        <template #cell-is_active="{ row }">
          <StatusPill :tone="asProduct(row).is_active ? 'good' : 'neutral'">
            {{ asProduct(row).is_active ? 'Aktif' : 'Nonaktif' }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <AppButton
            v-if="canCreate"
            variant="ghost"
            size="sm"
            :loading="busyId === asProduct(row).id"
            @click="handleToggleProductActive(asProduct(row))"
          >
            {{ asProduct(row).is_active ? 'Nonaktifkan' : 'Aktifkan' }}
          </AppButton>
        </template>
      </DataTable>
    </AppCard>

    <!-- Section 2: Master Jenis Tagihan (Billing Types) -->
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Master Jenis Tagihan (Billing Types)</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Definisi jenis tagihan rutin dan insidentil madrasah beserta pemetaan akun piutang 12xx, pendapatan 4xxx, dan program default.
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
            <p v-if="asBt(row).default_program" class="text-[var(--muted)]">
              Program: {{ asBt(row).default_program?.code }}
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

    <!-- Section 3: Versi Tarif Berlaku -->
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Versi Tarif Berlaku (Tariff Rules)</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Tarif per produk/jenis tagihan, jenjang (RA–SMK), rentang kelas (grade-band), override madrasah, dan rincian komponen harga non-GL.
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
          <div class="space-y-0.5">
            <p class="text-xs font-semibold text-[var(--ink)]">
              {{
                asTariff(row).catalog_product?.name ??
                asTariff(row).billing_type?.name ??
                `Billing #${asTariff(row).billing_type_id}`
              }}
            </p>
            <p class="text-xs text-[var(--muted)]">
              {{ unitLabel(asTariff(row).unit_measure) }} · Jenjang: {{ asTariff(row).school_level ?? 'ALL' }}
              <span v-if="asTariff(row).affiliation_status && asTariff(row).affiliation_status !== 'ALL'">
                ({{ asTariff(row).affiliation_status }})
              </span>
              <span v-if="asTariff(row).grade_band && asTariff(row).grade_band !== 'ALL'">
                · Kelas {{ asTariff(row).grade_band }}
              </span>
              · v{{ asTariff(row).version }}
            </p>
            <p v-if="asTariff(row).counterparty" class="text-[11px] font-medium text-[var(--emerald)]">
              Override Khusus: {{ asTariff(row).counterparty?.name }}
            </p>
          </div>
        </template>
        <template #cell-amount="{ row }">
          <div class="text-right">
            <span class="font-mono-num font-semibold">{{ formatRupiah(asTariff(row).amount) }}</span>
            <p v-if="(asTariff(row).components?.length ?? 0) > 0" class="text-[11px] text-[var(--muted)]">
              {{ asTariff(row).components?.length }} komponen build-up
            </p>
          </div>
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

    <!-- Modal 1: Tambah Produk Katalog -->
    <AppModal :open="productModalOpen" title="Tambah Produk Katalog" @close="productModalOpen = false" @update:open="(v) => (productModalOpen = v)">
      <div class="space-y-3.5">
        <div
          v-if="productError"
          role="alert"
          class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]"
        >
          {{ productError }}
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Kode Produk" required>
            <input :id="id" v-model="productForm.code" type="text" class="maarif-input" placeholder="MOPDIK" />
          </AppField>
          <AppField v-slot="{ id }" label="Nama Produk" required>
            <input :id="id" v-model="productForm.name" type="text" class="maarif-input" placeholder="Majalah MOPDIK" />
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Jenis Tagihan (Billing Type)" required>
            <select :id="id" v-model="productForm.billing_type_id" class="maarif-input">
              <option :value="null">-- Pilih Jenis Tagihan --</option>
              <option v-for="bt in billingTypes" :key="bt.id" :value="bt.id">
                {{ bt.code }} - {{ bt.name }}
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Program Default (Opsional)">
            <select :id="id" v-model="productForm.default_program_id" class="maarif-input">
              <option :value="null">-- Tanpa Program Khusus --</option>
              <option v-for="prog in programs" :key="prog.id" :value="prog.id">
                {{ prog.code }} - {{ prog.name }}
              </option>
            </select>
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
          <AppField v-slot="{ id }" label="Satuan Hitung" required>
            <select :id="id" v-model="productForm.unit_measure" class="maarif-input">
              <option value="per_siswa">Per Siswa</option>
              <option value="per_eksemplar">Per Eksemplar</option>
              <option value="per_dokumen">Per Dokumen</option>
              <option value="flat_per_madrasah">Flat / Madrasah</option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Cakupan Jenjang">
            <select :id="id" v-model="productForm.school_level_scope" class="maarif-input">
              <option value="ALL">Semua Jenjang</option>
              <option value="RA">RA</option>
              <option value="MI">MI</option>
              <option value="SD">SD</option>
              <option value="MTS">MTs</option>
              <option value="SMP">SMP</option>
              <option value="MA">MA</option>
              <option value="SMA">SMA</option>
              <option value="SMK">SMK</option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Kelompok Rilis">
            <select :id="id" v-model="productForm.product_group" class="maarif-input">
              <option value="group_1">Kelompok 1 (4xxx Single-COA)</option>
              <option value="group_2">Kelompok 2 (Multi-Layer)</option>
            </select>
          </AppField>
        </div>
        <AppField v-slot="{ id }" label="Keterangan">
          <input :id="id" v-model="productForm.description" type="text" class="maarif-input" placeholder="Catatan singkat produk" />
        </AppField>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="productSubmitting" @click="submitCatalogProduct">
          Simpan Produk
        </AppButton>
      </template>
    </AppModal>

    <!-- Modal 2: Tambah Jenis Tagihan -->
    <AppModal :open="btModalOpen" title="Tambah Jenis Tagihan" @close="btModalOpen = false" @update:open="(v) => (btModalOpen = v)">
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
        <AppField v-slot="{ id }" label="Program Default (Opsional)">
          <select :id="id" v-model="btForm.default_program_id" class="maarif-input">
            <option :value="null">-- Tanpa Program Default --</option>
            <option v-for="prog in programs" :key="prog.id" :value="prog.id">
              {{ prog.code }} - {{ prog.name }}
            </option>
          </select>
        </AppField>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="btSubmitting" @click="submitBillingType">
          Simpan Jenis Tagihan
        </AppButton>
      </template>
    </AppModal>

    <!-- Modal 3: Buat Draf Versi Tarif (P22.2 Multi-Unit / Grade-Band / Override / Build-Up) -->
    <AppModal :open="tariffModalOpen" title="Buat Draf Versi Tarif" wide @close="tariffModalOpen = false" @update:open="(v) => (tariffModalOpen = v)">
      <div class="space-y-4">
        <div
          v-if="tariffError"
          role="alert"
          class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]"
        >
          {{ tariffError }}
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Produk Katalog (Opsional)">
            <select :id="id" v-model="tariffForm.catalog_product_id" class="maarif-input" @change="onCatalogProductChange">
              <option :value="null">-- Tarif Umum Jenis Tagihan (Tanpa Produk) --</option>
              <option v-for="prod in catalogProducts" :key="prod.id" :value="prod.id">
                {{ prod.code }} - {{ prod.name }}
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Jenis Tagihan" required>
            <select :id="id" v-model="tariffForm.billing_type_id" class="maarif-input">
              <option :value="null">-- Pilih Jenis Tagihan --</option>
              <option v-for="bt in billingTypes" :key="bt.id" :value="bt.id">
                {{ bt.code }} - {{ bt.name }}
              </option>
            </select>
          </AppField>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
          <AppField v-slot="{ id }" label="Satuan Hitung">
            <select :id="id" v-model="tariffForm.unit_measure" class="maarif-input">
              <option value="per_siswa">Per Siswa</option>
              <option value="per_eksemplar">Per Eksemplar</option>
              <option value="per_dokumen">Per Dokumen</option>
              <option value="flat_per_madrasah">Flat / Madrasah</option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Jenjang Madrasah">
            <select :id="id" v-model="tariffForm.school_level" class="maarif-input">
              <option value="ALL">Semua Jenjang</option>
              <option value="RA">RA</option>
              <option value="MI">MI</option>
              <option value="SD">SD</option>
              <option value="MTS">MTs</option>
              <option value="SMP">SMP</option>
              <option value="MA">MA</option>
              <option value="SMA">SMA</option>
              <option value="SMK">SMK</option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Afiliasi">
            <select :id="id" v-model="tariffForm.affiliation_status" class="maarif-input">
              <option value="ALL">Semua</option>
              <option value="murni">Murni</option>
              <option value="afiliasi">Afiliasi</option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Rentang Kelas (Grade Band)">
            <select :id="id" v-model="tariffForm.grade_band" class="maarif-input">
              <option value="ALL">Semua Kelas</option>
              <option value="I_III">Kelas I–III</option>
              <option value="IV_VI">Kelas IV–VI</option>
              <option value="IV_V">Kelas IV–V</option>
              <option value="VI">Kelas VI</option>
              <option value="VII">Kelas VII</option>
              <option value="VIII">Kelas VIII</option>
              <option value="IX">Kelas IX</option>
              <option value="X">Kelas X</option>
              <option value="XI">Kelas XI</option>
              <option value="XII">Kelas XII</option>
            </select>
          </AppField>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Override Madrasah Khusus (Opsional)">
            <select :id="id" v-model="tariffForm.counterparty_id" class="maarif-input">
              <option :value="null">-- Tarif Standar (Semua Madrasah) --</option>
              <option v-for="sch in schools" :key="sch.counterparty_id" :value="sch.counterparty_id">
                {{ sch.counterparty?.code ?? sch.counterparty_id }} - {{ sch.counterparty?.name }}
              </option>
            </select>
          </AppField>
          <AppField v-slot="{ id }" label="Program Terkait (Opsional)">
            <select :id="id" v-model="tariffForm.program_id" class="maarif-input">
              <option :value="null">-- Mengikuti Default Produk/BillingType --</option>
              <option v-for="prog in programs" :key="prog.id" :value="prog.id">
                {{ prog.code }} - {{ prog.name }}
              </option>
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

        <!-- Optional Non-GL Price Build-Up Components (DEC-P22-006 Option A) -->
        <div class="rounded-xl border border-[var(--line)] bg-[var(--well)] p-3.5 space-y-2.5">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="text-xs">
              <p class="font-semibold text-[var(--ink)] flex items-center gap-1.5">
                <Layers :size="14" class="text-[var(--emerald)]" />
                Rincian Komponen Harga Non-GL (Opsional — Layer 1 Publik vs Layer 2 Internal)
              </p>
              <p class="text-[var(--muted)]">
                Hanya sebagai transparansi build-up harga; jurnal tagihan tetap Dr 1210 / Cr 4xxx.
              </p>
            </div>
            <div class="flex gap-1.5">
              <AppButton type="button" variant="secondary" size="sm" @click="addComponentRow('public_layer1')">
                <Eye :size="13" /> + Layer 1
              </AppButton>
              <AppButton type="button" variant="ghost" size="sm" @click="addComponentRow('internal_layer2')">
                <EyeOff :size="13" /> + Layer 2
              </AppButton>
            </div>
          </div>

          <div v-if="tariffForm.components.length > 0" class="space-y-2">
            <div
              v-for="(comp, idx) in tariffForm.components"
              :key="idx"
              class="grid grid-cols-1 md:grid-cols-12 gap-2 items-center bg-[var(--card)] p-2 rounded-lg border border-[var(--line-2)]"
            >
              <input
                v-model="comp.component_code"
                type="text"
                class="maarif-input md:col-span-2 text-xs font-mono-num"
                placeholder="KODE"
              />
              <input
                v-model="comp.component_name"
                type="text"
                class="maarif-input md:col-span-3 text-xs"
                placeholder="Nama komponen"
              />
              <input
                v-model="comp.recipient_label"
                type="text"
                class="maarif-input md:col-span-2 text-xs"
                placeholder="Penerima"
              />
              <select v-model="comp.layer_visibility" class="maarif-input md:col-span-2 text-xs">
                <option value="public_layer1">Layer 1 (Publik)</option>
                <option value="internal_layer2">Layer 2 (Internal)</option>
              </select>
              <input
                v-model="comp.amount"
                type="text"
                inputmode="decimal"
                class="maarif-input md:col-span-2 text-xs font-mono-num text-right"
                placeholder="0.00"
              />
              <button
                type="button"
                class="md:col-span-1 text-[var(--bad)] hover:opacity-80 flex justify-center cursor-pointer"
                aria-label="Hapus komponen"
                @click="removeComponentRow(idx)"
              >
                <Trash2 :size="14" />
              </button>
            </div>

            <div class="flex justify-between items-center text-xs pt-1">
              <span class="text-[var(--muted)]">Total Rincian Komponen:</span>
              <span
                class="font-mono-num font-bold"
                :class="componentDeltaCents === 0 ? 'text-[var(--good)]' : 'text-[var(--bad)]'"
              >
                {{ formatRupiah(componentTotal) }}
                {{ componentDeltaCents === 0 ? '(Cocok dengan Nominal Tarif)' : `(Selisih ${formatRupiah((componentDeltaCents / 100).toFixed(2))})` }}
              </span>
            </div>
          </div>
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
