<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { Plus, RefreshCw, Trash2 } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import AppField from '@/components/ui/AppField.vue';
import {
  createTransactionCategory,
  deleteTransactionCategory,
  fetchAccounts,
  fetchTransactionCategories,
  updateTransactionCategory,
} from '@/services/masterDataApi';
import { extractApiError } from '@/services/api';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import type { TransactionCategoryRecord, TransactionDirection } from '@/types/accounting';

const queryClient = useQueryClient();
const tenant = useTenantStore();
const notifications = useNotificationStore();
const { hasAnyPermission, hasPermission } = usePermission();

const canManage = computed(() => hasPermission('master_data.manage'));
const canViewCoa = computed(() => hasAnyPermission(['coa.view', 'coa.manage']));
const directionFilter = ref('ALL');

const catQuery = useQuery({
  queryKey: computed(() => ['master-categories', tenant.activeOrganizationId, directionFilter.value]),
  queryFn: () =>
    fetchTransactionCategories({
      direction: directionFilter.value === 'ALL' ? undefined : directionFilter.value,
    }),
});

const coaQuery = useQuery({
  queryKey: computed(() => ['coa-postable-cat', tenant.activeOrganizationId]),
  queryFn: () => fetchAccounts({ is_postable: true }),
  enabled: canViewCoa,
});

