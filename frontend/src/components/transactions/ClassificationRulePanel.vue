<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { ArrowDown, ArrowUp, Plus, RefreshCw, Trash2 } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppModal from '@/components/ui/AppModal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import AppField from '@/components/ui/AppField.vue';
import { fetchAccounts, fetchTransactionCategories } from '@/services/masterDataApi';
import {
  createClassificationRule,
  deleteClassificationRule,
  fetchClassificationRules,
  reorderClassificationRules,
  updateClassificationRule,
} from '@/services/transactionsApi';
import { extractApiError } from '@/services/api';
import { usePermission } from '@/composables/usePermission';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import { BUSINESS_TRANSACTION_TYPE_OPTIONS, type ClassificationRuleRecord } from '@/types/transactions';

const queryClient = useQueryClient();
const tenant = useTenantStore();
const notifications = useNotificationStore();
const { hasAnyPermission } = usePermission();

const canManage = computed(() => hasAnyPermission(['classification.review', 'classification.override']));
const canViewCoa = computed(() => hasAnyPermission(['coa.view', 'coa.manage']));
const canViewMaster = computed(() => hasAnyPermission(['master_data.view', 'master_data.manage']));
const search = ref('');

const rulesQuery = useQuery({
  queryKey: computed(() => ['classification-rules', tenant.activeOrganizationId, search.value]),
  queryFn: () => fetchClassificationRules({ q: search.value.trim() || undefined }),
});

const accountsQuery = useQuery({
  queryKey: computed(() => ['rule-postable-accounts', tenant.activeOrganizationId]),
  queryFn: () => fetchAccounts({ is_postable: true }),
  enabled: canViewCoa,
});

const categoriesQuery = useQuery({
  queryKey: computed(() => ['rule-categories', tenant.activeOrganizationId]),
  queryFn: () => fetchTransactionCategories({ is_active: true }),
  enabled: canViewMaster,
});

const rules = computed(() => rulesQuery.data.value ?? []);

