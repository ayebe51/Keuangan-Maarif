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
import { createProgram, deleteProgram, fetchPrograms, updateProgram } from '@/services/masterDataApi';
import { extractApiError } from '@/services/api';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import type { ProgramRecord } from '@/types/accounting';

const queryClient = useQueryClient();
const tenant = useTenantStore();
const notifications = useNotificationStore();
const { hasAnyPermission } = usePermission();

const canManage = computed(() => hasAnyPermission(['master_data.manage', 'fund.manage']));
const searchQuery = ref('');

const programsQuery = useQuery({
  queryKey: computed(() => ['master-programs', tenant.activeOrganizationId, searchQuery.value]),
  queryFn: () => fetchPrograms({ q: searchQuery.value.trim() || undefined }),
});

const columns: TableColumn[] = [
  { key: 'code', label: 'Kode', mono: true },
  { key: 'name', label: 'Nama Program' },
  { key: 'description', label: 'Deskripsi' },
  { key: 'is_active', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

const modalOpen = ref(false);
const editingProgram = ref<ProgramRecord | null>(null);
const form = reactive({
  code: '',
  name: '',
  description: '',
  is_active: true,
});
const errors = reactive<Record<string, string>>({});

function openCreate() {
  editingProgram.value = null;
  form.code = '';
  form.name = '';
  form.description = '';
  form.is_active = true;
  Object.keys(errors).forEach((k) => delete errors[k]);
  modalOpen.value = true;
}

function openEdit(item: ProgramRecord) {
  editingProgram.value = item;
  form.code = item.code;
  form.name = item.name;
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
      description: form.description.trim() || null,
      is_active: form.is_active,
    };
    if (editingProgram.value) {
      return updateProgram(editingProgram.value.id, payload);
    }
    return createProgram(payload);
  },
  onSuccess: async () => {
    modalOpen.value = false;
    notifications.push(editingProgram.value ? 'Program berhasil diperbarui.' : 'Program baru berhasil dibuat.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['master-programs'] });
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
  if (!form.code.trim()) errors.code = 'Kode program wajib diisi.';
  if (!form.name.trim()) errors.name = 'Nama program wajib diisi.';
  if (Object.keys(errors).length > 0) return;
  saveMutation.mutate();
}

const deleteTarget = ref<ProgramRecord | null>(null);
const deleteConfirmOpen = ref(false);
const deleteMutation = useMutation({
  mutationFn: (id: number) => deleteProgram(id),
  onSuccess: async () => {
    deleteConfirmOpen.value = false;
    notifications.push('Program berhasil dihapus.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['master-programs'] });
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
      <div class="flex items-center gap-2.5">
        <label for="program-search" class="visually-hidden">Cari program</label>
        <input
          id="program-search"
          v-model="searchQuery"
          type="search"
          placeholder="Cari kode atau nama program..."
          class="maarif-input !min-h-[36px] !text-xs w-[230px]"
        />
      </div>
      <div class="flex items-center gap-2">
        <AppButton size="sm" variant="secondary" :loading="programsQuery.isFetching.value" @click="programsQuery.refetch()">
          <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
          Segarkan
        </AppButton>
        <AppButton v-if="canManage" size="sm" variant="primary" @click="openCreate">
          <Plus class="w-3.5 h-3.5" aria-hidden="true" />
          Tambah Program
        </AppButton>
      </div>
    </div>

    <div v-if="programsQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
      {{ extractApiError(programsQuery.error.value).message }}
    </div>

    <div v-else-if="programsQuery.isLoading.value" class="h-44 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

    <DataTable
      v-else
      :columns="columns"
      :rows="(programsQuery.data.value ?? []) as unknown as Record<string, unknown>[]"
      label="Tabel program LP Ma'arif"
      empty-text="Belum ada program terdaftar."
    >
      <template #cell-is_active="{ value }">
        <StatusPill :tone="value ? 'good' : 'neutral'">{{ value ? 'Aktif' : 'Nonaktif' }}</StatusPill>
      </template>
      <template #cell-actions="{ row }">
        <div v-if="canManage" class="inline-flex items-center justify-end gap-1.5">
          <AppButton size="sm" variant="ghost" @click="openEdit(row as unknown as ProgramRecord)">Ubah</AppButton>
          <AppButton
            size="sm"
            variant="danger"
            :aria-label="`Hapus program ${(row as unknown as ProgramRecord).name}`"
            @click="
              deleteTarget = row as unknown as ProgramRecord;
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
      :title="editingProgram ? 'Ubah Program' : 'Tambah Program Baru'"
      subtitle="Program digunakan sebagai dimensi pelacakan alokasi dan realisasi dana."
    >
      <form id="program-form" novalidate class="space-y-4" @submit.prevent="submitForm">
        <AppField label="Kode Program" required :error="errors.code">
          <template #default="{ id, describedBy, invalid }">
            <input :id="id" v-model="form.code" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input font-mono-num" placeholder="PROG-BEASISWA" />
          </template>
        </AppField>

        <AppField label="Nama Program" required :error="errors.name">
          <template #default="{ id, describedBy, invalid }">
            <input :id="id" v-model="form.name" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" placeholder="Program Beasiswa Siswa Berprestasi" />
          </template>
        </AppField>

        <AppField label="Deskripsi">
          <template #default="{ id }">
            <textarea :id="id" v-model="form.description" class="maarif-input" />
          </template>
        </AppField>

        <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
          <input v-model="form.is_active" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
          Program aktif
        </label>
      </form>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton type="submit" form="program-form" variant="primary" :loading="saveMutation.isPending.value">
          Simpan Program
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      v-model:open="deleteConfirmOpen"
      title="Hapus Program"
      :message="`Yakin ingin menghapus program ${deleteTarget?.name ?? ''}?`"
      confirm-label="Hapus Program"
      variant="danger"
      :loading="deleteMutation.isPending.value"
      @confirm="deleteTarget && deleteMutation.mutate(deleteTarget.id)"
    />
  </AppCard>
</template>
