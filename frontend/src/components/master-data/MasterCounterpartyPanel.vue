<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { Plus, RefreshCw, Search, Tag, Trash2 } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppModal from '@/components/ui/AppModal.vue';
import AppDrawer from '@/components/ui/AppDrawer.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import AppField from '@/components/ui/AppField.vue';
import {
  addCounterpartyAlias,
  createCounterparty,
  deleteCounterparty,
  fetchCounterparties,
  removeCounterpartyAlias,
  resolveCounterparty,
  updateCounterparty,
} from '@/services/masterDataApi';
import { extractApiError } from '@/services/api';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import type { CounterpartyRecord, CounterpartyRole } from '@/types/accounting';

const queryClient = useQueryClient();
const tenant = useTenantStore();
const notifications = useNotificationStore();
const { hasPermission } = usePermission();

const canManage = computed(() => hasPermission('master_data.manage'));
const roleFilter = ref<string>('all');
const searchQuery = ref('');

const cpQuery = useQuery({
  queryKey: computed(() => ['master-counterparties', tenant.activeOrganizationId, roleFilter.value, searchQuery.value]),
  queryFn: () =>
    fetchCounterparties({
      role: roleFilter.value === 'all' ? undefined : roleFilter.value,
      q: searchQuery.value.trim() || undefined,
    }),
});

const roleLabels: Record<CounterpartyRole, string> = {
  school: 'Madrasah / Sekolah',
  payer: 'Pembayar (Payer)',
  payee: 'Penerima (Payee)',
  donor: 'Donatur / Instansi',
  vendor: 'Vendor / Percetakan',
  bank: 'Bank',
  government: 'Pemerintah / Kemenag',
  internal: 'Internal',
};

