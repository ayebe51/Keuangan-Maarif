<script setup lang="ts">
import { ref, watch } from 'vue';
import { ArrowRight, FileSearch, Layers } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppDrawer from '@/components/ui/AppDrawer.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { extractApiError } from '@/services/api';
import { fetchForensicDrillDown } from '@/services/reportsApi';
import type { DrillDownResultPayload, DrillDownTargetType } from '@/types/reports';

const props = defineProps<{
  open: boolean;
  targetType: DrillDownTargetType | null;
  targetId: number | null;
  dateFrom?: string;
  dateTo?: string;
  asOfDate?: string;
  fiscalPeriodId?: number;
}>();

const emit = defineEmits<{
  close: [];
  navigate: [targetType: DrillDownTargetType, targetId: number];
}>();

const loading = ref(false);
const errorMsg = ref<string | null>(null);
const payload = ref<DrillDownResultPayload | null>(null);

async function loadTrace() {
  if (!props.open || !props.targetType || !props.targetId) return;
  loading.value = true;
  errorMsg.value = null;
  try {
    payload.value = await fetchForensicDrillDown({
      target_type: props.targetType,
      target_id: props.targetId,
      date_from: props.dateFrom || undefined,
      date_to: props.dateTo || undefined,
      as_of_date: props.asOfDate || undefined,
      fiscal_period_id: props.fiscalPeriodId,
    });
  } catch (err) {
    errorMsg.value = extractApiError(err).message;
  } finally {
    loading.value = false;
  }
}

watch(
  () => [props.open, props.targetType, props.targetId],
  () => {
    loadTrace();
  },
  { immediate: true }
);
</script>

<template>
  <AppDrawer
    :open="open"
    title="Audit Trail Forensik (4 Level)"
    :subtitle="targetType && targetId ? `Target: ${targetType} #${targetId}` : undefined"
    @close="emit('close')"
  >
    <div v-if="loading" class="py-8 text-center text-sm text-[var(--muted)]">
      Menelusuri jejak audit 4 level dari laporan ke dokumen sumber dan mutasi bank...
    </div>

    <div
      v-else-if="errorMsg"
      role="alert"
      class="rounded-xl bg-[var(--bad-soft)] p-4 text-xs text-[var(--bad)]"
    >
      {{ errorMsg }}
    </div>

    <div v-else-if="payload" class="space-y-4 text-xs">
      <div class="rounded-xl border border-[var(--accent)]/25 bg-[var(--accent-soft)] p-3.5 space-y-1">
        <div class="flex items-center justify-between gap-2">
          <span class="font-semibold text-[var(--ink)] flex items-center gap-1.5">
            <FileSearch :size="15" />
            Level 1: Target Laporan
          </span>
          <StatusPill tone="good" plain>{{ targetType }} #{{ targetId }}</StatusPill>
        </div>
        <p class="text-[var(--ink-2)]">
          {{ payload.target?.label ?? JSON.stringify(payload.target ?? {}) }}
        </p>
      </div>

      <div v-if="Array.isArray(payload.journal_entries)" class="space-y-2">
        <h3 class="font-semibold uppercase tracking-wide text-[var(--muted)] flex items-center gap-1.5">
          <Layers :size="14" />
          Level 2: Jurnal GL Posted ({{ payload.journal_entries.length }})
        </h3>
        <div
          v-for="(je, idx) in payload.journal_entries"
          :key="idx"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 flex items-center justify-between gap-2"
        >
          <div class="min-w-0">
            <p class="font-mono-num font-semibold text-[var(--ink)]">
              {{ je.entry_number ?? `Jurnal #${je.id}` }}
            </p>
            <p class="text-[var(--muted)] truncate">{{ je.description ?? '-' }}</p>
          </div>
          <AppButton
            v-if="typeof je.id === 'number'"
            variant="ghost"
            size="sm"
            @click="emit('navigate', 'journal_entry', Number(je.id))"
          >
            Trace <ArrowRight :size="13" />
          </AppButton>
        </div>
      </div>

      <div v-if="Array.isArray(payload.sources)" class="space-y-2">
        <h3 class="font-semibold uppercase tracking-wide text-[var(--muted)]">
          Level 3: Sumber Domain ({{ payload.sources.length }})
        </h3>
        <pre class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 overflow-x-auto text-xs">{{ JSON.stringify(payload.sources, null, 2) }}</pre>
      </div>

      <div v-if="Array.isArray(payload.bank_transactions)" class="space-y-2">
        <h3 class="font-semibold uppercase tracking-wide text-[var(--muted)]">
          Level 4: Mutasi Bank &amp; Baris Impor Mentah ({{ payload.bank_transactions.length }})
        </h3>
        <pre class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 overflow-x-auto text-xs">{{ JSON.stringify(payload.bank_transactions, null, 2) }}</pre>
      </div>

      <details class="rounded-xl border border-[var(--line)] p-3">
        <summary class="cursor-pointer font-semibold text-[var(--ink-2)]">
          Lihat Payload Forensik Lengkap (JSON)
        </summary>
        <pre class="mt-2 overflow-x-auto text-xs text-[var(--muted)]">{{ JSON.stringify(payload, null, 2) }}</pre>
      </details>
    </div>

    <template #footer="{ close }">
      <AppButton variant="ghost" @click="close()">Tutup</AppButton>
    </template>
  </AppDrawer>
</template>
