<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { Edit3, Plus, RefreshCw, Trash2 } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { usePermission } from '@/composables/usePermission';
import {
  createAdminUser,
  deleteAdminUser,
  fetchAdminOrganizations,
  fetchAdminUsers,
  updateAdminUser,
} from '@/services/adminApi';
import { extractApiError } from '@/services/api';
import { useAuthStore } from '@/stores/authStore';
import { useNotificationStore } from '@/stores/notificationStore';
import {
  CANONICAL_ROLE_OPTIONS,
  type AdminUserRecord,
  type OrganizationAdminRecord,
} from '@/types/admin';

const auth = useAuthStore();
const notify = useNotificationStore();
const { hasPermission, hasAnyPermission, isSuperAdmin } = usePermission();

const loading = ref(false);
const users = ref<AdminUserRecord[]>([]);
const organizations = ref<OrganizationAdminRecord[]>([]);

const modalOpen = ref(false);
const editingUser = ref<AdminUserRecord | null>(null);
const submitting = ref(false);
const formError = ref<string | null>(null);
const form = reactive({
  organization_id: null as number | null,
  name: '',
  email: '',
  password: '',
  phone: '',
  is_active: true,
  roles: ['ACCOUNTING_OPERATOR'] as string[],
});

const deleteOpen = ref(false);
const deleteTarget = ref<AdminUserRecord | null>(null);
const deleting = ref(false);

const canCreate = computed(() => hasPermission('user.create'));
const canUpdate = computed(() => hasAnyPermission(['user.update', 'user.assign_role']));
const canAssignRole = computed(() => hasPermission('user.assign_role'));
const canDelete = computed(() => hasAnyPermission(['user.delete', 'user.update']));

const assignableRoles = computed(() =>
  CANONICAL_ROLE_OPTIONS.filter((r) => !r.superAdminOnly || isSuperAdmin.value)
);

