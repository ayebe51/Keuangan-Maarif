<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { CalendarPlus, CheckCircle2, Lock, RefreshCw } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import {
  activateMasterAcademicYear,
  closeMasterAcademicYear,
  createMasterAcademicYear,
  fetchMasterAcademicYears,
} from '@/services/masterDataApi';
import { extractApiError } from '@/services/api';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import type { AcademicYearRecord } from '@/types/tuition';
import { formatDateId } from '@/utils/date';

const queryClient = useQueryClient();
const tenant = useTenantStore();
const notify = useNotificationStore();
const { hasAnyPermission } = usePermission();

const canManage = computed(() => hasAnyPermission(['master_data.manage', 'tuition.manage_master']));

const ayQuery = useQuery({
  queryKey: computed(() => ['master-academic-years', tenant.activeOrganizationId]),
  queryFn: () => fetchMasterAcademicYears(),
});

const columns: TableColumn[] = [
  { key: 'code', label: 'Kode TA', mono: true },
  { key: 'name', label: 'Nama Tahun Pelajaran' },
  { key: 'range', label: 'Periode Tanggal' },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asYear(row: Record<string, unknown>): AcademicYearRecord {
  return row as unknown as AcademicYearRecord;
}

const createOpen = ref(false);
const createError = ref<string | null>(null);
const form = reactive({
  code: '2026/2027',
  name: 'Tahun Pelajaran 2026/2027',
  start_date: '2026-07-01',
  end_date: '2027-06-30',
  is_active: true,
});

const createMutation = useMutation({
  mutationFn: () => createMasterAcademicYear({ ...form }),
  onSuccess: async (res) => {
    notify.push(res.message, 'good');
    createOpen.value = false;
    await queryClient.invalidateQueries({ queryKey: ['master-academic-years'] });
  },
  onError: (err) => {
    createError.value = extractApiError(err).message;
  },
});

const activateMutation = useMutation({
  mutationFn: (id: number) => activateMasterAcademicYear(id),
  onSuccess: async (res) => {
    notify.push(res.message, 'good');
    await queryClient.invalidateQueries({ queryKey: ['master-academic-years'] });
  },
  onError: (err) => {
    notify.push(extractApiError(err).message, 'bad');
  },
});

const closeDialogOpen = ref(false);
const closeTarget = ref<AcademicYearRecord | null>(null);
const closeReason = ref('');
const closeError = ref<string | null>(null);

function promptClose(ay: AcademicYearRecord) {
  closeTarget.value = ay;
  closeReason.value = '';
  closeError.value = null;
  closeDialogOpen.value = true;
}

const closeReasonValid = computed(() => closeReason.value.trim().length >= 10);

const closeMutation = useMutation({
  mutationFn: () => {
    if (!closeTarget.value) throw new Error('Tahun Pelajaran belum dipilih.');
    return closeMasterAcademicYear(closeTarget.value.id, closeReason.value.trim());
  },
  onSuccess: async (res) => {
    notify.push(res.message, 'good');
    closeDialogOpen.value = false;
    closeTarget.value = null;
    await queryClient.invalidateQueries({ queryKey: ['master-academic-years'] });
  },
  onError: (err) => {
    closeError.value = extractApiError(err).message;
  },
});
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-bold text-[var(--ink)]">Master Tahun Pelajaran</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Maksimal 1 Tahun Pelajaran aktif per organisasi. Menutup Tahun Pelajaran memblokir enrollment &amp; batch baru namun tetap mengizinkan pelunasan piutang lama.
          </p>
        </div>

        <div class="flex items-center gap-2">
          <AppButton variant="ghost" size="sm" :loading="ayQuery.isFetching.value" @click="ayQuery.refetch()">
            <RefreshCw class="w-4 h-4" aria-hidden="true" />
            Muat Ulang
          </AppButton>
          <AppButton v-if="canManage" variant="primary" size="sm" @click="createError = null; createOpen = true">
            <CalendarPlus class="w-4 h-4" aria-hidden="true" />
            Tambah Tahun Pelajaran
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="columns"
        :rows="(ayQuery.data.value ?? []) as unknown as Record<string, unknown>[]"
        :loading="ayQuery.isLoading.value"
        label="Daftar Tahun Pelajaran"
        empty-text="Belum ada Tahun Pelajaran terdaftar."
      >
        <template #cell-range="{ row }">
          <span class="text-xs text-[var(--ink-2)]">
            {{ formatDateId(asYear(row).start_date) }} s.d. {{ formatDateId(asYear(row).end_date) }}
          </span>
        </template>

        <template #cell-status="{ row }">
          <div class="flex flex-wrap items-center gap-1.5">
            <StatusPill v-if="asYear(row).is_closed" tone="bad">
              <Lock class="w-3 h-3" aria-hidden="true" />
              Ditutup
            </StatusPill>
            <StatusPill v-else-if="asYear(row).is_active" tone="good">Aktif</StatusPill>
            <StatusPill v-else tone="neutral">Nonaktif</StatusPill>
          </div>
        </template>

        <template #cell-actions="{ row }">
          <div v-if="canManage" class="inline-flex items-center justify-end gap-1.5">
            <AppButton
              v-if="!asYear(row).is_active && !asYear(row).is_closed"
              size="sm"
              variant="secondary"
              :loading="activateMutation.isPending.value"
              @click="activateMutation.mutate(asYear(row).id)"
            >
              <CheckCircle2 class="w-3.5 h-3.5" aria-hidden="true" />
              Aktifkan
            </AppButton>
            <AppButton
              v-if="!asYear(row).is_closed"
              size="sm"
              variant="danger"
              @click="promptClose(asYear(row))"
            >
              <Lock class="w-3.5 h-3.5" aria-hidden="true" />
              Tutup TA
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <AppModal
      :open="createOpen"
      title="Tambah Tahun Pelajaran"
      @update:open="(v) => (createOpen = v)"
    >
      <form id="create-ay-form" class="space-y-3" @submit.prevent="createError = null; createMutation.mutate()">
        <AppField label="Kode Tahun Pelajaran" required v-slot="{ id }">
          <input :id="id" v-model="form.code" type="text" required class="maarif-input font-mono-num" placeholder="2026/2027" />
        </AppField>
        <AppField label="Nama Tahun Pelajaran" required v-slot="{ id }">
          <input :id="id" v-model="form.name" type="text" required class="maarif-input" />
        </AppField>
        <div class="grid grid-cols-2 gap-3">
          <AppField label="Tanggal Mulai" required v-slot="{ id }">
            <input :id="id" v-model="form.start_date" type="date" required class="maarif-input" />
          </AppField>
          <AppField label="Tanggal Selesai" required v-slot="{ id }">
            <input :id="id" v-model="form.end_date" type="date" required class="maarif-input" />
          </AppField>
        </div>
        <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
          <input v-model="form.is_active" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
          Jadikan Tahun Pelajaran Aktif Saat Ini
        </label>
        <div v-if="createError" role="alert" class="p-3 rounded-[10px] bg-[var(--bad-soft)] text-[var(--bad)] text-xs font-medium">
          {{ createError }}
        </div>
      </form>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton type="submit" form="create-ay-form" variant="primary" :loading="createMutation.isPending.value">
          Simpan Tahun Pelajaran
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      :open="closeDialogOpen"
      title="Tutup Tahun Pelajaran"
      :message="`Tutup Tahun Pelajaran ${closeTarget?.code ?? ''}? Enrollment dan batch tagihan baru untuk tahun ajaran ini akan dikunci, sedangkan pelunasan piutang lama tetap berjalan.`"
      confirm-label="Tutup Tahun Pelajaran"
      variant="danger"
      :loading="closeMutation.isPending.value"
      :confirm-disabled="!closeReasonValid"
      @update:open="(v) => (closeDialogOpen = v)"
      @confirm="closeMutation.mutate()"
    >
      <div class="mt-3 space-y-2">
        <AppField
          label="Alasan Penutupan Resmi"
          required
          hint="Minimal 10 karakter (wajib untuk jejak audit)."
          v-slot="{ id }"
        >
          <textarea
            :id="id"
            v-model="closeReason"
            rows="2"
            class="maarif-input"
            placeholder="Contoh: Tahun Pelajaran 2025/2026 selesai dan seluruh tagihan telah terbit"
          />
        </AppField>
        <div v-if="closeError" role="alert" class="p-2.5 rounded-[10px] bg-[var(--bad-soft)] text-[var(--bad)] text-xs font-medium">
          {{ closeError }}
        </div>
      </div>
    </ConfirmDialog>
  </div>
</template>
