<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { Plus, RefreshCw, Trash2 } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import AppField from '@/components/ui/AppField.vue';
import {
  createBankAccount,
  deleteBankAccount,
  fetchAccounts,
  fetchBankAccounts,
  updateBankAccount,
} from '@/services/masterDataApi';
import { extractApiError } from '@/services/api';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import type { BankAccountRecord, BankAccountType } from '@/types/accounting';

const queryClient = useQueryClient();
const tenant = useTenantStore();
const notifications = useNotificationStore();
const { hasAnyPermission } = usePermission();

const canManage = computed(() => hasAnyPermission(['bank.manage', 'master_data.manage']));
const canViewCoa = computed(() => hasAnyPermission(['coa.view', 'coa.manage']));

const banksQuery = useQuery({
  queryKey: computed(() => ['master-bank-accounts', tenant.activeOrganizationId]),
  queryFn: () => fetchBankAccounts(),
});

const coaQuery = useQuery({
  queryKey: computed(() => ['coa-postable-asset', tenant.activeOrganizationId]),
  queryFn: () => fetchAccounts({ account_type: 'asset', is_postable: true }),
  enabled: canViewCoa,
});

const columns: TableColumn[] = [
  { key: 'bank_name', label: 'Nama Bank' },
  { key: 'account_number', label: 'No. Rekening', mono: true },
  { key: 'account_name', label: 'Atas Nama' },
  { key: 'type', label: 'Tipe' },
  { key: 'coa', label: 'Akun COA', mono: true },
  { key: 'is_active', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const modalOpen = ref(false);
const editingBank = ref<BankAccountRecord | null>(null);
const form = reactive({
  bank_name: '',
  account_number: '',
  account_name: '',
  branch: '',
  type: 'giro' as BankAccountType,
  account_id: '',
  is_active: true,
});
const errors = reactive<Record<string, string>>({});

function openCreate() {
  editingBank.value = null;
  form.bank_name = '';
  form.account_number = '';
  form.account_name = '';
  form.branch = '';
  form.type = 'giro';
  form.account_id = '';
  form.is_active = true;
  Object.keys(errors).forEach((k) => delete errors[k]);
  modalOpen.value = true;
}

function openEdit(item: BankAccountRecord) {
  editingBank.value = item;
  form.bank_name = item.bank_name;
  form.account_number = item.account_number;
  form.account_name = item.account_name;
  form.branch = item.branch ?? '';
  form.type = item.type;
  form.account_id = item.account_id ? String(item.account_id) : '';
  form.is_active = item.is_active;
  Object.keys(errors).forEach((k) => delete errors[k]);
  modalOpen.value = true;
}

const saveMutation = useMutation({
  mutationFn: async () => {
    const payload = {
      bank_name: form.bank_name.trim(),
      account_number: form.account_number.trim(),
      account_name: form.account_name.trim(),
      branch: form.branch.trim() || null,
      type: form.type,
      account_id: form.account_id ? Number(form.account_id) : null,
      is_active: form.is_active,
    };
    if (editingBank.value) {
      return updateBankAccount(editingBank.value.id, payload);
    }
    return createBankAccount(payload);
  },
  onSuccess: async () => {
    modalOpen.value = false;
    notifications.push(
      editingBank.value ? 'Rekening bank berhasil diperbarui.' : 'Rekening bank baru berhasil didaftarkan.',
      'good'
    );
    await queryClient.invalidateQueries({ queryKey: ['master-bank-accounts'] });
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
  if (!form.bank_name.trim()) errors.bank_name = 'Nama bank wajib diisi.';
  if (!form.account_number.trim()) errors.account_number = 'Nomor rekening wajib diisi.';
  if (!form.account_name.trim()) errors.account_name = 'Nama pemilik rekening wajib diisi.';
  if (Object.keys(errors).length > 0) return;
  saveMutation.mutate();
}

const deleteTarget = ref<BankAccountRecord | null>(null);
const deleteConfirmOpen = ref(false);

const deleteMutation = useMutation({
  mutationFn: (id: number) => deleteBankAccount(id),
  onSuccess: async () => {
    deleteConfirmOpen.value = false;
    notifications.push('Rekening bank berhasil dihapus.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['master-bank-accounts'] });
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
      <div>
        <h2 class="text-base font-semibold text-[var(--ink)]">Rekening Bank &amp; Kas</h2>
        <p class="text-xs text-[var(--muted)]">
          Pengelolaan rekening BRI dan kas tunai. Saldo awal rekening dicatat melalui menu Periode &amp; Saldo Awal.
        </p>
      </div>
      <div class="flex items-center gap-2">
        <AppButton size="sm" variant="secondary" :loading="banksQuery.isFetching.value" @click="banksQuery.refetch()">
          <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
          Segarkan
        </AppButton>
        <AppButton v-if="canManage" size="sm" variant="primary" @click="openCreate">
          <Plus class="w-3.5 h-3.5" aria-hidden="true" />
          Tambah Rekening
        </AppButton>
      </div>
    </div>

    <div v-if="banksQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
      {{ extractApiError(banksQuery.error.value).message }}
    </div>

    <div v-else-if="banksQuery.isLoading.value" class="h-44 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

    <DataTable
      v-else
      :columns="columns"
      :rows="(banksQuery.data.value ?? []) as unknown as Record<string, unknown>[]"
      label="Tabel rekening bank organisasi"
      empty-text="Belum ada rekening bank terdaftar."
    >
      <template #cell-type="{ value }">
        <span class="uppercase text-xs font-semibold text-[var(--ink-2)]">{{ String(value) }}</span>
      </template>
      <template #cell-coa="{ row }">
        <span class="text-xs font-mono-num">
          {{ (row as unknown as BankAccountRecord).account ? `${(row as unknown as BankAccountRecord).account?.code} - ${(row as unknown as BankAccountRecord).account?.name}` : 'Belum terhubung' }}
        </span>
      </template>
      <template #cell-is_active="{ value }">
        <StatusPill :tone="value ? 'good' : 'neutral'">{{ value ? 'Aktif' : 'Nonaktif' }}</StatusPill>
      </template>
      <template #cell-actions="{ row }">
        <div v-if="canManage" class="inline-flex items-center justify-end gap-1.5">
          <AppButton size="sm" variant="ghost" @click="openEdit(row as unknown as BankAccountRecord)">
            Ubah
          </AppButton>
          <AppButton
            size="sm"
            variant="danger"
            :aria-label="`Hapus rekening ${(row as unknown as BankAccountRecord).account_number}`"
            @click="
              deleteTarget = row as unknown as BankAccountRecord;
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
      :title="editingBank ? 'Ubah Rekening Bank' : 'Daftarkan Rekening Bank Baru'"
      subtitle="Saldo awal tidak diisi di sini melainkan melalui Jurnal Saldo Awal agar buku besar tetap seimbang."
    >
      <form id="bank-account-form" novalidate class="space-y-4" @submit.prevent="submitForm">
        <div class="grid sm:grid-cols-2 gap-4">
          <AppField label="Nama Bank" required :error="errors.bank_name">
            <template #default="{ id, describedBy, invalid }">
              <input :id="id" v-model="form.bank_name" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" placeholder="Bank BRI" />
            </template>
          </AppField>
          <AppField label="Tipe Rekening" required>
            <template #default="{ id }">
              <select :id="id" v-model="form.type" class="maarif-input">
                <option value="giro">Giro</option>
                <option value="savings">Tabungan (Savings)</option>
                <option value="current">Current</option>
                <option value="cash">Kas Tunai</option>
              </select>
            </template>
          </AppField>
        </div>

        <AppField label="Nomor Rekening" required :error="errors.account_number">
          <template #default="{ id, describedBy, invalid }">
            <input :id="id" v-model="form.account_number" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input font-mono-num" placeholder="0106-01-000308-30-8" />
          </template>
        </AppField>

        <AppField label="Atas Nama Rekening" required :error="errors.account_name">
          <template #default="{ id, describedBy, invalid }">
            <input :id="id" v-model="form.account_name" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" placeholder="LP Maarif NU PCNU Cilacap" />
          </template>
        </AppField>

        <div class="grid sm:grid-cols-2 gap-4">
          <AppField label="Cabang Bank">
            <template #default="{ id }">
              <input :id="id" v-model="form.branch" type="text" class="maarif-input" placeholder="KC Cilacap" />
            </template>
          </AppField>
          <AppField v-if="canViewCoa" label="Akun COA Aset Terhubung">
            <template #default="{ id }">
              <select :id="id" v-model="form.account_id" class="maarif-input">
                <option value="">Otomatis / Belum dipilih</option>
                <option v-for="acc in coaQuery.data.value ?? []" :key="acc.id" :value="String(acc.id)">
                  {{ acc.code }} - {{ acc.name }}
                </option>
              </select>
            </template>
          </AppField>
        </div>

        <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
          <input v-model="form.is_active" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
          Rekening aktif digunakan
        </label>
      </form>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton type="submit" form="bank-account-form" variant="primary" :loading="saveMutation.isPending.value">
          Simpan Rekening
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      v-model:open="deleteConfirmOpen"
      title="Hapus Rekening Bank"
      :message="`Yakin ingin menghapus rekening ${deleteTarget?.bank_name ?? ''} (${deleteTarget?.account_number ?? ''})?`"
      confirm-label="Hapus Rekening"
      variant="danger"
      :loading="deleteMutation.isPending.value"
      @confirm="deleteTarget && deleteMutation.mutate(deleteTarget.id)"
    />
  </AppCard>
</template>