const columns: TableColumn[] = [
  { key: 'code', label: 'Kode', mono: true },
  { key: 'name', label: 'Nama Counterparty / Madrasah' },
  { key: 'role', label: 'Peran' },
  { key: 'aliases', label: 'Alias Bank' },
  { key: 'is_active', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

// Create / Edit Modal
const modalOpen = ref(false);
const editingCp = ref<CounterpartyRecord | null>(null);
const form = reactive({
  role: 'school' as CounterpartyRole,
  name: '',
  code: '',
  phone: '',
  email: '',
  address: '',
  is_active: true,
});
const errors = reactive<Record<string, string>>({});

function openCreate() {
  editingCp.value = null;
  form.role = 'school';
  form.name = '';
  form.code = '';
  form.phone = '';
  form.email = '';
  form.address = '';
  form.is_active = true;
  Object.keys(errors).forEach((k) => delete errors[k]);
  modalOpen.value = true;
}

function openEdit(item: CounterpartyRecord) {
  editingCp.value = item;
  form.role = item.role;
  form.name = item.name;
  form.code = item.code ?? '';
  form.phone = item.phone ?? '';
  form.email = item.email ?? '';
  form.address = item.address ?? '';
  form.is_active = item.is_active;
  Object.keys(errors).forEach((k) => delete errors[k]);
  modalOpen.value = true;
}

const saveMutation = useMutation({
  mutationFn: async () => {
    const payload = {
      role: form.role,
      name: form.name.trim(),
      code: form.code.trim() || null,
      phone: form.phone.trim() || null,
      email: form.email.trim() || null,
      address: form.address.trim() || null,
      is_active: form.is_active,
    };
    if (editingCp.value) {
      return updateCounterparty(editingCp.value.id, payload);
    }
    return createCounterparty(payload);
  },
  onSuccess: async () => {
    modalOpen.value = false;
    notifications.push(
      editingCp.value ? 'Data counterparty berhasil diperbarui.' : 'Counterparty baru berhasil didaftarkan.',
      'good'
    );
    await queryClient.invalidateQueries({ queryKey: ['master-counterparties'] });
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
  if (!form.name.trim()) errors.name = 'Nama counterparty wajib diisi.';
  if (form.email.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email.trim())) {
    errors.email = 'Format email tidak sesuai (contoh: info@madrasah.sch.id).';
  }
  if (Object.keys(errors).length > 0) return;
  saveMutation.mutate();
}

// Delete
const deleteTarget = ref<CounterpartyRecord | null>(null);
const deleteConfirmOpen = ref(false);
const deleteMutation = useMutation({
  mutationFn: (id: number) => deleteCounterparty(id),
  onSuccess: async () => {
    deleteConfirmOpen.value = false;
    notifications.push('Counterparty berhasil dihapus.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['master-counterparties'] });
  },
  onError: (err) => {
    deleteConfirmOpen.value = false;
    notifications.push(extractApiError(err).message, 'bad');
  },
});

// Alias Drawer + Resolve Tester
const aliasDrawerOpen = ref(false);
const activeCpId = ref<number | null>(null);
const activeCp = computed(() => (cpQuery.data.value ?? []).find((c) => c.id === activeCpId.value) ?? null);
const newAliasName = ref('');
const newAliasError = ref('');

function openAliasDrawer(cp: CounterpartyRecord) {
  activeCpId.value = cp.id;
  newAliasName.value = '';
  newAliasError.value = '';
  aliasDrawerOpen.value = true;
}

const addAliasMutation = useMutation({
  mutationFn: ({ id, alias_name }: { id: number; alias_name: string }) =>
    addCounterpartyAlias(id, { alias_name, source: 'manual' }),
  onSuccess: async () => {
    newAliasName.value = '';
    notifications.push('Alias counterparty berhasil ditambahkan.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['master-counterparties'] });
  },
  onError: (err) => {
    newAliasError.value = extractApiError(err).message;
  },
});

const removeAliasMutation = useMutation({
  mutationFn: ({ cpId, aliasId }: { cpId: number; aliasId: number }) => removeCounterpartyAlias(cpId, aliasId),
  onSuccess: async () => {
    notifications.push('Alias dihapus.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['master-counterparties'] });
  },
  onError: (err) => notifications.push(extractApiError(err).message, 'bad'),
});

function submitAlias() {
  newAliasError.value = '';
  if (!newAliasName.value.trim()) {
    newAliasError.value = 'Nama alias mutasi bank wajib diisi.';
    return;
  }
  if (!activeCp.value) return;
  addAliasMutation.mutate({ id: activeCp.value.id, alias_name: newAliasName.value.trim() });
}

// Resolve Test Modal
const resolveInput = ref('');
const resolveResult = ref<string | null>(null);
const resolveMutation = useMutation({
  mutationFn: (name: string) => resolveCounterparty(name),
  onSuccess: (cp) => {
    resolveResult.value = `Cocok dengan: ${cp.name} (${cp.code ?? cp.role})`;
  },
  onError: (err) => {
    resolveResult.value = extractApiError(err).message;
  },
});
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div class="flex flex-wrap items-center gap-2.5">
          <label for="cp-search" class="visually-hidden">Cari counterparty atau alias</label>
          <input
            id="cp-search"
            v-model="searchQuery"
            type="search"
            placeholder="Cari madrasah, kode, atau alias..."
            class="maarif-input !min-h-[36px] !text-xs w-[230px]"
          />
          <label for="cp-role-filter" class="visually-hidden">Filter peran counterparty</label>
          <select id="cp-role-filter" v-model="roleFilter" class="maarif-input !min-h-[36px] !text-xs w-[160px]">
            <option value="all">Semua Peran</option>
            <option value="school">Madrasah / Sekolah</option>
            <option value="donor">Donatur</option>
            <option value="vendor">Vendor</option>
            <option value="bank">Bank</option>
            <option value="internal">Internal</option>
            <option value="other">Lainnya</option>
          </select>
        </div>

        <div class="flex items-center gap-2">
          <AppButton size="sm" variant="secondary" :loading="cpQuery.isFetching.value" @click="cpQuery.refetch()">
            <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
            Segarkan
          </AppButton>
          <AppButton v-if="canManage" size="sm" variant="primary" @click="openCreate">
            <Plus class="w-3.5 h-3.5" aria-hidden="true" />
            Tambah Madrasah / Counterparty
          </AppButton>
        </div>
      </div>

      <!-- Quick Counterparty Resolution Tester -->
      <div class="maarif-card-sub p-3 mb-4 flex flex-wrap items-center gap-2.5">
        <Search class="w-4 h-4 text-[var(--muted)] shrink-0" aria-hidden="true" />
        <label for="cp-resolve-test" class="visually-hidden">Uji resolusi string mutasi bank</label>
        <input
          id="cp-resolve-test"
          v-model="resolveInput"
          type="text"
          class="maarif-input !min-h-[34px] !text-xs flex-1 min-w-[220px]"
          placeholder="Uji teks uraian bank (contoh: SETORAN MI DARWATA SINDANGBARANG)..."
        />
        <AppButton
          size="sm"
          variant="secondary"
          :loading="resolveMutation.isPending.value"
          @click="resolveInput.trim() && resolveMutation.mutate(resolveInput.trim())"
        >
          Uji Resolusi
        </AppButton>
        <span v-if="resolveResult" class="text-xs font-semibold text-[var(--accent-text)]">
          {{ resolveResult }}
        </span>
      </div>

      <div v-if="cpQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
        {{ extractApiError(cpQuery.error.value).message }}
      </div>

      <div v-else-if="cpQuery.isLoading.value" class="h-44 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

      <DataTable
        v-else
        :columns="columns"
        :rows="(cpQuery.data.value ?? []) as unknown as Record<string, unknown>[]"
        label="Tabel daftar madrasah dan counterparty"
        empty-text="Belum ada data madrasah atau counterparty sesuai filter."
      >
        <template #cell-role="{ value }">
          <span>{{ roleLabels[value as CounterpartyRole] ?? String(value) }}</span>
        </template>
        <template #cell-aliases="{ row }">
          <AppButton size="sm" variant="ghost" @click="openAliasDrawer(row as unknown as CounterpartyRecord)">
            <Tag class="w-3.5 h-3.5" aria-hidden="true" />
            {{ (row as unknown as CounterpartyRecord).aliases?.length ?? 0 }} Alias
          </AppButton>
        </template>
        <template #cell-is_active="{ value }">
          <StatusPill :tone="value ? 'good' : 'neutral'">{{ value ? 'Aktif' : 'Nonaktif' }}</StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <div v-if="canManage" class="inline-flex items-center justify-end gap-1.5">
            <AppButton size="sm" variant="ghost" @click="openEdit(row as unknown as CounterpartyRecord)">Ubah</AppButton>
            <AppButton
              size="sm"
              variant="danger"
              :aria-label="`Hapus ${(row as unknown as CounterpartyRecord).name}`"
              @click="
                deleteTarget = row as unknown as CounterpartyRecord;
                deleteConfirmOpen = true;
              "
            >
              <Trash2 class="w-3.5 h-3.5" aria-hidden="true" />
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppModal
      v-model:open="modalOpen"
      :title="editingCp ? 'Ubah Data Counterparty' : 'Tambah Madrasah / Counterparty'"
      subtitle="Data pihak ketiga untuk penagihan piutang dan resolusi otomatis mutasi rekening koran."
    >
      <form id="counterparty-form" novalidate class="space-y-4" @submit.prevent="submitForm">
        <div class="grid sm:grid-cols-2 gap-4">
          <AppField label="Peran" required>
            <template #default="{ id }">
              <select :id="id" v-model="form.role" class="maarif-input">
                <option value="school">Madrasah / Sekolah</option>
                <option value="payer">Pembayar (Payer)</option>
                <option value="payee">Penerima (Payee)</option>
                <option value="vendor">Vendor / Percetakan</option>
                <option value="donor">Donatur / Instansi</option>
                <option value="bank">Bank</option>
                <option value="government">Pemerintah / Kemenag</option>
                <option value="internal">Internal</option>
              </select>
            </template>
          </AppField>
          <AppField label="Kode Referensi">
            <template #default="{ id }">
              <input :id="id" v-model="form.code" type="text" class="maarif-input font-mono-num" placeholder="MI-DARWATA-01" />
            </template>
          </AppField>
        </div>

        <AppField label="Nama Resmi" required :error="errors.name">
          <template #default="{ id, describedBy, invalid }">
            <input :id="id" v-model="form.name" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" placeholder="MI Darwata Sindangbarang" />
          </template>
        </AppField>

        <div class="grid sm:grid-cols-2 gap-4">
          <AppField label="Telepon / WhatsApp">
            <template #default="{ id }">
              <input :id="id" v-model="form.phone" type="tel" inputmode="tel" class="maarif-input" placeholder="081234567890" />
            </template>
          </AppField>
          <AppField label="Email" :error="errors.email">
            <template #default="{ id, describedBy, invalid }">
              <input :id="id" v-model="form.email" type="email" :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" placeholder="admin@madrasah.sch.id" />
            </template>
          </AppField>
        </div>

        <AppField label="Alamat">
          <template #default="{ id }">
            <textarea :id="id" v-model="form.address" class="maarif-input" placeholder="Kecamatan Karangpucung, Kabupaten Cilacap" />
          </template>
        </AppField>

        <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
          <input v-model="form.is_active" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
          Aktif
        </label>
      </form>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton type="submit" form="counterparty-form" variant="primary" :loading="saveMutation.isPending.value">
          Simpan Counterparty
        </AppButton>
      </template>
    </AppModal>

    <!-- Alias Management Drawer -->
    <AppDrawer
      v-model:open="aliasDrawerOpen"
      :title="`Alias Mutasi: ${activeCp?.name ?? ''}`"
      subtitle="Daftar variasi penulisan nama pada rekening koran BRI agar pencocokan otomatis akurat."
    >
      <div v-if="activeCp" class="space-y-4">
        <form v-if="canManage" class="maarif-card-sub p-4 space-y-3" novalidate @submit.prevent="submitAlias">
          <AppField label="Tambah Alias Baru" required hint="Misal: MI DARWATA SDB" :error="newAliasError">
            <template #default="{ id, describedBy, invalid }">
              <input :id="id" v-model="newAliasName" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" placeholder="Nama alias di rekening koran" />
            </template>
          </AppField>
          <div class="flex justify-end">
            <AppButton type="submit" size="sm" variant="primary" :loading="addAliasMutation.isPending.value">
              <Plus class="w-3.5 h-3.5" aria-hidden="true" />
              Tambah Alias
            </AppButton>
          </div>
        </form>

        <div v-if="!activeCp.aliases || activeCp.aliases.length === 0" class="py-6 text-center text-sm text-[var(--muted)]">
          Belum ada alias terdaftar untuk counterparty ini.
        </div>

        <ul v-else class="space-y-2">
          <li
            v-for="alias in activeCp.aliases"
            :key="alias.id"
            class="flex items-center justify-between gap-2 px-3.5 py-2.5 rounded-xl bg-[var(--card-2)] border border-[var(--line)]"
          >
            <div class="min-w-0">
              <div class="text-sm font-semibold text-[var(--ink)] truncate">{{ alias.alias_name }}</div>
              <div class="text-xs text-[var(--muted)]">Sumber: {{ alias.source }}</div>
            </div>
            <AppButton
              v-if="canManage"
              size="sm"
              variant="ghost"
              :aria-label="`Hapus alias ${alias.alias_name}`"
              @click="removeAliasMutation.mutate({ cpId: activeCp.id, aliasId: alias.id })"
            >
              <Trash2 class="w-3.5 h-3.5 text-[var(--bad)]" aria-hidden="true" />
            </AppButton>
          </li>
        </ul>
      </div>
    </AppDrawer>

    <ConfirmDialog
      v-model:open="deleteConfirmOpen"
      title="Hapus Counterparty"
      :message="`Yakin ingin menghapus ${deleteTarget?.name ?? ''}?`"
      confirm-label="Hapus Counterparty"
      variant="danger"
      :loading="deleteMutation.isPending.value"
      @confirm="deleteTarget && deleteMutation.mutate(deleteTarget.id)"
    />
  </div>
</template>
