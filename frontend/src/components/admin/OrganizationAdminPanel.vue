<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { Edit3, Plus, RefreshCw } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { usePermission } from '@/composables/usePermission';
import {
  createAdminOrganization,
  fetchAdminOrganizations,
  updateAdminOrganization,
} from '@/services/adminApi';
import { extractApiError } from '@/services/api';
import { useNotificationStore } from '@/stores/notificationStore';
import type { OrganizationAdminRecord } from '@/types/admin';

const notify = useNotificationStore();
const { isSuperAdmin, hasPermission } = usePermission();

const loading = ref(false);
const organizations = ref<OrganizationAdminRecord[]>([]);
const modalOpen = ref(false);
const editingOrg = ref<OrganizationAdminRecord | null>(null);
const submitting = ref(false);
const formError = ref<string | null>(null);

const form = reactive({
  code: '',
  name: '',
  type: 'pcnu',
  address: '',
  phone: '',
  email: '',
  npwp: '',
  is_active: true,
});

const canUpdateAny = computed(() => isSuperAdmin.value || hasPermission('organization.update'));

const columns: TableColumn[] = [
  { key: 'code', label: 'Kode & Nama Organisasi' },
  { key: 'type', label: 'Jenis' },
  { key: 'contact', label: 'Kontak & NPWP' },
  { key: 'is_active', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asOrg(row: Record<string, unknown>): OrganizationAdminRecord {
  return row as unknown as OrganizationAdminRecord;
}

async function loadData() {
  loading.value = true;
  try {
    organizations.value = await fetchAdminOrganizations();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

function openCreate() {
  editingOrg.value = null;
  form.code = '';
  form.name = '';
  form.type = 'madrasah';
  form.address = '';
  form.phone = '';
  form.email = '';
  form.npwp = '';
  form.is_active = true;
  formError.value = null;
  modalOpen.value = true;
}

function openEdit(org: OrganizationAdminRecord) {
  editingOrg.value = org;
  form.code = org.code;
  form.name = org.name;
  form.type = org.type ?? 'lp_maarif';
  form.address = org.address ?? '';
  form.phone = org.phone ?? '';
  form.email = org.email ?? '';
  form.npwp = org.npwp ?? '';
  form.is_active = org.is_active ?? true;
  formError.value = null;
  modalOpen.value = true;
}

async function submitForm() {
  formError.value = null;
  if (!form.code.trim() || !form.name.trim()) {
    formError.value = 'Kode dan nama organisasi wajib diisi.';
    return;
  }
  submitting.value = true;
  try {
    if (editingOrg.value) {
      const res = await updateAdminOrganization(editingOrg.value.id, {
        name: form.name.trim(),
        type: form.type,
        address: form.address.trim() || null,
        phone: form.phone.trim() || null,
        email: form.email.trim() || null,
        npwp: form.npwp.trim() || null,
        is_active: form.is_active,
      });
      notify.push(res.message, 'good');
    } else {
      const res = await createAdminOrganization({
        code: form.code.trim(),
        name: form.name.trim(),
        type: form.type,
        address: form.address.trim() || null,
        phone: form.phone.trim() || null,
        email: form.email.trim() || null,
        npwp: form.npwp.trim() || null,
        is_active: form.is_active,
      });
      notify.push(res.message, 'good');
    }
    modalOpen.value = false;
    await loadData();
  } catch (err) {
    formError.value = extractApiError(err).message;
  } finally {
    submitting.value = false;
  }
}

onMounted(() => {
  loadData();
});
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Profil Organisasi &amp; Tenant</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Daftar entitas organisasi aktif (LP Ma'arif PCNU Cilacap dan unit tenant).
          </p>
        </div>
        <div class="flex flex-wrap gap-2">
          <AppButton v-if="isSuperAdmin" variant="primary" size="sm" @click="openCreate">
            <Plus :size="15" />
            Tambah Organisasi
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="columns"
        :rows="organizations as unknown as Record<string, unknown>[]"
        label="Daftar organisasi tenant"
        empty-text="Belum ada organisasi ditemukan."
      >
        <template #cell-code="{ row }">
          <div class="text-xs">
            <p class="font-mono-num font-semibold text-[var(--ink)]">{{ asOrg(row).code }}</p>
            <p class="text-[var(--ink-2)]">{{ asOrg(row).name }}</p>
          </div>
        </template>
        <template #cell-contact="{ row }">
          <div class="text-xs">
            <p>{{ asOrg(row).email ?? '-' }}</p>
            <p class="text-[var(--muted)]">{{ asOrg(row).npwp ?? '-' }}</p>
          </div>
        </template>
        <template #cell-is_active="{ row }">
          <StatusPill :tone="asOrg(row).is_active !== false ? 'good' : 'bad'">
            {{ asOrg(row).is_active !== false ? 'Aktif' : 'Nonaktif' }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <AppButton v-if="canUpdateAny" variant="secondary" size="sm" @click="openEdit(asOrg(row))">
            <Edit3 :size="14" />
            Ubah
          </AppButton>
        </template>
      </DataTable>
    </AppCard>

    <AppModal
      :open="modalOpen"
      :title="editingOrg ? `Ubah Organisasi: ${editingOrg.code}` : 'Tambah Organisasi Baru'"
      @close="modalOpen = false"
    >
      <div class="space-y-3.5">
        <div v-if="formError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ formError }}
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Kode Organisasi" required>
            <input :id="id" v-model="form.code" type="text" class="maarif-input" :disabled="Boolean(editingOrg)" />
          </AppField>
          <AppField v-slot="{ id }" label="Nama Organisasi" required>
            <input :id="id" v-model="form.name" type="text" class="maarif-input" />
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Jenis Entitas">
            <input :id="id" v-model="form.type" type="text" class="maarif-input" />
          </AppField>
          <AppField v-slot="{ id }" label="NPWP">
            <input :id="id" v-model="form.npwp" type="text" class="maarif-input" />
          </AppField>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Email">
            <input :id="id" v-model="form.email" type="email" class="maarif-input" />
          </AppField>
          <AppField v-slot="{ id }" label="Telepon">
            <input :id="id" v-model="form.phone" type="text" class="maarif-input" />
          </AppField>
        </div>
        <AppField v-slot="{ id }" label="Alamat">
          <textarea :id="id" v-model="form.address" rows="2" class="maarif-input" />
        </AppField>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="submitting" @click="submitForm">Simpan</AppButton>
      </template>
    </AppModal>
  </div>
</template>
