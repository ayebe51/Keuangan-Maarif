<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { Link2, Plus, RefreshCw } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import AppField from '@/components/ui/AppField.vue';
import CoaTreeNode from '@/components/master-data/CoaTreeNode.vue';
import {
  createAccount,
  fetchAccountMappings,
  fetchAccounts,
  fetchAccountTree,
  saveAccountMapping,
  updateAccount,
} from '@/services/masterDataApi';
import { extractApiError } from '@/services/api';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import type { AccountMappingRecord, AccountRecord, AccountTreeNode, AccountType } from '@/types/accounting';

const queryClient = useQueryClient();
const tenant = useTenantStore();
const notifications = useNotificationStore();
const { hasPermission } = usePermission();

const canManage = computed(() => hasPermission('coa.manage'));
const viewMode = ref<'tree' | 'list'>('tree');
const typeFilter = ref<string>('all');
const searchQuery = ref('');

const treeQuery = useQuery({
  queryKey: computed(() => ['coa-tree', tenant.activeOrganizationId]),
  queryFn: fetchAccountTree,
});

const flatQuery = useQuery({
  queryKey: computed(() => ['coa-flat', tenant.activeOrganizationId]),
  queryFn: () => fetchAccounts(),
});

const mappingsQuery = useQuery({
  queryKey: computed(() => ['coa-mappings', tenant.activeOrganizationId]),
  queryFn: fetchAccountMappings,
});

const allAccounts = computed(() => flatQuery.data.value ?? []);
const postableAccounts = computed(() => allAccounts.value.filter((a) => a.is_postable));

function filterTree(nodes: AccountTreeNode[], q: string, type: string): AccountTreeNode[] {
  const lower = q.trim().toLowerCase();
  const result: AccountTreeNode[] = [];
  for (const node of nodes) {
    const filteredChildren = filterTree(node.children ?? [], q, type);
    const matchesType = type === 'all' || node.account_type === type;
    const matchesSearch =
      !lower || node.code.toLowerCase().includes(lower) || node.name.toLowerCase().includes(lower);
    if ((matchesType && matchesSearch) || filteredChildren.length > 0) {
      result.push({ ...node, children: filteredChildren });
    }
  }
  return result;
}

const filteredTree = computed(() => filterTree(treeQuery.data.value ?? [], searchQuery.value, typeFilter.value));

const filteredFlat = computed(() => {
  const lower = searchQuery.value.trim().toLowerCase();
  return allAccounts.value.filter((acc) => {
    const matchesType = typeFilter.value === 'all' || acc.account_type === typeFilter.value;
    const matchesSearch =
      !lower || acc.code.toLowerCase().includes(lower) || acc.name.toLowerCase().includes(lower);
    return matchesType && matchesSearch;
  });
});

const listColumns: TableColumn[] = [
  { key: 'code', label: 'Kode', mono: true },
  { key: 'name', label: 'Nama Akun' },
  { key: 'account_type', label: 'Kelompok' },
  { key: 'normal_balance', label: 'Saldo Normal' },
  { key: 'is_postable', label: 'Sifat' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const mappingColumns: TableColumn[] = [
  { key: 'mapping_type', label: 'Tipe Mapping', mono: true },
  { key: 'mapping_key', label: 'Kunci', mono: true },
  { key: 'account', label: 'Akun COA Terhubung' },
  { key: 'mapping_value', label: 'Nilai Tambahan' },
];

// Create / Edit Account Modal
const accountModalOpen = ref(false);
const editingAccount = ref<AccountRecord | null>(null);
const accForm = reactive({
  parent_id: '',
  account_type: 'expense' as AccountType,
  normal_balance: 'debit',
  code: '',
  name: '',
  description: '',
  is_postable: true,
  is_active: true,
});
const accErrors = reactive<Record<string, string>>({});

function openCreateAccount() {
  editingAccount.value = null;
  accForm.parent_id = '';
  accForm.account_type = 'expense';
  accForm.normal_balance = 'debit';
  accForm.code = '';
  accForm.name = '';
  accForm.description = '';
  accForm.is_postable = true;
  accForm.is_active = true;
  Object.keys(accErrors).forEach((k) => delete accErrors[k]);
  accountModalOpen.value = true;
}

function openEditAccount(acc: AccountRecord) {
  editingAccount.value = acc;
  accForm.parent_id = acc.parent_id ? String(acc.parent_id) : '';
  accForm.account_type = acc.account_type;
  accForm.normal_balance = acc.normal_balance;
  accForm.code = acc.code;
  accForm.name = acc.name;
  accForm.description = acc.description ?? '';
  accForm.is_postable = acc.is_postable;
  accForm.is_active = acc.is_active;
  Object.keys(accErrors).forEach((k) => delete accErrors[k]);
  accountModalOpen.value = true;
}

const saveAccountMutation = useMutation({
  mutationFn: async () => {
    if (editingAccount.value) {
      return updateAccount(editingAccount.value.id, {
        parent_id: accForm.parent_id ? Number(accForm.parent_id) : null,
        name: accForm.name.trim(),
        description: accForm.description.trim() || null,
        is_postable: accForm.is_postable,
        is_active: accForm.is_active,
      });
    }
    return createAccount({
      parent_id: accForm.parent_id ? Number(accForm.parent_id) : null,
      account_type: accForm.account_type,
      normal_balance: accForm.normal_balance,
      code: accForm.code.trim(),
      name: accForm.name.trim(),
      description: accForm.description.trim() || null,
      is_postable: accForm.is_postable,
    });
  },
  onSuccess: async () => {
    accountModalOpen.value = false;
    notifications.push(
      editingAccount.value ? 'Akun COA berhasil diperbarui.' : 'Akun COA baru berhasil ditambahkan.',
      'good'
    );
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['coa-tree'] }),
      queryClient.invalidateQueries({ queryKey: ['coa-flat'] }),
    ]);
  },
  onError: (err) => {
    const info = extractApiError(err);
    if (info.fieldErrors) {
      for (const [k, msgs] of Object.entries(info.fieldErrors)) {
        accErrors[k] = msgs[0] ?? info.message;
      }
    }
    notifications.push(info.message, 'bad');
  },
});

