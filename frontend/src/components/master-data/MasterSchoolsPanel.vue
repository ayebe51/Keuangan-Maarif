<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { AlertTriangle, Pencil, Plus, RefreshCw, Tag, Trash2 } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppModal from '@/components/ui/AppModal.vue';
import AppDrawer from '@/components/ui/AppDrawer.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import AppField from '@/components/ui/AppField.vue';
import {
  addMasterSchoolAlias,
  fetchMasterSchools,
  removeMasterSchoolAlias,
  upsertMasterSchool,
} from '@/services/masterDataApi';
import { extractApiError } from '@/services/api';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import type {
  AffiliationStatusCode,
  SchoolLevelCode,
  SchoolProfileRecord,
  SimilarSchoolCandidate,
} from '@/types/tuition';

const queryClient = useQueryClient();
const tenant = useTenantStore();
const notify = useNotificationStore();
const { hasAnyPermission } = usePermission();

const canManageSchools = computed(() => hasAnyPermission(['master_data.manage', 'tuition.manage_master']));

const search = ref('');
const levelFilter = ref('ALL');
const affiliationFilter = ref('ALL');

const schoolsQuery = useQuery({
  queryKey: computed(() => [
    'master-schools',
    tenant.activeOrganizationId,
    levelFilter.value,
    affiliationFilter.value,
    search.value,
  ]),
  queryFn: () =>
    fetchMasterSchools({
      school_level: levelFilter.value !== 'ALL' ? levelFilter.value : undefined,
      affiliation_status: affiliationFilter.value !== 'ALL' ? affiliationFilter.value : undefined,
      search: search.value.trim() || undefined,
    }),
});