const reorderMutation = useMutation({
  mutationFn: (ids: number[]) => reorderClassificationRules(ids),
  onSuccess: async () => {
    notifications.push('Prioritas aturan klasifikasi berhasil diperbarui.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['classification-rules'] });
  },
  onError: (err) => notifications.push(extractApiError(err).message, 'bad'),
});

function moveRule(index: number, delta: -1 | 1) {
  const list = [...rules.value];
  const targetIdx = index + delta;
  if (targetIdx < 0 || targetIdx >= list.length) return;
  const [moved] = list.splice(index, 1);
  list.splice(targetIdx, 0, moved);
  reorderMutation.mutate(list.map((r) => r.id));
}

const columns: TableColumn[] = [
  { key: 'priority', label: 'Prioritas', mono: true },
  { key: 'name', label: 'Nama Aturan' },
  { key: 'pattern', label: 'Pola & Tipe', mono: true },
  { key: 'direction', label: 'Arah' },
  { key: 'transaction_type', label: 'Hasil Klasifikasi' },
  { key: 'auto_post', label: 'Auto-Post' },
  { key: 'is_active', label: 'Status' },
  { key: 'actions', label: 'Aksi', align: 'right' },
];

// Create / Edit Modal
const modalOpen = ref(false);
const editingRule = ref<ClassificationRuleRecord | null>(null);
const form = reactive({
  name: '',
  priority: '50',
  rule_type: 'KEYWORD',
  direction: 'IN',
  pattern: '',
  pattern_type: 'contains',
  transaction_type: 'RECEIVABLE_PAYMENT',
  transaction_category_id: '',
  target_account_id: '',
  auto_post: false,
  is_active: true,
  description: '',
});
const errors = reactive<Record<string, string>>({});

const filteredTypeOptions = computed(() => {
  const dir = form.direction as 'IN' | 'OUT' | 'TRANSFER';
  return BUSINESS_TRANSACTION_TYPE_OPTIONS.filter((o) => o.allowedDirections.includes(dir));
});

function handleDirectionChange() {
  const valid = filteredTypeOptions.value.some((o) => o.value === form.transaction_type);
  if (!valid && filteredTypeOptions.value[0]) {
    form.transaction_type = filteredTypeOptions.value[0].value;
  }
}

function openCreate() {
  editingRule.value = null;
  form.name = '';
  form.priority = String((rules.value.length + 1) * 10);
  form.rule_type = 'KEYWORD';
  form.direction = 'IN';
  form.pattern = '';
  form.pattern_type = 'contains';
  form.transaction_type = 'RECEIVABLE_PAYMENT';
  form.transaction_category_id = '';
  form.target_account_id = '';
  form.auto_post = false;
  form.is_active = true;
  form.description = '';
  Object.keys(errors).forEach((k) => delete errors[k]);
  modalOpen.value = true;
}

function openEdit(rule: ClassificationRuleRecord) {
  editingRule.value = rule;
  form.name = rule.name;
  form.priority = String(rule.priority);
  form.rule_type = rule.rule_type || 'KEYWORD';
  form.direction = rule.direction || 'IN';
  form.pattern = rule.pattern;
  form.pattern_type = rule.pattern_type || 'contains';
  form.transaction_type = rule.transaction_type;
  form.transaction_category_id = rule.transaction_category_id ? String(rule.transaction_category_id) : '';
  form.target_account_id = rule.target_account_id ? String(rule.target_account_id) : '';
  form.auto_post = rule.auto_post;
  form.is_active = rule.is_active;
  form.description = rule.description ?? '';
  Object.keys(errors).forEach((k) => delete errors[k]);
  modalOpen.value = true;
}

const saveMutation = useMutation({
  mutationFn: async () => {
    const payload = {
      name: form.name.trim(),
      priority: Number(form.priority) || 100,
      rule_type: form.rule_type,
      direction: form.direction,
      pattern: form.pattern.trim(),
      pattern_type: form.pattern_type,
      transaction_type: form.transaction_type,
      transaction_category_id: form.transaction_category_id ? Number(form.transaction_category_id) : null,
      target_account_id: form.target_account_id ? Number(form.target_account_id) : null,
      auto_post: form.auto_post,
      is_active: form.is_active,
      description: form.description.trim() || null,
    };
    if (editingRule.value) {
      return updateClassificationRule(editingRule.value.id, payload);
    }
    return createClassificationRule(payload);
  },
  onSuccess: async () => {
    modalOpen.value = false;
    notifications.push(
      editingRule.value ? 'Aturan klasifikasi diperbarui.' : 'Aturan klasifikasi baru ditambahkan.',
      'good'
    );
    await queryClient.invalidateQueries({ queryKey: ['classification-rules'] });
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
  if (!form.name.trim()) errors.name = 'Nama aturan wajib diisi.';
  if (!form.pattern.trim()) errors.pattern = 'Pola teks / regex wajib diisi.';
  if (Object.keys(errors).length > 0) return;
  saveMutation.mutate();
}

const deleteTarget = ref<ClassificationRuleRecord | null>(null);
const deleteConfirmOpen = ref(false);
const deleteMutation = useMutation({
  mutationFn: (id: number) => deleteClassificationRule(id),
  onSuccess: async () => {
    deleteConfirmOpen.value = false;
    notifications.push('Aturan klasifikasi dihapus.', 'good');
    await queryClient.invalidateQueries({ queryKey: ['classification-rules'] });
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
      <div class="flex flex-wrap items-center gap-2.5">
        <label for="rule-search" class="visually-hidden">Cari aturan klasifikasi</label>
        <input
          id="rule-search"
          v-model="search"
          type="search"
          placeholder="Cari nama aturan atau kata kunci..."
          class="maarif-input !min-h-[36px] !text-xs w-[240px]"
        />
      </div>

      <div class="flex items-center gap-2">
        <AppButton size="sm" variant="secondary" :loading="rulesQuery.isFetching.value" @click="rulesQuery.refetch()">
          <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
          Segarkan
        </AppButton>
        <AppButton v-if="canManage" size="sm" variant="primary" @click="openCreate">
          <Plus class="w-3.5 h-3.5" aria-hidden="true" />
          Tambah Aturan
        </AppButton>
      </div>
    </div>

    <div v-if="rulesQuery.error.value" role="alert" class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] p-4 text-xs font-semibold">
      {{ extractApiError(rulesQuery.error.value).message }}
    </div>

    <div v-else-if="rulesQuery.isLoading.value" class="h-44 rounded-xl bg-[var(--card-2)] animate-pulse" aria-busy="true" />

    <DataTable
      v-else
      :columns="columns"
      :rows="rules as unknown as Record<string, unknown>[]"
      label="Tabel aturan klasifikasi transaksi bank"
      empty-text="Belum ada aturan klasifikasi tersimpan."
    >
      <template #cell-priority="{ row, value }">
        <div class="inline-flex items-center gap-1">
          <span class="font-bold text-[var(--ink)] w-7">{{ String(value) }}</span>
          <template v-if="canManage && !search.trim()">
            <AppButton
              size="sm"
              variant="ghost"
              :disabled="rules.findIndex((r) => r.id === (row as unknown as ClassificationRuleRecord).id) === 0 || reorderMutation.isPending.value"
              :aria-label="`Naikkan prioritas ${(row as unknown as ClassificationRuleRecord).name}`"
              @click="moveRule(rules.findIndex((r) => r.id === (row as unknown as ClassificationRuleRecord).id), -1)"
            >
              <ArrowUp class="w-3.5 h-3.5" aria-hidden="true" />
            </AppButton>
            <AppButton
              size="sm"
              variant="ghost"
              :disabled="rules.findIndex((r) => r.id === (row as unknown as ClassificationRuleRecord).id) === rules.length - 1 || reorderMutation.isPending.value"
              :aria-label="`Turunkan prioritas ${(row as unknown as ClassificationRuleRecord).name}`"
              @click="moveRule(rules.findIndex((r) => r.id === (row as unknown as ClassificationRuleRecord).id), 1)"
            >
              <ArrowDown class="w-3.5 h-3.5" aria-hidden="true" />
            </AppButton>
          </template>
        </div>
      </template>
      <template #cell-pattern="{ row, value }">
        <div class="text-xs">
          <span class="font-semibold text-[var(--ink)]">{{ String(value) }}</span>
          <span class="text-[var(--muted)] ml-1">({{ (row as unknown as ClassificationRuleRecord).pattern_type }})</span>
        </div>
      </template>
      <template #cell-direction="{ value }">
        <span :class="['text-xs font-semibold', value === 'IN' ? 'text-[var(--credit-text)]' : value === 'OUT' ? 'text-[var(--debit-text)]' : 'text-[var(--ink-2)]']">
          {{ value === 'IN' ? 'Kredit Masuk' : value === 'OUT' ? 'Debet Keluar' : String(value ?? 'Semua') }}
        </span>
      </template>
      <template #cell-auto_post="{ value }">
        <StatusPill :tone="value ? 'info' : 'neutral'" plain>
          {{ value ? 'Auto-Post' : 'Review' }}
        </StatusPill>
      </template>
      <template #cell-is_active="{ value }">
        <StatusPill :tone="value ? 'good' : 'neutral'">{{ value ? 'Aktif' : 'Nonaktif' }}</StatusPill>
      </template>
      <template #cell-actions="{ row }">
        <div v-if="canManage" class="inline-flex items-center justify-end gap-1.5">
          <AppButton size="sm" variant="ghost" @click="openEdit(row as unknown as ClassificationRuleRecord)">
            Ubah
          </AppButton>
          <AppButton
            size="sm"
            variant="danger"
            :aria-label="`Hapus aturan ${(row as unknown as ClassificationRuleRecord).name}`"
            @click="
              deleteTarget = row as unknown as ClassificationRuleRecord;
              deleteConfirmOpen = true;
            "
          >
            <Trash2 class="w-3.5 h-3.5" aria-hidden="true" />
          </AppButton>
        </div>
      </template>
    </DataTable>

    <AppModal
      v-if="canManage"
      v-model:open="modalOpen"
      :title="editingRule ? 'Ubah Aturan Klasifikasi' : 'Tambah Aturan Klasifikasi'"
      subtitle="Aturan dievaluasi berurutan dari angka prioritas terkecil hingga terbesar."
      wide
    >
      <form id="classification-rule-form" novalidate class="space-y-4" @submit.prevent="submitForm">
        <div class="grid sm:grid-cols-3 gap-4">
          <AppField label="Nama Aturan" required :error="errors.name" class="sm:col-span-2">
            <template #default="{ id, describedBy, invalid }">
              <input :id="id" v-model="form.name" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input" placeholder="Bunga Rekening BRI" />
            </template>
          </AppField>
          <AppField label="Prioritas" hint="Angka lebih kecil dievaluasi lebih dulu.">
            <template #default="{ id, describedBy }">
              <input :id="id" v-model="form.priority" type="number" min="1" :aria-describedby="describedBy" class="maarif-input font-mono-num" />
            </template>
          </AppField>
        </div>

        <div class="grid sm:grid-cols-3 gap-4">
          <AppField label="Arah Mutasi Bank" required>
            <template #default="{ id }">
              <select :id="id" v-model="form.direction" class="maarif-input" @change="handleDirectionChange">
                <option value="IN">IN (Kredit Bank Masuk)</option>
                <option value="OUT">OUT (Debet Bank Keluar)</option>
                <option value="TRANSFER">TRANSFER</option>
              </select>
            </template>
          </AppField>
          <AppField label="Jenis Aturan">
            <template #default="{ id }">
              <select :id="id" v-model="form.rule_type" class="maarif-input">
                <option value="KEYWORD">KEYWORD</option>
                <option value="EXACT_REFERENCE">EXACT_REFERENCE</option>
                <option value="REGEX">REGEX</option>
                <option value="COUNTERPARTY">COUNTERPARTY</option>
              </select>
            </template>
          </AppField>
          <AppField label="Tipe Pencocokan Pola">
            <template #default="{ id }">
              <select :id="id" v-model="form.pattern_type" class="maarif-input">
                <option value="contains">Mengandung (contains)</option>
                <option value="exact">Persis (exact)</option>
                <option value="starts_with">Diawali (starts_with)</option>
                <option value="ends_with">Diakhiri (ends_with)</option>
                <option value="regex">Regex</option>
              </select>
            </template>
          </AppField>
        </div>

        <AppField label="Pola Teks / Kata Kunci" required :error="errors.pattern">
          <template #default="{ id, describedBy, invalid }">
            <input :id="id" v-model="form.pattern" type="text" required :aria-describedby="describedBy" :aria-invalid="invalid" class="maarif-input font-mono-num" placeholder="BUNGA REKENING" />
          </template>
        </AppField>

        <div class="grid sm:grid-cols-3 gap-4">
          <AppField label="Tipe Transaksi Hasil" required>
            <template #default="{ id }">
              <select :id="id" v-model="form.transaction_type" class="maarif-input">
                <option v-for="opt in filteredTypeOptions" :key="opt.value" :value="opt.value">
                  {{ opt.label }}
                </option>
              </select>
            </template>
          </AppField>

          <AppField v-if="canViewMaster" label="Kategori Transaksi">
            <template #default="{ id }">
              <select :id="id" v-model="form.transaction_category_id" class="maarif-input">
                <option value="">Tidak ditentukan</option>
                <option v-for="cat in categoriesQuery.data.value ?? []" :key="cat.id" :value="String(cat.id)">
                  {{ cat.code }} - {{ cat.name }}
                </option>
              </select>
            </template>
          </AppField>

          <AppField v-if="canViewCoa" label="Akun COA Tujuan">
            <template #default="{ id }">
              <select :id="id" v-model="form.target_account_id" class="maarif-input">
                <option value="">Otomatis</option>
                <option v-for="acc in accountsQuery.data.value ?? []" :key="acc.id" :value="String(acc.id)">
                  {{ acc.code }} - {{ acc.name }}
                </option>
              </select>
            </template>
          </AppField>
        </div>

        <div class="flex flex-wrap gap-5 pt-1">
          <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
            <input v-model="form.auto_post" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
            Layak Auto-Post (hanya untuk aturan deterministik)
          </label>
          <label class="inline-flex items-center gap-2 text-xs font-semibold text-[var(--ink-2)] cursor-pointer">
            <input v-model="form.is_active" type="checkbox" class="w-4 h-4 accent-[var(--accent)]" />
            Aturan aktif
          </label>
        </div>
      </form>

      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close('cancel')">Batal</AppButton>
        <AppButton type="submit" form="classification-rule-form" variant="primary" :loading="saveMutation.isPending.value">
          Simpan Aturan
        </AppButton>
      </template>
    </AppModal>

    <ConfirmDialog
      v-if="canManage"
      v-model:open="deleteConfirmOpen"
      title="Hapus Aturan Klasifikasi"
      :message="`Yakin ingin menghapus aturan ${deleteTarget?.name ?? ''}?`"
      confirm-label="Hapus Aturan"
      variant="danger"
      :loading="deleteMutation.isPending.value"
      @confirm="deleteTarget && deleteMutation.mutate(deleteTarget.id)"
    />
  </AppCard>
</template>