function submitAccount() {
  Object.keys(accErrors).forEach((k) => delete accErrors[k]);
  if (!editingAccount.value && !accForm.code.trim()) {
    accErrors.code = 'Kode akun COA wajib diisi.';
  }
  if (!accForm.name.trim()) {
    accErrors.name = 'Nama akun COA wajib diisi.';
  }
  if (Object.keys(accErrors).length > 0) return;
  saveAccountMutation.mutate();
}

// Account Mapping Modal
const mappingModalOpen = ref(false);
const mapForm = reactive({
  mapping_type: 'bank_account',
  mapping_key: '',
  account_id: '',
  mapping_value: '',
});
const mapErrors = reactive<Record<string, string>>({});

function openMappingModal() {
  mapForm.mapping_type = 'bank_account';
  mapForm.mapping_key = '';
  mapForm.account_id = '';
  mapForm.mapping_value = '';
  Object.keys(mapErrors).forEach((k) => delete mapErrors[k]);
  mappingModalOpen.value = true;
}

const saveMappingMutation = useMutation({
  mutationFn: saveAccountMapping,
  onSuccess: async () => {
    mapForm.mapping_key = '';
    mapForm.account_id = '';
    mapForm.mapping_value = '';
    notifications.push('Pemetaan akun berhasil disimpan.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['coa-mappings'] });
  },
  onError: (err) => {
    const info = extractApiError(err);
    if (info.fieldErrors) {
      for (const [k, msgs] of Object.entries(info.fieldErrors)) {
        mapErrors[k] = msgs[0] ?? info.message;
      }
    }
    notifications.push(info.message, 'bad');
  },
});

function submitMapping() {
  Object.keys(mapErrors).forEach((k) => delete mapErrors[k]);
  if (!mapForm.mapping_type.trim()) mapErrors.mapping_type = 'Tipe mapping wajib diisi.';
  if (!mapForm.mapping_key.trim()) mapErrors.mapping_key = 'Kunci mapping wajib diisi.';
  if (!mapForm.account_id) mapErrors.account_id = 'Pilih akun COA postable.';
  if (Object.keys(mapErrors).length > 0) return;

  saveMappingMutation.mutate({
    account_id: Number(mapForm.account_id),
    mapping_type: mapForm.mapping_type.trim(),
    mapping_key: mapForm.mapping_key.trim(),
    mapping_value: mapForm.mapping_value.trim() || null,
  });
}

function refreshCoa() {
  treeQuery.refetch();
  flatQuery.refetch();
  mappingsQuery.refetch();
}
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div class="flex flex-wrap items-center gap-2.5">
          <SegmentedControl
            v-model="viewMode"
            aria-label="Mode tampilan COA"
            :options="[
              { value: 'tree', label: 'Pohon Hirarki' },
              { value: 'list', label: 'Tabel Datar' },
            ]"
          />
          <label for="coa-search" class="visually-hidden">Cari kode atau nama akun COA</label>
          <input
            id="coa-search"
            v-model="searchQuery"
            type="search"
            placeholder="Cari kode atau nama akun..."
            class="maarif-input !min-h-[36px] !text-xs w-[210px]"
          />
          <label for="coa-type-filter" class="visually-hidden">Filter kelompok akun</label>
          <select id="coa-type-filter" v-model="typeFilter" class="maarif-input !min-h-[36px] !text-xs w-[150px]">
            <option value="all">Semua Kelompok</option>
            <option value="asset">Aset</option>
            <option value="liability">Kewajiban</option>
            <option value="equity">Ekuitas</option>
            <option value="revenue">Pendapatan</option>
            <option value="expense">Beban</option>
          </select>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <AppButton size="sm" variant="secondary" @click="openMappingModal">
            <Link2 class="w-3.5 h-3.5" aria-hidden="true" />
            Pemetaan Akun ({{ mappingsQuery.data.value?.length ?? 0 }})
          </AppButton>
          <AppButton size="sm" variant="secondary" :loading="treeQuery.isFetching.value" @click="refreshCoa">
            <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
            Segarkan
          </AppButton>
          <AppButton v-if="canManage" size="sm" variant="primary" @click="openCreateAccount">
            <Plus class="w-3.5 h-3.5" aria-hidden="true" />
            Tambah Akun
          </AppButton>
        </div>
      </div>

      <div v-if="treeQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
        {{ extractApiError(treeQuery.error.value).message }}
      </div>

      <div v-else-if="treeQuery.isLoading.value" class="h-52 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

      <div v-else-if="viewMode === 'tree'">
        <div v-if="filteredTree.length === 0" class="py-10 text-center text-sm text-[var(--muted)]">
          Tidak ada akun COA yang sesuai dengan pencarian atau filter.
        </div>
        <div v-else class="rounded-xl border border-[var(--line)] overflow-hidden">
          <CoaTreeNode
            v-for="rootNode in filteredTree"
            :key="rootNode.id"
            :node="rootNode"
            :can-manage="canManage"
            @edit="openEditAccount"
          />
        </div>
      </div>

      <DataTable
        v-else
        :columns="listColumns"
        :rows="filteredFlat as unknown as Record<string, unknown>[]"
        label="Tabel daftar Bagan Akun COA"
        empty-text="Tidak ada akun COA yang sesuai dengan filter."
      >
        <template #cell-normal_balance="{ value }">
          <span :class="['font-semibold', value === 'debit' ? 'text-[var(--debit-text)]' : 'text-[var(--credit-text)]']">
            {{ value === 'debit' ? 'Debit' : 'Kredit' }}
          </span>
        </template>
        <template #cell-is_postable="{ value }">
          <StatusPill :tone="value ? 'good' : 'neutral'" plain>
            {{ value ? 'Postable' : 'Header' }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <AppButton
            v-if="canManage"
            size="sm"
            variant="ghost"
            @click="openEditAccount(row as unknown as AccountRecord)"
          >
            Ubah
          </AppButton>
        </template>
      </DataTable>
    </AppCard>

    <!-- Account Create / Edit Modal -->
    <AppModal
      v-if="canManage"
      v-model:open="accountModalOpen"
      :title="editingAccount ? `Ubah Akun ${editingAccount.code}` : 'Tambah Akun COA Baru'"
      subtitle="Atur hierarki dan sifat posting akun pada Bagan Akun organisasi."
    >
      <form id="coa-account-form" novalidate class="space-y-4" @submit.prevent="submitAccount">
        <div class="grid sm:grid-cols-2 gap-4">
          <AppField label="Kode Akun" required :error="accErrors.code">
            <template #default="{ id, describedBy, invalid }">
              <input
                :id="id"
                v-model="accForm.code"
                type="text"
                required
                :disabled="Boolean(editingAccount)"
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
                class="maarif-input font-mono-num disabled:opacity-60"
                placeholder="5110"
              />
            </template>
          </AppField>

          <AppField label="Akun Induk (Parent)">
            <template #default="{ id }">
              <select :id="id" v-model="accForm.parent_id" class="maarif-input">
                <option value="">Tanpa Induk (Root)</option>
                <option
                  v-for="parent in allAccounts.filter((a) => !a.is_postable && a.id !== editingAccount?.id)"
                  :key="parent.id"
                  :value="String(parent.id)"
                >
                  {{ parent.code }} - {{ parent.name }}
                </option>
              </select>
            </template>
          </AppField>
        </div>

        <AppField label="Nama Akun" required :error="accErrors.name">
          <template #default="{ id, describedBy, invalid }">
            <input :id="id" v-model="accForm.name" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" placeholder="Beban Operasional Kantor" />
          </template>
        </AppField>

        <div v-if="!editingAccount" class="grid sm:grid-cols-2 gap-4">
          <AppField label="Kelompok Akun" required>
            <template #default="{ id }">
              <select :id="id" v-model="accForm.account_type" class="maarif-input">
                <option value="asset">Aset</option>
                <option value="liability">Kewajiban</option>
                <option value="equity">Ekuitas</option>
                <option value="revenue">Pendapatan</option>
                <option value="expense">Beban</option>
              </select>
            </template>
          </AppField>

          <AppField label="Saldo Normal" required>
            <template #default="{ id }">
              <select :id="id" v-model="accForm.normal_balance" class="maarif-input">
                <option value="debit">Debit</option>
                <option value="credit">Kredit</option>
              </select>
            </template>
          </AppField>
        </div>

        <AppField label="Keterangan">
          <template #default="{ id }">
            <textarea :id="id" v-model="accForm.description" class="maarif-input" placeholder="Catatan penggunaan akun..." />
          </template>
        </AppField>

        <div class="flex flex-wrap gap-5">
          <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
            <input v-model="accForm.is_postable" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
            Akun dapat diposting langsung (Postable Leaf)
          </label>
          <label v-if="editingAccount" class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
            <input v-model="accForm.is_active" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
            Akun aktif
          </label>
        </div>
      </form>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton type="submit" form="coa-account-form" variant="primary" :loading="saveAccountMutation.isPending.value">
          {{ editingAccount ? 'Simpan Perubahan' : 'Simpan Akun' }}
        </AppButton>
      </template>
    </AppModal>

    <!-- Account Mappings Modal -->
    <AppModal
      v-model:open="mappingModalOpen"
      title="Pemetaan Akun Sistem (Account Mapping)"
      subtitle="Menghubungkan objek operasional (rekening bank, unapplied cash, ekuitas awal) ke akun COA postable."
      wide
    >
      <div class="space-y-4">
        <DataTable
          :columns="mappingColumns"
          :rows="(mappingsQuery.data.value ?? []) as unknown as Record<string, unknown>[]"
          label="Tabel pemetaan akun COA"
          empty-text="Belum ada mapping akun tersimpan."
        >
          <template #cell-account="{ row }">
            <span class="font-mono-num text-xs font-semibold text-[var(--ink)]">
              {{ (row as unknown as AccountMappingRecord).account?.code ?? '—' }}
            </span>
            <span class="text-xs text-[var(--ink-2)] ml-1.5">
              {{ (row as unknown as AccountMappingRecord).account?.name ?? '' }}
            </span>
          </template>
        </DataTable>

        <form v-if="canManage" class="maarif-card-sub p-4 space-y-3" novalidate @submit.prevent="submitMapping">
          <div class="text-xs font-bold text-[var(--ink)]">Tambah / Perbarui Mapping Akun</div>
          <div class="grid sm:grid-cols-3 gap-3">
            <AppField label="Tipe Mapping" required :error="mapErrors.mapping_type">
              <template #default="{ id, describedBy, invalid }">
                <input :id="id" v-model="mapForm.mapping_type" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input !min-h-[38px] !text-xs" placeholder="bank_account" />
              </template>
            </AppField>
            <AppField label="Kunci Mapping" required :error="mapErrors.mapping_key">
              <template #default="{ id, describedBy, invalid }">
                <input :id="id" v-model="mapForm.mapping_key" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input !min-h-[38px] !text-xs" placeholder="1" />
              </template>
            </AppField>
            <AppField label="Akun COA Postable" required :error="mapErrors.account_id">
              <template #default="{ id, describedBy, invalid }">
                <select :id="id" v-model="mapForm.account_id" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input !min-h-[38px] !text-xs">
                  <option value="">Pilih akun...</option>
                  <option v-for="acc in postableAccounts" :key="acc.id" :value="String(acc.id)">
                    {{ acc.code }} - {{ acc.name }}
                  </option>
                </select>
              </template>
            </AppField>
          </div>
          <div class="flex justify-end">
            <AppButton type="submit" size="sm" variant="primary" :loading="saveMappingMutation.isPending.value">
              Simpan Mapping
            </AppButton>
          </div>
        </form>
      </div>
    </AppModal>
  </div>
</template>
