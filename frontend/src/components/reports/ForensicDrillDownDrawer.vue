<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ArrowRight, FileSearch, Layers } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppDrawer from '@/components/ui/AppDrawer.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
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

const { formatRupiah } = useMoney();
const loading = ref(false);
const errorMsg = ref<string | null>(null);
const payload = ref<DrillDownResultPayload | null>(null);

const level1Summary = computed(() => {
  const p = payload.value;
  if (!p) return null;
  if (p.target?.label) {
    return { title: String(p.target.label), detail: null as string | null };
  }
  if (p.account) {
    const acc = p.account;
    return {
      title: `${acc.code ?? ''} — ${acc.name ?? ''}`.trim(),
      detail: `Saldo Akhir: ${formatRupiah(acc.ending_balance ?? '0.00')} (Mutasi Debet ${formatRupiah(acc.period_debit ?? '0.00')} / Kredit ${formatRupiah(acc.period_credit ?? '0.00')})`,
    };
  }
  if (p.fund) {
    const fund = p.fund;
    return {
      title: `${fund.code ?? ''} — ${fund.name ?? ''}`.trim(),
      detail: [fund.account_code ? `Akun ${fund.account_code}` : null, fund.program_name].filter(Boolean).join(' · ') || null,
    };
  }
  if (p.receivable) {
    const rec = p.receivable;
    return {
      title: `${rec.receivable_number ?? `Piutang #${rec.id ?? ''}`}${rec.counterparty?.name ? ` — ${rec.counterparty.name}` : ''}`,
      detail: `Tagihan: ${formatRupiah(rec.original_amount ?? '0.00')} · Sisa: ${formatRupiah(rec.outstanding_amount ?? '0.00')} (${rec.status ?? '-'})`,
    };
  }
  if (p.journal_entry) {
    const je = p.journal_entry as Record<string, unknown>;
    return {
      title: String(je.entry_number ?? `Jurnal #${je.id ?? ''}`),
      detail: `${String(je.entry_date ?? '')} — ${String(je.description ?? '-')}`,
    };
  }
  if (p.bank_transaction) {
    const btx = p.bank_transaction as Record<string, unknown>;
    return {
      title: `${String(btx.bank_name ?? 'Bank')} · ${String(btx.transaction_date ?? '')} (${String(btx.direction ?? '-')})`,
      detail: `${formatRupiah(String(btx.amount ?? '0.00'))} — ${String(btx.description ?? '-')}`,
    };
  }
  return { title: `${props.targetType ?? 'target'} #${props.targetId ?? ''}`, detail: null };
});

interface JournalCardItem {
  id?: number;
  entry_number: string;
  subtitle: string;
  amountLabel?: string;
}

const level2Journals = computed<JournalCardItem[]>(() => {
  const p = payload.value;
  if (!p) return [];

  if (Array.isArray(p.journal_entries)) {
    return p.journal_entries.map((je) => ({
      id: typeof je.id === 'number' ? je.id : undefined,
      entry_number: String(je.entry_number ?? `Jurnal #${je.id ?? '-'}`),
      subtitle: String(je.description ?? je.entry_date ?? '-'),
    }));
  }

  if (Array.isArray(p.movements)) {
    return p.movements.map((m) => {
      const je = (m.journal_entry ?? {}) as Record<string, unknown>;
      const dr = String(m.debit ?? '0.00');
      const cr = String(m.credit ?? '0.00');
      return {
        id: typeof je.id === 'number' ? je.id : undefined,
        entry_number: String(je.entry_number ?? `Mutasi #${m.id ?? m.journal_line_id ?? '-'}`),
        subtitle: `${String(je.entry_date ?? m.entry_date ?? '')} — ${String(m.description ?? je.description ?? '-')}`.trim(),
        amountLabel: `Dr ${formatRupiah(dr)} / Cr ${formatRupiah(cr)}`,
      };
    });
  }

  if (p.journal_entry) {
    const je = p.journal_entry as Record<string, unknown>;
    return [
      {
        id: typeof je.id === 'number' ? je.id : undefined,
        entry_number: String(je.entry_number ?? `Jurnal #${je.id ?? '-'}`),
        subtitle: String(je.description ?? '-'),
        amountLabel:
          je.total_debit !== undefined
            ? `Dr ${formatRupiah(String(je.total_debit))} / Cr ${formatRupiah(String(je.total_credit ?? '0.00'))}`
            : undefined,
      },
    ];
  }

  if (Array.isArray(p.allocations)) {
    return p.allocations.map((a) => ({
      id: typeof a.journal_entry_id === 'number' ? a.journal_entry_id : undefined,
      entry_number: a.journal_entry_id ? `Jurnal #${a.journal_entry_id}` : `Alokasi #${a.id ?? '-'}`,
      subtitle: `Alokasi ${String(a.allocation_date ?? '')} (${String(a.status ?? '-')})`,
      amountLabel: formatRupiah(String(a.allocated_amount ?? '0.00')),
    }));
  }

  return [];
});