const columns: TableColumn[] = [
  { key: 'name', label: 'Madrasah / Sekolah' },
  { key: 'school_level', label: 'Jenjang & Afiliasi' },
  { key: 'district_name', label: 'Kecamatan' },
  { key: 'briva', label: 'BRIVA & ID Pelanggan', mono: true },
  { key: 'aliases', label: 'Alias' },
  { key: 'is_active', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

function asSchool(row: Record<string, unknown>): SchoolProfileRecord {
  return row as unknown as SchoolProfileRecord;
}

const modalOpen = ref(false);
const editingCounterpartyId = ref<number | undefined>(undefined);
const formError = ref<string | null>(null);
const similarCandidates = ref<SimilarSchoolCandidate[]>([]);
const confirmSimilarName = ref(false);

const form = reactive({
  name: '',
  code: '',
  school_level: 'MI' as SchoolLevelCode,
  affiliation_status: 'murni' as AffiliationStatusCode,
  district_name: '',
  headmaster_name: '',
  headmaster_phone: '',
  phone: '',
  email: '',
  address: '',
  npwp: '',
  briva_customer_id: '',
  briva_number: '',
  is_active: true,
});

function openCreate() {
  editingCounterpartyId.value = undefined;
  formError.value = null;
  similarCandidates.value = [];
  confirmSimilarName.value = false;
  Object.assign(form, {
    name: '',
    code: '',
    school_level: 'MI',
    affiliation_status: 'murni',
    district_name: '',
    headmaster_name: '',
    headmaster_phone: '',
    phone: '',
    email: '',
    address: '',
    npwp: '',
    briva_customer_id: '',
    briva_number: '',
    is_active: true,
  });
  modalOpen.value = true;
}

function openEdit(item: SchoolProfileRecord) {
  editingCounterpartyId.value = item.counterparty_id;
  formError.value = null;
  similarCandidates.value = [];
  confirmSimilarName.value = false;
  Object.assign(form, {
    name: item.counterparty?.name ?? '',
    code: item.counterparty?.code ?? '',
    school_level: item.school_level,
    affiliation_status: item.affiliation_status,
    district_name: item.district_name ?? '',
    headmaster_name: item.headmaster_name ?? '',
    headmaster_phone: item.headmaster_phone ?? '',
    phone: item.counterparty?.phone ?? '',
    email: item.counterparty?.email ?? '',
    address: item.counterparty?.address ?? '',
    npwp: item.counterparty?.npwp ?? '',
    briva_customer_id: item.briva_customer_id ?? '',
    briva_number: item.briva_number ?? '',
    is_active: item.is_active,
  });
  modalOpen.value = true;
}

const saveMutation = useMutation({
  mutationFn: async (forceConfirmSimilar: boolean) =>
    upsertMasterSchool(
      {
        name: form.name.trim() || null,
        code: form.code.trim() || null,
        school_level: form.school_level,
        affiliation_status: form.affiliation_status,
        district_name: form.district_name.trim() || null,
        headmaster_name: form.headmaster_name.trim() || null,
        headmaster_phone: form.headmaster_phone.trim() || null,
        phone: form.phone.trim() || null,
        email: form.email.trim() || null,
        address: form.address.trim() || null,
        npwp: form.npwp.trim() || null,
        briva_customer_id: form.briva_customer_id.trim() || null,
        briva_number: form.briva_number.trim() || null,
        is_active: form.is_active,
        confirm_similar_name: forceConfirmSimilar || confirmSimilarName.value,
      },
      editingCounterpartyId.value
    ),
  onSuccess: async (res) => {
    notify.push(res.message, 'good');
    modalOpen.value = false;
    similarCandidates.value = [];
    confirmSimilarName.value = false;
    await queryClient.invalidateQueries({ queryKey: ['master-schools'] });
    await queryClient.invalidateQueries({ queryKey: ['master-counterparties'] });
  },
  onError: (err: unknown) => {
    const parsed = extractApiError(err);
    const maybeData = (err as { response?: { data?: { error?: string; similar_schools?: SimilarSchoolCandidate[] } } })
      ?.response?.data;

    if (maybeData?.error === 'SIMILAR_SCHOOL_EXISTS' && Array.isArray(maybeData.similar_schools)) {
      similarCandidates.value = maybeData.similar_schools;
      formError.value = parsed.message;
      return;
    }

    similarCandidates.value = [];
    formError.value = parsed.message;
  },
});

function submitForm(forceConfirm = false) {
  formError.value = null;
  if (!editingCounterpartyId.value && form.name.trim() === '') {
    formError.value = 'Nama madrasah / sekolah wajib diisi.';
    return;
  }
  saveMutation.mutate(forceConfirm);
}

// Alias Drawer
const aliasDrawerOpen = ref(false);
const activeSchool = ref<SchoolProfileRecord | null>(null);
const newAliasName = ref('');
const newAliasError = ref('');

function openAliasDrawer(school: SchoolProfileRecord) {
  activeSchool.value = school;
  newAliasName.value = '';
  newAliasError.value = '';
  aliasDrawerOpen.value = true;
}

const addAliasMutation = useMutation({
  mutationFn: async () => {
    if (!activeSchool.value) throw new Error('Madrasah belum dipilih.');
    return addMasterSchoolAlias(activeSchool.value.counterparty_id, newAliasName.value.trim());
  },
  onSuccess: async (res) => {
    newAliasName.value = '';
    newAliasError.value = '';
    notify.push(res.message, 'good');
    await queryClient.invalidateQueries({ queryKey: ['master-schools'] });
    if (activeSchool.value && schoolsQuery.data.value) {
      const updated = schoolsQuery.data.value.find((s) => s.counterparty_id === activeSchool.value?.counterparty_id);
      if (updated) activeSchool.value = updated;
    }
  },
  onError: (err) => {
    newAliasError.value = extractApiError(err).message;
  },
});

const removeAliasMutation = useMutation({
  mutationFn: ({ counterpartyId, aliasId }: { counterpartyId: number; aliasId: number }) =>
    removeMasterSchoolAlias(counterpartyId, aliasId),
  onSuccess: async (res) => {
    notify.push(res.message, 'good');
    await queryClient.invalidateQueries({ queryKey: ['master-schools'] });
    if (activeSchool.value && schoolsQuery.data.value) {
      const updated = schoolsQuery.data.value.find((s) => s.counterparty_id === activeSchool.value?.counterparty_id);
      if (updated) activeSchool.value = updated;
    }
  },
  onError: (err) => {
    notify.push(extractApiError(err).message, 'bad');
  },
});
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div class="flex flex-wrap items-center gap-2">
          <div class="relative min-w-[240px]">
            <input
              v-model="search"
              type="search"
              aria-label="Cari madrasah, kode, alias, atau BRIVA"
              class="maarif-input text-sm"
              placeholder="Cari nama, kode, kecamatan, atau BRIVA..."
            />
          </div>
          <select v-model="levelFilter" aria-label="Filter jenjang madrasah" class="maarif-input !w-auto min-w-[130px]">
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
          <select
            v-model="affiliationFilter"
            aria-label="Filter afiliasi madrasah"
            class="maarif-input !w-auto min-w-[130px]"
          >
            <option value="ALL">Semua Afiliasi</option>
            <option value="murni">Murni</option>
            <option value="afiliasi">Afiliasi</option>
          </select>
        </div>

        <div class="flex items-center gap-2">
          <AppButton variant="ghost" size="sm" :loading="schoolsQuery.isFetching.value" @click="schoolsQuery.refetch()">
            <RefreshCw class="w-4 h-4" aria-hidden="true" />
            Muat Ulang
          </AppButton>
          <AppButton v-if="canManageSchools" variant="primary" size="sm" @click="openCreate">
            <Plus class="w-4 h-4" aria-hidden="true" />
            Tambah Madrasah
          </AppButton>
        </div>
      </div>

      <DataTable
        :columns="columns"
        :rows="(schoolsQuery.data.value ?? []) as unknown as Record<string, unknown>[]"
        :loading="schoolsQuery.isLoading.value"
        label="Daftar Master Terpadu Madrasah & Sekolah"
        empty-text="Belum ada data madrasah atau sekolah terdaftar."
      >
        <template #cell-name="{ row }">
          <div class="space-y-0.5">
            <p class="text-sm font-semibold text-[var(--ink)]">
              {{ asSchool(row).counterparty?.name ?? `Madrasah #${asSchool(row).counterparty_id}` }}
            </p>
            <p class="text-xs text-[var(--muted)] font-mono-num">
              {{ asSchool(row).counterparty?.code ?? '—' }}
              <span v-if="asSchool(row).headmaster_name"> · Kamad: {{ asSchool(row).headmaster_name }}</span>
            </p>
          </div>
        </template>

        <template #cell-school_level="{ row }">
          <div class="flex flex-wrap items-center gap-1.5">
            <StatusPill tone="neutral">{{ asSchool(row).school_level }}</StatusPill>
            <StatusPill :tone="asSchool(row).affiliation_status === 'murni' ? 'good' : 'info'">
              {{ asSchool(row).affiliation_status === 'murni' ? 'Murni' : 'Afiliasi' }}
            </StatusPill>
          </div>
        </template>

        <template #cell-district_name="{ row }">
          <span class="text-xs text-[var(--ink-2)]">{{ asSchool(row).district_name ?? '—' }}</span>
        </template>

        <template #cell-briva="{ row }">
          <div class="text-xs">
            <p class="font-semibold text-[var(--ink)]">{{ asSchool(row).briva_number ?? 'Belum diset' }}</p>
            <p v-if="asSchool(row).briva_customer_id" class="text-[var(--muted)]">
              ID: {{ asSchool(row).briva_customer_id }}
            </p>
          </div>
        </template>

        <template #cell-aliases="{ row }">
          <AppButton size="sm" variant="ghost" @click="openAliasDrawer(asSchool(row))">
            <Tag class="w-3.5 h-3.5" aria-hidden="true" />
            {{ asSchool(row).counterparty?.aliases?.length ?? 0 }} Alias
          </AppButton>
        </template>

        <template #cell-is_active="{ value }">
          <StatusPill :tone="value ? 'good' : 'neutral'">{{ value ? 'Aktif' : 'Nonaktif' }}</StatusPill>
        </template>

        <template #cell-actions="{ row }">
          <AppButton v-if="canManageSchools" size="sm" variant="ghost" @click="openEdit(asSchool(row))">
            <Pencil class="w-3.5 h-3.5" aria-hidden="true" />
            Ubah
          </AppButton>
        </template>
      </DataTable>
    </AppCard>

    <!-- Atomic School Onboarding Modal -->
    <AppModal
      :open="modalOpen"
      :title="editingCounterpartyId ? 'Ubah Master Madrasah & BRIVA' : 'Tambah Master Madrasah Terpadu'"
      subtitle="Menyimpan identitas Counterparty, Profil Jenjang, BRIVA, dan alias awal dalam satu transaksi atomik."
      size="lg"
      @update:open="(v) => (modalOpen = v)"
    >
      <form id="master-school-form" novalidate class="space-y-3" @submit.prevent="submitForm(false)">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <AppField label="Nama Resmi Madrasah / Sekolah" required v-slot="{ id }">
            <input :id="id" v-model="form.name" type="text" required class="maarif-input" placeholder="MI Ma'arif NU 01 Sikanco" />
          </AppField>
          <AppField label="Kode Referensi" hint="Kosongkan untuk auto-generate unik" v-slot="{ id }">
            <input :id="id" v-model="form.code" type="text" class="maarif-input font-mono-num" placeholder="MI-SIKANCO-01" />
          </AppField>
          <AppField label="Jenjang Pendidikan" required v-slot="{ id }">
            <select :id="id" v-model="form.school_level" class="maarif-input">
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
          <AppField label="Status Afiliasi" required v-slot="{ id }">
            <select :id="id" v-model="form.affiliation_status" class="maarif-input">
              <option value="murni">Murni (100%)</option>
              <option value="afiliasi">Afiliasi (50%)</option>
            </select>
          </AppField>
          <AppField label="Kecamatan" v-slot="{ id }">
            <input :id="id" v-model="form.district_name" type="text" class="maarif-input" placeholder="Nusawungu" />
          </AppField>
          <AppField label="Kepala Madrasah" v-slot="{ id }">
            <input :id="id" v-model="form.headmaster_name" type="text" class="maarif-input" />
          </AppField>
          <AppField label="No. HP / WA Kepala" v-slot="{ id }">
            <input :id="id" v-model="form.headmaster_phone" type="text" class="maarif-input" placeholder="081234567890" />
          </AppField>
          <AppField label="Telepon Sekolah" v-slot="{ id }">
            <input :id="id" v-model="form.phone" type="text" class="maarif-input" />
          </AppField>
          <AppField label="Email" v-slot="{ id }">
            <input :id="id" v-model="form.email" type="email" class="maarif-input" />
          </AppField>
          <AppField label="NPWP (Opsional)" v-slot="{ id }">
            <input :id="id" v-model="form.npwp" type="text" class="maarif-input font-mono-num" />
          </AppField>
          <AppField label="ID Pelanggan BRIVA" v-slot="{ id }">
            <input :id="id" v-model="form.briva_customer_id" type="text" class="maarif-input font-mono-num" />
          </AppField>
          <AppField label="Nomor VA BRIVA (15 digit)" v-slot="{ id }">
            <input :id="id" v-model="form.briva_number" type="text" class="maarif-input font-mono-num" />
          </AppField>
        </div>

        <AppField label="Alamat Lengkap" v-slot="{ id }">
          <input :id="id" v-model="form.address" type="text" class="maarif-input" />
        </AppField>

        <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
          <input v-model="form.is_active" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
          Madrasah Aktif
        </label>

        <!-- Soft Duplicate Warning Prompt -->
        <div
          v-if="similarCandidates.length > 0"
          role="alert"
          class="p-3.5 rounded-[12px] bg-[var(--warn-soft)] border border-[var(--warn)] space-y-2.5"
        >
          <div class="flex items-start gap-2 text-xs font-bold text-[var(--ink)]">
            <AlertTriangle class="w-4 h-4 text-[var(--warn)] shrink-0 mt-0.5" aria-hidden="true" />
            <span>Ditemukan {{ similarCandidates.length }} madrasah dengan kemiripan nama. Periksa agar tidak terjadi entri ganda:</span>
          </div>
          <ul class="space-y-1 text-xs text-[var(--ink-2)] pl-6 list-disc">
            <li v-for="cand in similarCandidates" :key="cand.counterparty_id">
              <span class="font-semibold">{{ cand.name }}</span>
              <span class="font-mono-num"> ({{ cand.code ?? '-' }})</span>
              · {{ cand.school_level ?? '-' }}
              · Kec. {{ cand.district_name ?? '-' }}
              <span v-if="cand.briva_number" class="font-mono-num"> · BRIVA {{ cand.briva_number }}</span>
            </li>
          </ul>
          <div class="flex flex-wrap items-center justify-end gap-2 pt-1">
            <AppButton
              type="button"
              size="sm"
              variant="gold"
              :loading="saveMutation.isPending.value"
              @click="
                confirmSimilarName = true;
                submitForm(true);
              "
            >
              Konfirmasi Tetap Simpan Sebagai Madrasah Berbeda
            </AppButton>
          </div>
        </div>

        <div
          v-else-if="formError"
          role="alert"
          class="p-3 rounded-[10px] bg-[var(--bad-soft)] text-[var(--bad)] text-xs font-medium"
        >
          {{ formError }}
        </div>
      </form>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton type="submit" form="master-school-form" variant="primary" :loading="saveMutation.isPending.value">
          Simpan Master Madrasah
        </AppButton>
      </template>
    </AppModal>

    <!-- Alias Drawer for School -->
    <AppDrawer
      v-model:open="aliasDrawerOpen"
      :title="`Alias Madrasah: ${activeSchool?.counterparty?.name ?? ''}`"
      subtitle="Daftar variasi penulisan nama madrasah pada Excel atau rekening koran BRI agar pencocokan tidak menduplikasi akun."
    >
      <div v-if="activeSchool" class="space-y-4">
        <form
          v-if="canManageSchools"
          class="maarif-card-sub p-4 space-y-3"
          novalidate
          @submit.prevent="
            newAliasName.trim() === ''
              ? (newAliasError = 'Nama alias wajib diisi.')
              : addAliasMutation.mutate()
          "
        >
          <AppField label="Tambah Alias Baru" required :error="newAliasError" hint="Contoh: MIS SIKANCO 01">
            <template #default="{ id }">
              <input :id="id" v-model="newAliasName" type="text" required class="maarif-input" placeholder="Variasi nama pada Excel / bank" />
            </template>
          </AppField>
          <div class="flex justify-end">
            <AppButton type="submit" size="sm" variant="primary" :loading="addAliasMutation.isPending.value">
              <Plus class="w-3.5 h-3.5" aria-hidden="true" />
              Tambah Alias
            </AppButton>
          </div>
        </form>

        <div
          v-if="!activeSchool.counterparty?.aliases || activeSchool.counterparty.aliases.length === 0"
          class="py-6 text-center text-sm text-[var(--muted)]"
        >
          Belum ada alias terdaftar untuk madrasah ini.
        </div>

        <ul v-else class="space-y-2">
          <li
            v-for="alias in activeSchool.counterparty.aliases"
            :key="alias.id"
            class="flex items-center justify-between gap-2 px-3.5 py-2.5 rounded-xl bg-[var(--card-2)] border border-[var(--line)]"
          >
            <div class="min-w-0">
              <div class="text-sm font-semibold text-[var(--ink)] truncate">{{ alias.alias_name }}</div>
              <div class="text-xs text-[var(--muted)]">Sumber: {{ alias.source }}</div>
            </div>
            <AppButton
              v-if="canManageSchools"
              size="sm"
              variant="ghost"
              :aria-label="`Hapus alias ${alias.alias_name}`"
              @click="
                removeAliasMutation.mutate({
                  counterpartyId: activeSchool.counterparty_id,
                  aliasId: alias.id,
                })
              "
            >
              <Trash2 class="w-3.5 h-3.5 text-[var(--bad)]" aria-hidden="true" />
            </AppButton>
          </li>
        </ul>
      </div>
    </AppDrawer>
  </div>
</template>
