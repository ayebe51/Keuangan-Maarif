<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { CheckCircle2, Plus, RefreshCw, ShieldCheck, UserPlus } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  approveHonorAssignment,
  approveHonorScheme,
  createHonorAssignment,
  fetchHonorAssignments,
  fetchHonorComponents,
  fetchHonorSchemes,
  fetchPayrollStaff,
  saveHonorScheme,
  savePayrollStaff,
} from '@/services/payrollApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type {
  EmploymentTypeCode,
  HonorComponentRecord,
  HonorSchemeRecord,
  StaffHonorAssignmentRecord,
  StaffProfileRecord,
} from '@/types/payroll';

const emit = defineEmits<{ changed: [] }>();

const { formatRupiah } = useMoney();
const { hasPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const saving = ref(false);
const staffList = ref<StaffProfileRecord[]>([]);
const components = ref<HonorComponentRecord[]>([]);
const schemes = ref<HonorSchemeRecord[]>([]);
const assignments = ref<StaffHonorAssignmentRecord[]>([]);

const staffModalOpen = ref(false);
const staffForm = reactive({
  employee_code: '',
  full_name: '',
  position_title: '',
  employment_type: 'tetap' as EmploymentTypeCode,
  join_date: new Date().toISOString().slice(0, 10),
  bank_name: 'BRI',
  bank_account_number: '',
  bank_account_holder: '',
});

const schemeModalOpen = ref(false);
const schemeForm = reactive({
  code: '',
  name: '',
  effective_from: new Date().toISOString().slice(0, 10),
  honor_component_id: '' as string | number,
  amount: '1500000.00',
});

const assignModalOpen = ref(false);
const assignForm = reactive({
  staff_profile_id: '' as string | number,
  honor_scheme_id: '' as string | number,
  effective_from: new Date().toISOString().slice(0, 10),
});

const canManageMaster = computed(() => hasPermission('payroll.manage_master'));
const activeSchemes = computed(() => schemes.value.filter((s) => s.status === 'active'));

const staffColumns: TableColumn[] = [
  { key: 'employee_code', label: 'NIP / Staff' },
  { key: 'position_title', label: 'Jabatan & Status' },
  { key: 'bank_account_number', label: 'Rekening Pencairan' },
  { key: 'is_active', label: 'Aktif' },
];

const schemeColumns: TableColumn[] = [
  { key: 'code', label: 'Kode & Skema' },
  { key: 'effective_from', label: 'Berlaku', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

async function loadAll() {
  loading.value = true;
  try {
    const [st, comp, sch, asg] = await Promise.all([
      fetchPayrollStaff(),
      fetchHonorComponents(),
      fetchHonorSchemes(),
      fetchHonorAssignments(),
    ]);
    staffList.value = st;
    components.value = comp;
    schemes.value = sch;
    assignments.value = asg;
    if (comp.length > 0 && !schemeForm.honor_component_id) {
      schemeForm.honor_component_id = comp[0].id;
    }
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function handleSaveStaff() {
  saving.value = true;
  try {
    const res = await savePayrollStaff({ ...staffForm });
    notify.push(res.message, 'good');
    staffModalOpen.value = false;
    await loadAll();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleSaveScheme() {
  if (!schemeForm.honor_component_id) return;
  saving.value = true;
  try {
    const res = await saveHonorScheme({
      code: schemeForm.code,
      name: schemeForm.name,
      effective_from: schemeForm.effective_from,
      submit: true,
      items: [{ honor_component_id: Number(schemeForm.honor_component_id), amount: schemeForm.amount }],
    });
    notify.push(res.message, 'good');
    schemeModalOpen.value = false;
    await loadAll();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleApproveScheme(scheme: HonorSchemeRecord) {
  saving.value = true;
  try {
    const res = await approveHonorScheme(scheme.id);
    notify.push(res.message, 'good');
    await loadAll();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleSaveAssignment() {
  if (!assignForm.staff_profile_id || !assignForm.honor_scheme_id) return;
  saving.value = true;
  try {
    const res = await createHonorAssignment({
      staff_profile_id: Number(assignForm.staff_profile_id),
      honor_scheme_id: Number(assignForm.honor_scheme_id),
      effective_from: assignForm.effective_from,
      submit: true,
    });
    notify.push(res.message, 'good');
    assignModalOpen.value = false;
    await loadAll();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleApproveAssignment(asg: StaffHonorAssignmentRecord) {
  saving.value = true;
  try {
    const res = await approveHonorAssignment(asg.id);
    notify.push(res.message, 'good');
    await loadAll();
    emit('changed');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

onMounted(loadAll);
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Master Staff &amp; Pegawai</h2>
          <p class="text-xs text-[var(--muted)]">
            Setiap staff terhubung otomatis ke Counterparty internal (STF-*) agar jejak GL &amp; bank konsisten.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <AppButton size="sm" variant="ghost" :loading="loading" @click="loadAll">
            <RefreshCw class="w-4 h-4 mr-1" /> Muat Ulang
          </AppButton>
          <AppButton v-if="canManageMaster" size="sm" variant="primary" @click="staffModalOpen = true">
            <UserPlus class="w-4 h-4 mr-1.5" /> Tambah Staff
          </AppButton>
        </div>
      </div>

      <DataTable
        label="Daftar Master Staff"
        :columns="staffColumns"
        :rows="staffList as unknown as Record<string, unknown>[]"
        empty-text="Belum ada profil staff terdaftar."
      >
        <template #cell-employee_code="{ row }">
          <div>
            <p class="font-semibold text-[var(--ink)]">{{ row.full_name }}</p>
            <p class="text-xs text-[var(--muted)]">{{ row.employee_code }}</p>
          </div>
        </template>
        <template #cell-position_title="{ row }">
          {{ row.position_title }} ({{ row.employment_type }})
        </template>
        <template #cell-bank_account_number="{ row }">
          {{ row.bank_name || '-' }} {{ row.bank_account_number || '' }}
        </template>
        <template #cell-is_active="{ row }">
          <StatusPill :tone="row.is_active ? 'good' : 'neutral'">
            {{ row.is_active ? 'Aktif' : 'Nonaktif' }}
          </StatusPill>
        </template>
      </DataTable>
    </AppCard>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
      <AppCard>
        <div class="flex items-center justify-between gap-2 mb-3">
          <h3 class="text-sm font-semibold text-[var(--ink)]">Skema Honorarium (Maker-Checker DEC-002)</h3>
          <AppButton v-if="canManageMaster" size="sm" variant="secondary" @click="schemeModalOpen = true">
            <Plus class="w-3.5 h-3.5 mr-1" /> Skema Baru
          </AppButton>
        </div>
        <DataTable
          label="Daftar Skema Honor"
          :columns="schemeColumns"
          :rows="schemes as unknown as Record<string, unknown>[]"
          empty-text="Belum ada skema honor."
        >
          <template #cell-code="{ row }">
            <div>
              <p class="font-medium text-[var(--ink)]">{{ row.name }}</p>
              <p class="text-xs text-[var(--muted)]">{{ row.code }}</p>
            </div>
          </template>
          <template #cell-status="{ row }">
            <StatusPill :tone="row.status === 'active' ? 'good' : 'warn'">{{ row.status }}</StatusPill>
          </template>
          <template #cell-actions="{ row }">
            <AppButton
              v-if="['draft', 'pending_approval'].includes(row.status as string) && canApproveRecord('payroll.approve', row.created_by as number | null).allowed"
              size="sm"
              variant="primary"
              :loading="saving"
              @click="handleApproveScheme(row as unknown as HonorSchemeRecord)"
            >
              <CheckCircle2 class="w-3.5 h-3.5 mr-1" /> Sahkan
            </AppButton>
          </template>
        </DataTable>
      </AppCard>

      <AppCard>
        <div class="flex items-center justify-between gap-2 mb-3">
          <h3 class="text-sm font-semibold text-[var(--ink)]">Penetapan Honor Staff (Assignments)</h3>
          <AppButton v-if="canManageMaster" size="sm" variant="secondary" @click="assignModalOpen = true">
            <ShieldCheck class="w-3.5 h-3.5 mr-1" /> Tetapkan Staff
          </AppButton>
        </div>
        <div class="divide-y divide-[var(--line)]">
          <div v-for="asg in assignments" :key="asg.id" class="py-2.5 flex items-center justify-between gap-3">
            <div>
              <p class="text-sm font-medium text-[var(--ink)]">
                {{ asg.staff_profile?.full_name }} &rarr; {{ asg.scheme?.name }}
              </p>
              <p class="text-xs text-[var(--muted)]">
                Mulai {{ asg.effective_from }} | Status: {{ asg.status }}
              </p>
            </div>
            <AppButton
              v-if="['draft', 'pending_approval'].includes(asg.status) && canApproveRecord('payroll.approve', asg.created_by).allowed"
              size="sm"
              variant="primary"
              :loading="saving"
              @click="handleApproveAssignment(asg)"
            >
              <CheckCircle2 class="w-3.5 h-3.5 mr-1" /> Sahkan
            </AppButton>
          </div>
          <p v-if="assignments.length === 0" class="text-xs text-[var(--muted)] py-4 text-center">
            Belum ada penetapan skema honor ke staff.
          </p>
        </div>
      </AppCard>
    </div>

    <AppCard>
      <h3 class="text-sm font-semibold text-[var(--ink)] mb-2">Katalog Komponen Honorarium</h3>
      <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-2.5">
        <div
          v-for="comp in components"
          :key="comp.id"
          class="rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] p-3"
        >
          <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-mono font-semibold text-[var(--ink)]">{{ comp.code }}</span>
            <StatusPill :tone="comp.component_type === 'earning' ? 'good' : 'warn'">
              {{ comp.component_type }}
            </StatusPill>
          </div>
          <p class="text-sm font-medium text-[var(--ink)] mt-1">{{ comp.name }}</p>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Mode: {{ comp.calculation_mode }} | Default: {{ formatRupiah(comp.default_amount) }}
          </p>
        </div>
      </div>
    </AppCard>

    <AppModal v-model:open="staffModalOpen" title="Tambah Profil Staff Baru">
      <form class="space-y-3" @submit.prevent="handleSaveStaff">
        <div class="grid grid-cols-2 gap-3">
          <AppField label="NIP / Kode Pegawai" required>
            <input
              v-model="staffForm.employee_code"
              type="text"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            />
          </AppField>
          <AppField label="Status Kepegawaian" required>
            <select
              v-model="staffForm.employment_type"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            >
              <option value="tetap">Tetap</option>
              <option value="kontrak">Kontrak</option>
              <option value="honorer">Honorer</option>
              <option value="magang">Magang</option>
            </select>
          </AppField>
        </div>
        <AppField label="Nama Lengkap" required>
          <input
            v-model="staffForm.full_name"
            type="text"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          />
        </AppField>
        <div class="grid grid-cols-2 gap-3">
          <AppField label="Jabatan" required>
            <input
              v-model="staffForm.position_title"
              type="text"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            />
          </AppField>
          <AppField label="Tanggal Masuk" required>
            <input
              v-model="staffForm.join_date"
              type="date"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            />
          </AppField>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton variant="ghost" @click="staffModalOpen = false">Batal</AppButton>
          <AppButton type="submit" variant="primary" :loading="saving">Simpan Staff</AppButton>
        </div>
      </form>
    </AppModal>

    <AppModal v-model:open="schemeModalOpen" title="Buat Skema Honor Baru">
      <form class="space-y-3" @submit.prevent="handleSaveScheme">
        <div class="grid grid-cols-2 gap-3">
          <AppField label="Kode Skema" required>
            <input
              v-model="schemeForm.code"
              type="text"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            />
          </AppField>
          <AppField label="Berlaku Sejak" required>
            <input
              v-model="schemeForm.effective_from"
              type="date"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            />
          </AppField>
        </div>
        <AppField label="Nama Skema" required>
          <input
            v-model="schemeForm.name"
            type="text"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          />
        </AppField>
        <div class="grid grid-cols-2 gap-3">
          <AppField label="Komponen Utama" required>
            <select
              v-model="schemeForm.honor_component_id"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            >
              <option v-for="c in components" :key="c.id" :value="c.id">{{ c.code }} - {{ c.name }}</option>
            </select>
          </AppField>
          <AppField label="Nominal Tarif (Rp)" required>
            <input
              v-model="schemeForm.amount"
              type="text"
              class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
            />
          </AppField>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton variant="ghost" @click="schemeModalOpen = false">Batal</AppButton>
          <AppButton type="submit" variant="primary" :loading="saving">Simpan &amp; Ajukan</AppButton>
        </div>
      </form>
    </AppModal>

    <AppModal v-model:open="assignModalOpen" title="Tetapkan Skema Honor ke Staff">
      <form class="space-y-3" @submit.prevent="handleSaveAssignment">
        <AppField label="Staff" required>
          <select
            v-model="assignForm.staff_profile_id"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          >
            <option v-for="s in staffList" :key="s.id" :value="s.id">{{ s.employee_code }} - {{ s.full_name }}</option>
          </select>
        </AppField>
        <AppField label="Skema Aktif" required>
          <select
            v-model="assignForm.honor_scheme_id"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          >
            <option v-for="sc in activeSchemes" :key="sc.id" :value="sc.id">{{ sc.code }} - {{ sc.name }}</option>
          </select>
        </AppField>
        <AppField label="Mulai Berlaku" required>
          <input
            v-model="assignForm.effective_from"
            type="date"
            class="w-full rounded-[10px] border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]"
          />
        </AppField>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton variant="ghost" @click="assignModalOpen = false">Batal</AppButton>
          <AppButton type="submit" variant="primary" :loading="saving">Ajukan Penetapan</AppButton>
        </div>
      </form>
    </AppModal>
  </div>
</template>