const columns: TableColumn[] = [
  { key: 'name', label: 'Nama & Email' },
  { key: 'organization', label: 'Organisasi' },
  { key: 'roles', label: 'Peran RBAC' },
  { key: 'is_active', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asUser(row: Record<string, unknown>): AdminUserRecord {
  return row as unknown as AdminUserRecord;
}

async function loadData() {
  loading.value = true;
  try {
    const [uList, orgList] = await Promise.all([
      fetchAdminUsers(),
      fetchAdminOrganizations().catch(() => []),
    ]);
    users.value = uList;
    organizations.value = orgList;
    if (!form.organization_id && orgList.length > 0) {
      form.organization_id = orgList[0].id;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

function openCreateModal() {
  editingUser.value = null;
  form.organization_id = auth.user?.active_organization?.id ?? auth.user?.organization?.id ?? organizations.value[0]?.id ?? null;
  form.name = '';
  form.email = '';
  form.password = '';
  form.phone = '';
  form.is_active = true;
  form.roles = ['ACCOUNTING_OPERATOR'];
  formError.value = null;
  modalOpen.value = true;
}

function openEditModal(u: AdminUserRecord) {
  editingUser.value = u;
  form.organization_id = u.organization_id;
  form.name = u.name;
  form.email = u.email;
  form.password = '';
  form.phone = u.phone ?? '';
  form.is_active = u.is_active;
  form.roles = u.roles.map((r) => String(r.name));
  formError.value = null;
  modalOpen.value = true;
}

function toggleRole(roleName: string) {
  if (form.roles.includes(roleName)) {
    form.roles = form.roles.filter((r) => r !== roleName);
  } else {
    form.roles = [...form.roles, roleName];
  }
}

async function submitForm() {
  formError.value = null;
  if (!form.name.trim() || !form.email.trim()) {
    formError.value = 'Nama lengkap dan email wajib diisi.';
    return;
  }
  if (!editingUser.value && form.password.length < 8) {
    formError.value = 'Kata sandi pengguna baru minimal 8 karakter.';
    return;
  }
  submitting.value = true;
  try {
    if (editingUser.value) {
      const res = await updateAdminUser(editingUser.value.id, {
        name: form.name.trim(),
        email: form.email.trim(),
        password: form.password ? form.password : undefined,
        phone: form.phone.trim() || null,
        is_active: form.is_active,
        roles: canAssignRole.value ? form.roles : undefined,
      });
      notify.push(res.message, 'good');
    } else {
      const res = await createAdminUser({
        organization_id: isSuperAdmin.value ? form.organization_id : undefined,
        name: form.name.trim(),
        email: form.email.trim(),
        password: form.password,
        phone: form.phone.trim() || null,
        is_active: form.is_active,
        roles: canAssignRole.value ? form.roles : [],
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

function askDelete(u: AdminUserRecord) {
  deleteTarget.value = u;
  deleteOpen.value = true;
}

async function confirmDelete() {
  if (!deleteTarget.value) return;
  deleting.value = true;
  try {
    const res = await deleteAdminUser(deleteTarget.value.id);
    notify.push(res.message, 'good');
    deleteOpen.value = false;
    await loadData();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    deleting.value = false;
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
          <h2 class="text-base font-semibold text-[var(--ink)]">Manajemen Pengguna &amp; 7 Role RBAC</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Kelola akun staf keuangan, penugasan role terpisah (Maker vs Checker), dan status aktif pengguna.
          </p>
        </div>
        <div class="flex flex-wrap gap-2">
          <AppButton v-if="canCreate" variant="primary" size="sm" @click="openCreateModal">
            <Plus :size="15" />
            Tambah Pengguna
          </AppButton>
          <AppButton variant="secondary" size="sm" :loading="loading" @click="loadData">
            <RefreshCw :size="15" />
            Muat Ulang
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="columns"
        :rows="users as unknown as Record<string, unknown>[]"
        label="Daftar pengguna sistem dan role RBAC"
        empty-text="Belum ada pengguna terdaftar."
      >
        <template #cell-name="{ row }">
          <div class="text-xs">
            <p class="font-semibold text-[var(--ink)]">{{ asUser(row).name }}</p>
            <p class="text-[var(--muted)]">{{ asUser(row).email }}</p>
          </div>
        </template>
        <template #cell-organization="{ row }">
          <span class="text-xs text-[var(--ink-2)]">
            {{ asUser(row).organization?.name ?? 'Semua Organisasi' }}
          </span>
        </template>
        <template #cell-roles="{ row }">
          <div class="flex flex-wrap gap-1">
            <StatusPill
              v-for="role in asUser(row).roles"
              :key="role.name"
              plain
              tone="info"
            >
              {{ role.name }}
            </StatusPill>
            <span v-if="asUser(row).roles.length === 0" class="text-xs text-[var(--muted)]">
              Tanpa Role
            </span>
          </div>
        </template>
        <template #cell-is_active="{ row }">
          <StatusPill :tone="asUser(row).is_active ? 'good' : 'bad'">
            {{ asUser(row).is_active ? 'Aktif' : 'Nonaktif' }}
          </StatusPill>
        </template>
        <template #cell-actions="{ row }">
          <div class="flex justify-end gap-1.5">
            <AppButton v-if="canUpdate" variant="secondary" size="sm" @click="openEditModal(asUser(row))">
              <Edit3 :size="14" />
              Ubah
            </AppButton>
            <AppButton
              v-if="canDelete && auth.user?.id !== asUser(row).id"
              variant="ghost"
              size="sm"
              @click="askDelete(asUser(row))"
            >
              <Trash2 :size="14" class="text-[var(--bad)]" />
              Hapus
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppModal
      :open="modalOpen"
      :title="editingUser ? `Ubah Pengguna: ${editingUser.name}` : 'Tambah Pengguna Baru'"
      @close="modalOpen = false"
    >
      <div class="space-y-3.5">
        <div v-if="formError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)]">
          {{ formError }}
        </div>

        <AppField v-if="isSuperAdmin && !editingUser" v-slot="{ id }" label="Organisasi Tenant" required>
          <select :id="id" v-model="form.organization_id" class="maarif-input">
            <option v-for="org in organizations" :key="org.id" :value="org.id">
              {{ org.code }} - {{ org.name }}
            </option>
          </select>
        </AppField>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField v-slot="{ id }" label="Nama Lengkap" required>
            <input :id="id" v-model="form.name" type="text" class="maarif-input" />
          </AppField>
          <AppField v-slot="{ id }" label="Alamat Email" required>
            <input :id="id" v-model="form.email" type="email" class="maarif-input" />
          </AppField>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <AppField
            v-slot="{ id }"
            :label="editingUser ? 'Kata Sandi Baru (Opsional)' : 'Kata Sandi'"
            :required="!editingUser"
          >
            <input :id="id" v-model="form.password" type="password" class="maarif-input" placeholder="Minimal 8 karakter" />
          </AppField>
          <AppField v-slot="{ id }" label="Nomor Telepon">
            <input :id="id" v-model="form.phone" type="text" class="maarif-input" />
          </AppField>
        </div>

        <label class="flex items-center gap-2 text-xs font-medium text-[var(--ink)]">
          <input v-model="form.is_active" type="checkbox" />
          <span>Akun Pengguna Aktif</span>
        </label>

        <div v-if="canAssignRole" class="space-y-2">
          <p class="text-xs font-semibold text-[var(--ink)]">Penugasan Role RBAC</p>
          <div class="space-y-1.5">
            <label
              v-for="r in assignableRoles"
              :key="r.name"
              class="flex items-start gap-2.5 rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-2.5 text-xs cursor-pointer"
            >
              <input
                type="checkbox"
                :checked="form.roles.includes(r.name)"
                @change="toggleRole(r.name)"
              />
              <div>
                <p class="font-semibold text-[var(--ink)]">{{ r.label }} ({{ r.name }})</p>
                <p class="text-[var(--muted)]">{{ r.description }}</p>
              </div>
            </label>
          </div>
        </div>
      </div>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Batal</AppButton>
        <AppButton variant="primary" :loading="submitting" @click="submitForm">
          {{ editingUser ? 'Simpan Perubahan' : 'Buat Pengguna' }}
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      :open="deleteOpen"
      title="Hapus Pengguna?"
      :message="deleteTarget ? `Akun ${deleteTarget.name} (${deleteTarget.email}) akan dihapus dari organisasi aktif.` : ''"
      confirm-label="Ya, Hapus"
      variant="danger"
      :loading="deleting"
      @close="deleteOpen = false"
      @confirm="confirmDelete"
    />
  </div>
</template>
