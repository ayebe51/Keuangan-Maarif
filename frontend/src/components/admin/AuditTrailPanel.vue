<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { Eye, RefreshCw } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { fetchAuditLogDetail, fetchAuditLogs } from '@/services/adminApi';
import { extractApiError } from '@/services/api';
import { useNotificationStore } from '@/stores/notificationStore';
import type { AuditLogRecord } from '@/types/admin';
import { formatDateId } from '@/utils/date';

const notify = useNotificationStore();

const loading = ref(false);
const logs = ref<AuditLogRecord[]>([]);
const page = ref(1);
const totalPages = ref(1);
const search = ref('');
const actionFilter = ref('');
const dateFrom = ref('');
const dateTo = ref('');

const detailOpen = ref(false);
const detailLog = ref<AuditLogRecord | null>(null);

const columns: TableColumn[] = [
  { key: 'occurred_at', label: 'Waktu Kejadian' },
  { key: 'action', label: 'Aksi & Entitas' },
  { key: 'user', label: 'Aktor' },
  { key: 'notes', label: 'Catatan' },
  { key: 'actions', label: 'Detail', align: 'right' },
];

function asLog(row: Record<string, unknown>): AuditLogRecord {
  return row as unknown as AuditLogRecord;
}

async function loadLogs(targetPage = page.value) {
  loading.value = true;
  try {
    page.value = targetPage;
    const res = await fetchAuditLogs({
      page: targetPage,
      per_page: 25,
      search: search.value.trim() || undefined,
      action: actionFilter.value.trim() || undefined,
      date_from: dateFrom.value || undefined,
      date_to: dateTo.value || undefined,
    });
    logs.value = res.data ?? [];
    totalPages.value = res.last_page ?? 1;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    loading.value = false;
  }
}

async function openDetail(log: AuditLogRecord) {
  detailLog.value = log;
  detailOpen.value = true;
  try {
    detailLog.value = await fetchAuditLogDetail(log.id);
  } catch {
    // Keep existing summary payload if detail endpoint fails
  }
}

onMounted(() => {
  loadLogs(1);
});
</script>

<template>
  <div class="space-y-4">
    <AppCard>
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">Audit Trail Viewer (Read-Only)</h2>
          <p class="text-xs text-[var(--muted)] mt-0.5">
            Catatan permanen seluruh aktivitas akuntansi, approval, perubahan user, dan login organisasi aktif.
          </p>
        </div>
        <AppButton variant="secondary" size="sm" :loading="loading" @click="loadLogs(1)">
          <RefreshCw :size="15" />
          Muat Ulang
        </AppButton>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-4 gap-3 mb-4">
        <input
          v-model="search"
          type="search"
          aria-label="Cari catatan audit"
          class="maarif-input"
          placeholder="Cari catatan / model..."
          @keyup.enter="loadLogs(1)"
        />
        <input
          v-model="actionFilter"
          type="text"
          aria-label="Filter kode aksi audit"
          class="maarif-input"
          placeholder="Filter aksi (mis. JOURNAL_POSTED)"
          @keyup.enter="loadLogs(1)"
        />
        <input
          v-model="dateFrom"
          type="date"
          aria-label="Dari tanggal audit"
          class="maarif-input"
          @change="loadLogs(1)"
        />
        <input
          v-model="dateTo"
          type="date"
          aria-label="Sampai tanggal audit"
          class="maarif-input"
          @change="loadLogs(1)"
        />
      </div>

      <DataTable
        :columns="columns"
        :rows="logs as unknown as Record<string, unknown>[]"
        label="Daftar riwayat audit log sistem"
        empty-text="Belum ada log audit yang sesuai filter."
      >
        <template #cell-occurred_at="{ row }">
          <span class="whitespace-nowrap text-xs">{{ formatDateId(asLog(row).occurred_at) }}</span>
        </template>
        <template #cell-action="{ row }">
          <div class="space-y-0.5 text-xs">
            <StatusPill plain tone="info">{{ asLog(row).action }}</StatusPill>
            <p class="text-[var(--muted)]">
              {{ asLog(row).model_type ?? '-' }} {{ asLog(row).model_id ? `#${asLog(row).model_id}` : '' }}
            </p>
          </div>
        </template>
        <template #cell-user="{ row }">
          <span class="text-xs font-medium text-[var(--ink)]">
            {{ asLog(row).user?.name ?? 'Sistem / Automated' }}
          </span>
        </template>
        <template #cell-notes="{ row }">
          <span class="text-xs text-[var(--ink-2)]">{{ asLog(row).notes ?? '-' }}</span>
        </template>
        <template #cell-actions="{ row }">
          <AppButton variant="ghost" size="sm" @click="openDetail(asLog(row))">
            <Eye :size="14" />
            Inspeksi
          </AppButton>
        </template>
      </DataTable>

      <div
        v-if="totalPages > 1"
        class="mt-4 flex items-center justify-between text-xs text-[var(--muted)]"
      >
        <span>Halaman {{ page }} dari {{ totalPages }}</span>
        <div class="flex gap-2">
          <AppButton variant="secondary" size="sm" :disabled="page <= 1" @click="loadLogs(page - 1)">
            Sebelumnya
          </AppButton>
          <AppButton
            variant="secondary"
            size="sm"
            :disabled="page >= totalPages"
            @click="loadLogs(page + 1)"
          >
            Berikutnya
          </AppButton>
        </div>
      </div>
    </AppCard>

    <AppModal
      :open="detailOpen"
      wide
      :title="detailLog ? `Inspeksi Log #${detailLog.id}: ${detailLog.action}` : 'Detail Audit Log'"
      @close="detailOpen = false"
    >
      <div v-if="detailLog" class="space-y-3 text-xs">
        <p class="text-[var(--ink-2)]">{{ detailLog.notes ?? '-' }}</p>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <div class="space-y-1">
            <p class="font-semibold text-[var(--muted)]">Nilai Sebelum (old_values)</p>
            <pre class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 overflow-x-auto">{{ JSON.stringify(detailLog.old_values ?? {}, null, 2) }}</pre>
          </div>
          <div class="space-y-1">
            <p class="font-semibold text-[var(--muted)]">Nilai Sesudah (new_values)</p>
            <pre class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 overflow-x-auto">{{ JSON.stringify(detailLog.new_values ?? {}, null, 2) }}</pre>
          </div>
        </div>
      </div>
      <template #footer="{ close }">
        <AppButton variant="ghost" @click="close">Tutup</AppButton>
      </template>
    </AppModal>
  </div>
</template>