function collectEvidenceChains(p: DrillDownResultPayload): Array<Record<string, unknown>> {
  const chains: Array<Record<string, unknown>> = [];
  const pushAll = (arr: unknown) => {
    if (Array.isArray(arr)) {
      for (const item of arr) {
        if (item && typeof item === 'object') {
          chains.push(item as Record<string, unknown>);
        }
      }
    }
  };
  pushAll(p.evidence_chain);
  pushAll(p.receivable?.evidence_chain);
  if (Array.isArray(p.movements)) {
    for (const m of p.movements) {
      pushAll((m as Record<string, unknown>).evidence_chain);
    }
  }
  if (Array.isArray(p.allocations)) {
    for (const a of p.allocations) {
      pushAll((a as Record<string, unknown>).evidence_chain);
    }
  }
  return chains;
}

const level3Sources = computed<Array<Record<string, unknown>>>(() => {
  const p = payload.value;
  if (!p) return [];
  if (Array.isArray(p.sources) && p.sources.length > 0) return p.sources;
  const items: Array<Record<string, unknown>> = [];
  if (p.business_transaction && typeof p.business_transaction === 'object') {
    items.push({ source_type: 'business_transaction', ...p.business_transaction });
  }
  for (const ev of collectEvidenceChains(p)) {
    items.push(ev);
  }
  return items;
});

const level4BankRows = computed<Array<Record<string, unknown>>>(() => {
  const p = payload.value;
  if (!p) return [];
  if (Array.isArray(p.bank_transactions) && p.bank_transactions.length > 0) return p.bank_transactions;
  const rows: Array<Record<string, unknown>> = [];
  if (p.raw_source || p.bank_transaction) {
    rows.push({
      bank_transaction: p.bank_transaction ?? null,
      raw_source: p.raw_source ?? null,
    });
  }
  for (const ev of collectEvidenceChains(p)) {
    if (ev.bank_transaction || ev.raw_source) {
      rows.push({
        bank_transaction: ev.bank_transaction ?? null,
        raw_source: ev.raw_source ?? null,
      });
    }
  }
  return rows;
});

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
        <p class="font-semibold text-[var(--ink)]">
          {{ level1Summary?.title }}
        </p>
        <p v-if="level1Summary?.detail" class="text-[var(--ink-2)]">
          {{ level1Summary.detail }}
        </p>
      </div>

      <div v-if="level2Journals.length > 0" class="space-y-2">
        <h3 class="font-semibold uppercase tracking-wide text-[var(--muted)] flex items-center gap-1.5">
          <Layers :size="14" />
          Level 2: Jurnal GL Posted ({{ level2Journals.length }})
        </h3>
        <div
          v-for="(je, idx) in level2Journals"
          :key="idx"
          class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 flex items-center justify-between gap-2"
        >
          <div class="min-w-0">
            <p class="font-mono-num font-semibold text-[var(--ink)]">
              {{ je.entry_number }}
            </p>
            <p class="text-[var(--muted)] truncate">{{ je.subtitle }}</p>
            <p v-if="je.amountLabel" class="font-mono-num text-[var(--ink-2)] mt-0.5">
              {{ je.amountLabel }}
            </p>
          </div>
          <AppButton
            v-if="typeof je.id === 'number'"
            variant="ghost"
            size="sm"
            @click="emit('navigate', 'journal_entry', je.id)"
          >
            Trace <ArrowRight :size="13" />
          </AppButton>
        </div>
      </div>

      <div v-if="level3Sources.length > 0" class="space-y-2">
        <h3 class="font-semibold uppercase tracking-wide text-[var(--muted)]">
          Level 3: Sumber Domain ({{ level3Sources.length }})
        </h3>
        <pre class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 overflow-x-auto text-xs">{{ JSON.stringify(level3Sources, null, 2) }}</pre>
      </div>

      <div v-if="level4BankRows.length > 0" class="space-y-2">
        <h3 class="font-semibold uppercase tracking-wide text-[var(--muted)]">
          Level 4: Mutasi Bank &amp; Baris Impor Mentah ({{ level4BankRows.length }})
        </h3>
        <pre class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 overflow-x-auto text-xs">{{ JSON.stringify(level4BankRows, null, 2) }}</pre>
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