const columns: TableColumn[] = [
  { key: 'code', label: 'Kode', mono: true },
  { key: 'name', label: 'Nama Kategori' },
  { key: 'direction', label: 'Arah Arus' },
  { key: 'default_debit', label: 'Akun Debit Jurnal' },
  { key: 'default_credit', label: 'Akun Kredit Jurnal' },
  { key: 'is_active', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const modalOpen = ref(false);
const editingCat = ref<TransactionCategoryRecord | null>(null);
const form = reactive({
  code: '',
  name: '',
  direction: 'IN' as TransactionDirection,
  default_debit_account_id: '',
  default_credit_account_id: '',
  description: '',
  is_active: true,
});
const errors = reactive<Record<string, string>>({});

function openCreate() {
  editingCat.value = null;
  form.code = '';
  form.name = '';
  form.direction = 'IN';
  form.default_debit_account_id = '';
  form.default_credit_account_id = '';
  form.description = '';
  form.is_active = true;
  Object.keys(errors).forEach((k) => delete errors[k]);
  modalOpen.value = true;
}

function openEdit(item: TransactionCategoryRecord) {
  editingCat.value = item;
  form.code = item.code;
  form.name = item.name;
  form.direction = item.direction;
  form.default_debit_account_id = item.default_debit_account_id ? String(item.default_debit_account_id) : '';
  form.default_credit_account_id = item.default_credit_account_id ? String(item.default_credit_account_id) : '';
  form.description = item.description ?? '';
  form.is_active = item.is_active;
  Object.keys(errors).forEach((k) => delete errors[k]);
  modalOpen.value = true;
}

const saveMutation = useMutation({
  mutationFn: async () => {
    const payload = {
      code: form.code.trim(),
      name: form.name.trim(),
      direction: form.direction,
      default_debit_account_id: form.default_debit_account_id ? Number(form.default_debit_account_id) : null,
      default_credit_account_id: form.default_credit_account_id ? Number(form.default_credit_account_id) : null,
      description: form.description.trim() || null,
      is_active: form.is_active,
    };
    if (editingCat.value) {
      return updateTransactionCategory(editingCat.value.id, payload);
    }
    return createTransactionCategory(payload);
  },
  onSuccess: async () => {
    modalOpen.value = false;
    notifications.push(
      editingCat.value ? 'Kategori transaksi diperbarui.' : 'Kategori transaksi baru dibuat.',
      'good'
    );
    await queryClient.invalidateQueries({ queryKey: ['master-categories'] });
  },
  onError: (err) => {
    const info = extractApiError(err);
    if (info.fieldErrors) {
      for (const [k, msgs] of Object.entries(info.fieldErrors)) {
        errors[k] = msgs[0] ?? info.message;
      }
    }
    notifications.push(info.message, 'bad');
  },
});

function submitForm() {
  Object.keys(errors).forEach((k) => delete errors[k]);
  if (!form.code.trim()) errors.code = 'Kode kategori wajib diisi.';
  if (!form.name.trim()) errors.name = 'Nama kategori wajib diisi.';
  if (Object.keys(errors).length > 0) return;
  saveMutation.mutate();
}

const deleteTarget = ref<TransactionCategoryRecord | null>(null);
const deleteConfirmOpen = ref(false);
const deleteMutation = useMutation({
  mutationFn: (id: number) => deleteTransactionCategory(id),
  onSuccess: async () => {
    deleteConfirmOpen.value = false;
    notifications.push('Kategori transaksi dihapus.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['master-categories'] });
  },
  onError: (err) => {
    deleteConfirmOpen.value = false;
    notifications.push(extractApiError(err).message, 'bad');
  },
});
</script>

<template>
  <AppCard>
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
      <SegmentedControl
        v-model="directionFilter"
        aria-label="Filter arah transaksi kategori"
        :options="[
          { value: 'ALL', label: 'Semua' },
          { value: 'IN', label: 'Masuk (Kredit Bank)' },
          { value: 'OUT', label: 'Keluar (Debet Bank)' },
          { value: 'TRANSFER', label: 'Transfer' },
        ]"
      />
      <div class="flex items-center gap-2">
        <AppButton size="sm" variant="secondary" :loading="catQuery.isFetching.value" @click="catQuery.refetch()">
          <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
          Segarkan
        </AppButton>
        <AppButton v-if="canManage" size="sm" variant="primary" @click="openCreate">
          <Plus class="w-3.5 h-3.5" aria-hidden="true" />
          Tambah Kategori
        </AppButton>
      </div>
    </div>

    <div v-if="catQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
      {{ extractApiError(catQuery.error.value).message }}
    </div>

    <div v-else-if="catQuery.isLoading.value" class="h-44 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

    <DataTable
      v-else
      :columns="columns"
      :rows="(catQuery.data.value ?? []) as unknown as Record<string, unknown>[]"
      label="Tabel kategori transaksi"
      empty-text="Belum ada kategori transaksi pada arah yang dipilih."
    >
      <template #cell-direction="{ value }">
        <StatusPill :tone="value === 'IN' ? 'good' : value === 'OUT' ? 'info' : 'gold'" plain>
          {{ value === 'IN' ? 'Kredit Bank (Masuk)' : value === 'OUT' ? 'Debet Bank (Keluar)' : 'Transfer' }}
        </StatusPill>
      </template>
      <template #cell-default_debit="{ row }">
        <span class="text-xs font-mono-num text-[var(--debit-text)]">
          {{ (row as unknown as TransactionCategoryRecord).debit_account ? `${(row as unknown as TransactionCategoryRecord).debit_account?.code} - ${(row as unknown as TransactionCategoryRecord).debit_account?.name}` : '—' }}
        </span>
      </template>
      <template #cell-default_credit="{ row }">
        <span class="text-xs font-mono-num text-[var(--credit-text)]">
          {{ (row as unknown as TransactionCategoryRecord).credit_account ? `${(row as unknown as TransactionCategoryRecord).credit_account?.code} - ${(row as unknown as TransactionCategoryRecord).credit_account?.name}` : '—' }}
        </span>
      </template>
      <template #cell-is_active="{ value }">
        <StatusPill :tone="value ? 'good' : 'neutral'">{{ value ? 'Aktif' : 'Nonaktif' }}</StatusPill>
      </template>
      <template #cell-actions="{ row }">
        <div v-if="canManage" class="inline-flex items-center justify-end gap-1.5">
          <AppButton size="sm" variant="ghost" @click="openEdit(row as unknown as TransactionCategoryRecord)">Ubah</AppButton>
          <AppButton
            size="sm"
            variant="danger"
            :aria-label="`Hapus kategori ${(row as unknown as TransactionCategoryRecord).name}`"
            @click="
              deleteTarget = row as unknown as TransactionCategoryRecord;
              deleteConfirmOpen = true;
            "
          >
            <Trash2 class="w-3.5 h-3.5" aria-hidden="true" />
          </AppButton>
        </div>
      </template>
    </DataTable>

    <AppModal
      v-model:open="modalOpen"
      :title="editingCat ? 'Ubah Kategori Transaksi' : 'Tambah Kategori Transaksi'"
      subtitle="Menentukan akun Debit Jurnal dan Kredit Jurnal bawaan saat klasifikasi mutasi."
    >
      <form id="category-form" novalidate class="space-y-4" @submit.prevent="submitForm">
        <div class="grid sm:grid-cols-2 gap-4">
          <AppField label="Kode Kategori" required :error="errors.code">
            <template #default="{ id, describedBy, invalid }">
              <input :id="id" v-model="form.code" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input font-mono-num" placeholder="IN-BOS" />
            </template>
          </AppField>
          <AppField label="Arah Mutasi Bank" required>
            <template #default="{ id }">
              <select :id="id" v-model="form.direction" class="maarif-input">
                <option value="IN">IN (Kredit Bank / Masuk)</option>
                <option value="OUT">OUT (Debet Bank / Keluar)</option>
                <option value="TRANSFER">TRANSFER</option>
              </select>
            </template>
          </AppField>
        </div>

        <AppField label="Nama Kategori" required :error="errors.name">
          <template #default="{ id, describedBy, invalid }">
            <input :id="id" v-model="form.name" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" placeholder="Penerimaan Dana BOS" />
          </template>
        </AppField>

        <div v-if="canViewCoa" class="grid sm:grid-cols-2 gap-4">
          <AppField label="Default Akun Debit Jurnal">
            <template #default="{ id }">
              <select :id="id" v-model="form.default_debit_account_id" class="maarif-input">
                <option value="">Tidak ditentukan</option>
                <option v-for="acc in coaQuery.data.value ?? []" :key="acc.id" :value="String(acc.id)">
                  {{ acc.code }} - {{ acc.name }}
                </option>
              </select>
            </template>
          </AppField>
          <AppField label="Default Akun Kredit Jurnal">
            <template #default="{ id }">
              <select :id="id" v-model="form.default_credit_account_id" class="maarif-input">
                <option value="">Tidak ditentukan</option>
                <option v-for="acc in coaQuery.data.value ?? []" :key="acc.id" :value="String(acc.id)">
                  {{ acc.code }} - {{ acc.name }}
                </option>
              </select>
            </template>
          </AppField>
        </div>

        <AppField label="Keterangan">
          <template #default="{ id }">
            <textarea :id="id" v-model="form.description" class="maarif-input" />
          </template>
        </AppField>

        <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
          <input v-model="form.is_active" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
          Kategori aktif
        </label>
      </form>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton type="submit" form="category-form" variant="primary" :loading="saveMutation.isPending.value">
          Simpan Kategori
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      v-model:open="deleteConfirmOpen"
      title="Hapus Kategori Transaksi"
      :message="`Yakin ingin menghapus kategori ${deleteTarget?.name ?? ''}?`"
      confirm-label="Hapus Kategori"
      variant="danger"
      :loading="deleteMutation.isPending.value"
      @confirm="deleteTarget && deleteMutation.mutate(deleteTarget.id)"
    />
  </AppCard>
</template>
