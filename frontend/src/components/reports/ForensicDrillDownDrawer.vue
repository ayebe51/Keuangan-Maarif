<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ArrowRight, Building2, FileSearch, FileSpreadsheet, Layers, Receipt } from 'lucide-vue-next';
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

function safeStr(val: unknown, fallback = '—'): string {
  if (val === null || val === undefined || val === '') return fallback;
  return String(val);
}

function safeMoney(val: unknown): string | null {
  if (val === null || val === undefined || val === '') return null;
  const s = String(val).trim();
  if (!/^-?\d+(?:\.\d+)?$/.test(s)) return null;
  return formatRupiah(s);
}

const SOURCE_TYPE_LABELS: Record<string, string> = {
  business_transaction: 'Transaksi Bisnis',
  fund_allocation: 'Alokasi Dana Program',
  fund_realization: 'Realisasi / Pencairan Dana',
  fund_return: 'Pengembalian Dana',
  receivable: 'Faktur Piutang Madrasah',
  receivable_allocation: 'Alokasi Pembayaran Piutang',
  reconciliation_adjustment: 'Penyesuaian Rekonsiliasi Bank',
  payroll_run: 'Perhitungan Honorarium / Payroll Run',
  payroll_disbursement: 'Pencairan Honorarium / Payroll',
  opening_balance: 'Saldo Awal (Opening Balance)',
  opening_balance_source: 'Sumber Saldo Awal',
};

function sourceTypeLabel(rawType: string): string {
  return SOURCE_TYPE_LABELS[rawType] ?? rawType.replace(/_/g, ' ');
}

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
      detail:
        [fund.account_code ? `Akun ${fund.account_code}` : null, fund.program_name]
          .filter(Boolean)
          .join(' · ') || null,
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

interface StructuredDomainCard {
  key: string;
  sourceType: string;
  label: string;
  sourceId: string;
  legRole: string | null;
  documentNumber: string | null;
  date: string | null;
  amountLabel: string | null;
  status: string | null;
  entityLine: string | null;
  description: string | null;
  extraFields: Array<{ label: string; value: string }>;
  navigateTarget?: { type: DrillDownTargetType; id: number } | null;
}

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

function buildDomainCard(ev: Record<string, unknown>, idx: number): StructuredDomainCard {
  const rawType = String(ev.source_type ?? 'domain_record');
  const sourceId = ev.source_id !== undefined && ev.source_id !== null ? String(ev.source_id) : '—';
  const legRole = ev.leg_role ? String(ev.leg_role) : null;
  const domain = (ev.domain_record && typeof ev.domain_record === 'object'
    ? ev.domain_record
    : null) as Record<string, unknown> | null;
  const bt = (ev.business_transaction && typeof ev.business_transaction === 'object'
    ? ev.business_transaction
    : rawType === 'business_transaction' && !domain
      ? ev
      : null) as Record<string, unknown> | null;

  const extraFields: Array<{ label: string; value: string }> = [];
  let documentNumber: string | null = null;
  let date: string | null = null;
  let amountLabel: string | null = null;
  let status: string | null = null;
  let entityLine: string | null = null;
  let description: string | null = null;
  let navigateTarget: { type: DrillDownTargetType; id: number } | null = null;

  if (domain) {
    const dType = String(domain.type ?? rawType);
    if (dType === 'receivable_allocation') {
      documentNumber = domain.receivable_number ? `Faktur ${String(domain.receivable_number)}` : `Alokasi #${safeStr(domain.id)}`;
      date = domain.allocation_date ? String(domain.allocation_date) : null;
      amountLabel = safeMoney(domain.allocated_amount ?? domain.amount);
      entityLine = domain.counterparty_name ? String(domain.counterparty_name) : null;
    } else if (dType === 'receivable') {
      documentNumber = domain.receivable_number ? String(domain.receivable_number) : `Piutang #${safeStr(domain.id)}`;
      date = domain.issue_date ? String(domain.issue_date) : null;
      amountLabel = safeMoney(domain.original_amount);
      entityLine = domain.counterparty_name ? String(domain.counterparty_name) : null;
      if (typeof domain.id === 'number' && domain.id > 0) {
        navigateTarget = { type: 'receivable', id: domain.id };
      }
    } else if (dType === 'fund_allocation') {
      documentNumber = domain.allocation_number ? String(domain.allocation_number) : `Alokasi Dana #${safeStr(domain.id)}`;
      date = domain.allocation_date ? String(domain.allocation_date) : null;
      amountLabel = safeMoney(domain.allocated_amount);
      entityLine = [domain.fund_code, domain.fund_name].filter(Boolean).join(' — ') || null;
    } else if (dType === 'fund_realization') {
      documentNumber = domain.realization_number ? String(domain.realization_number) : `Realisasi #${safeStr(domain.id)}`;
      date = domain.realization_date ? String(domain.realization_date) : null;
      amountLabel = safeMoney(domain.amount);
      entityLine = domain.fund_code ? `Dana ${String(domain.fund_code)}` : null;
    } else if (dType === 'fund_return') {
      documentNumber = domain.return_number ? String(domain.return_number) : `Pengembalian #${safeStr(domain.id)}`;
      date = domain.return_date ? String(domain.return_date) : null;
      amountLabel = safeMoney(domain.amount);
      entityLine = domain.fund_code ? `Dana ${String(domain.fund_code)}` : null;
    } else if (dType === 'reconciliation_adjustment') {
      documentNumber = domain.reconciliation_number ? String(domain.reconciliation_number) : `Penyesuaian #${safeStr(domain.id)}`;
      amountLabel = safeMoney(domain.amount);
      if (domain.item_type) extraFields.push({ label: 'Tipe Item', value: String(domain.item_type) });
    } else if (dType === 'payroll_run') {
      documentNumber = domain.run_number ? String(domain.run_number) : `Payroll Run #${safeStr(domain.id)}`;
      date = domain.accrual_date ? String(domain.accrual_date) : null;
      amountLabel = safeMoney(domain.net_payable ?? domain.recognized_expense);
      if (domain.attendance_period_code) {
        extraFields.push({ label: 'Periode Absensi', value: String(domain.attendance_period_code) });
      }
      if (domain.recognized_expense) {
        const exp = safeMoney(domain.recognized_expense);
        if (exp) extraFields.push({ label: 'Beban Diakui', value: exp });
      }
    } else if (dType === 'payroll_disbursement') {
      documentNumber = domain.disbursement_number ? String(domain.disbursement_number) : `Pencairan #${safeStr(domain.id)}`;
      date = domain.disbursement_date ? String(domain.disbursement_date) : null;
      amountLabel = safeMoney(domain.total_amount);
      if (domain.run_number) extraFields.push({ label: 'Payroll Run', value: String(domain.run_number) });
    } else if (dType === 'opening_balance_source' || dType === 'opening_balance') {
      documentNumber = `Saldo Awal #${safeStr(domain.id)}`;
      date = domain.effective_date ? String(domain.effective_date) : null;
      amountLabel = safeMoney(domain.amount);
      description = domain.description ? String(domain.description) : null;
      if (domain.direction) extraFields.push({ label: 'Arah', value: String(domain.direction) });
    }
  }

  if (bt) {
    if (!documentNumber && bt.transaction_number) documentNumber = String(bt.transaction_number);
    if (!date && bt.transaction_date) date = String(bt.transaction_date);
    if (!amountLabel && bt.amount !== undefined) amountLabel = safeMoney(bt.amount);
    if (!status && bt.status) status = String(bt.status);
    if (!description && bt.description) description = String(bt.description);
    if (bt.transaction_number && domain) {
      extraFields.push({ label: 'No. Transaksi Bisnis', value: String(bt.transaction_number) });
    }
    if (bt.transaction_type) extraFields.push({ label: 'Tipe Transaksi', value: String(bt.transaction_type) });
    if (bt.category_name || bt.category_code) {
      extraFields.push({
        label: 'Kategori',
        value: [bt.category_code, bt.category_name].filter(Boolean).join(' — '),
      });
    }
    if (bt.target_account_code) extraFields.push({ label: 'Akun Target', value: String(bt.target_account_code) });
    if (bt.fund_code && !entityLine) entityLine = `Dana ${String(bt.fund_code)}`;
  }

  return {
    key: `${rawType}-${sourceId}-${idx}`,
    sourceType: rawType,
    label: sourceTypeLabel(rawType),
    sourceId,
    legRole,
    documentNumber,
    date,
    amountLabel,
    status,
    entityLine,
    description,
    extraFields,
    navigateTarget,
  };
}

const level3Sources = computed<StructuredDomainCard[]>(() => {
  const p = payload.value;
  if (!p) return [];
  const rawList: Array<Record<string, unknown>> = [];
  if (Array.isArray(p.sources) && p.sources.length > 0) {
    rawList.push(...p.sources);
  } else {
    if (p.business_transaction && typeof p.business_transaction === 'object') {
      rawList.push({
        source_type: 'business_transaction',
        source_id: (p.business_transaction as Record<string, unknown>).id,
        business_transaction: p.business_transaction,
      });
    }
    rawList.push(...collectEvidenceChains(p));
  }
  return rawList.map((ev, idx) => buildDomainCard(ev, idx));
});

interface StructuredBankEvidence {
  key: string;
  bankTxId: number | null;
  bankName: string | null;
  accountNumber: string | null;
  transactionDate: string | null;
  direction: string | null;
  amountLabel: string | null;
  referenceNumber: string | null;
  description: string | null;
  reconciliationStatus: string | null;
  fingerprint: string | null;
  rawSource: {
    sourceFile: string | null;
    sourceSheet: string | null;
    sourceRow: string | null;
    rowFingerprint: string | null;
    rawEntries: Array<{ key: string; value: string }>;
  } | null;
}

function normalizeRawDataEntries(rawData: unknown): Array<{ key: string; value: string }> {
  if (!rawData || typeof rawData !== 'object' || Array.isArray(rawData)) return [];
  return Object.entries(rawData as Record<string, unknown>)
    .filter(([, v]) => v !== null && v !== undefined && v !== '')
    .slice(0, 12)
    .map(([k, v]) => ({
      key: k.replace(/_/g, ' '),
      value: typeof v === 'object' ? '[data terstruktur]' : String(v),
    }));
}

function buildBankEvidence(
  btxRaw: Record<string, unknown> | null,
  rawSrcRaw: Record<string, unknown> | null,
  idx: number
): StructuredBankEvidence {
  const btx = btxRaw ?? null;
  const rs = rawSrcRaw ?? null;

  return {
    key: `bank-${btx?.id ?? 'none'}-${rs?.raw_source_id ?? idx}-${idx}`,
    bankTxId: typeof btx?.id === 'number' && btx.id > 0 ? btx.id : null,
    bankName: btx?.bank_name ? String(btx.bank_name) : null,
    accountNumber: btx?.account_number ? String(btx.account_number) : null,
    transactionDate: btx?.transaction_date ? String(btx.transaction_date) : null,
    direction: btx?.direction ? String(btx.direction) : null,
    amountLabel: btx?.amount !== undefined ? safeMoney(btx.amount) : null,
    referenceNumber: btx?.reference_number ? String(btx.reference_number) : null,
    description: btx?.description ? String(btx.description) : null,
    reconciliationStatus: btx?.reconciliation_status ? String(btx.reconciliation_status) : null,
    fingerprint: btx?.fingerprint ? String(btx.fingerprint) : null,
    rawSource: rs
      ? {
          sourceFile: safeStr(rs.source_file ?? rs.import_filename, ''),
          sourceSheet: rs.source_sheet ? String(rs.source_sheet) : null,
          sourceRow: rs.source_row !== undefined && rs.source_row !== null ? String(rs.source_row) : null,
          rowFingerprint: rs.row_fingerprint ? String(rs.row_fingerprint) : null,
          rawEntries: normalizeRawDataEntries(rs.raw_data),
        }
      : null,
  };
}

const level4BankRows = computed<StructuredBankEvidence[]>(() => {
  const p = payload.value;
  if (!p) return [];
  const items: StructuredBankEvidence[] = [];

  if (Array.isArray(p.bank_transactions) && p.bank_transactions.length > 0) {
    p.bank_transactions.forEach((btx, idx) => {
      items.push(buildBankEvidence(btx, null, idx));
    });
    return items;
  }

  if (p.bank_transaction || p.raw_source) {
    items.push(
      buildBankEvidence(
        (p.bank_transaction as Record<string, unknown>) ?? null,
        (p.raw_source as Record<string, unknown>) ?? null,
        0
      )
    );
  }

  collectEvidenceChains(p).forEach((ev, idx) => {
    if (ev.bank_transaction || ev.raw_source) {
      items.push(
        buildBankEvidence(
          (ev.bank_transaction as Record<string, unknown>) ?? null,
          (ev.raw_source as Record<string, unknown>) ?? null,
          idx + 1
        )
      );
    }
  });

  return items;
});

async function loadTrace() {
  if (!props.open || !props.targetType || !props.targetId) return;
  loading.value = true;
  errorMsg.value = null;
  payload.value = null;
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

    <div v-else-if="payload" data-testid="forensic-drawer-body" class="space-y-4 text-xs">
      <!-- Level 1: Ringkasan Target Laporan -->
      <section class="rounded-xl border border-[var(--accent)]/25 bg-[var(--accent-soft)] p-3.5 space-y-1">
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
      </section>

      <!-- Level 2: Jurnal & Baris GL Posted -->
      <section class="space-y-2">
        <h3 class="font-semibold uppercase tracking-wide text-[var(--muted)] flex items-center gap-1.5">
          <Layers :size="14" />
          Level 2: Jurnal GL Posted ({{ level2Journals.length }})
        </h3>
        <div v-if="level2Journals.length > 0" class="space-y-2">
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
        <p v-else class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 text-[var(--muted)] italic">
          Tidak ada jurnal GL terkait untuk rentang filter ini.
        </p>
      </section>

      <!-- Level 3: Sumber Domain (Terstruktur, ZERO Raw JSON) -->
      <section class="space-y-2" data-testid="forensic-level3-sources">
        <h3 class="font-semibold uppercase tracking-wide text-[var(--muted)] flex items-center gap-1.5">
          <Receipt :size="14" />
          Level 3: Sumber Domain ({{ level3Sources.length }})
        </h3>
        <div v-if="level3Sources.length > 0" class="space-y-2.5">
          <article
            v-for="src in level3Sources"
            :key="src.key"
            class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 space-y-2"
          >
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="flex flex-wrap items-center gap-1.5">
                <StatusPill plain tone="good">{{ src.label }}</StatusPill>
                <span class="font-mono-num text-[11px] text-[var(--muted)]">
                  {{ src.sourceType }} #{{ src.sourceId }}
                </span>
                <StatusPill v-if="src.legRole" plain tone="neutral">{{ src.legRole }}</StatusPill>
              </div>
              <span v-if="src.amountLabel" class="font-mono-num font-bold text-[var(--ink)]">
                {{ src.amountLabel }}
              </span>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-1 text-[11px]">
              <p v-if="src.documentNumber">
                <span class="text-[var(--muted)]">Dokumen: </span>
                <span class="font-mono-num font-semibold text-[var(--ink)]">{{ src.documentNumber }}</span>
              </p>
              <p v-if="src.date">
                <span class="text-[var(--muted)]">Tanggal: </span>
                <span class="font-mono-num text-[var(--ink)]">{{ src.date }}</span>
              </p>
              <p v-if="src.entityLine">
                <span class="text-[var(--muted)]">Entitas / Dana: </span>
                <span class="text-[var(--ink)]">{{ src.entityLine }}</span>
              </p>
              <p v-if="src.status">
                <span class="text-[var(--muted)]">Status: </span>
                <span class="font-semibold text-[var(--ink)]">{{ src.status }}</span>
              </p>
              <p v-for="ef in src.extraFields" :key="ef.label">
                <span class="text-[var(--muted)]">{{ ef.label }}: </span>
                <span class="text-[var(--ink)]">{{ ef.value }}</span>
              </p>
            </div>

            <p v-if="src.description" class="text-[11px] text-[var(--ink-2)] border-t border-[var(--line)] pt-1.5">
              {{ src.description }}
            </p>

            <div v-if="src.navigateTarget" class="flex justify-end pt-1">
              <AppButton
                variant="ghost"
                size="sm"
                @click="emit('navigate', src.navigateTarget.type, src.navigateTarget.id)"
              >
                Telusuri Sumber <ArrowRight :size="13" />
              </AppButton>
            </div>
          </article>
        </div>
        <p v-else class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 text-[var(--muted)] italic">
          Tidak ada catatan sumber domain terhubung pada entri ini.
        </p>
      </section>

      <!-- Level 4: Mutasi Bank & Baris Impor Mentah (Terstruktur, ZERO Raw JSON) -->
      <section class="space-y-2" data-testid="forensic-level4-bank">
        <h3 class="font-semibold uppercase tracking-wide text-[var(--muted)] flex items-center gap-1.5">
          <Building2 :size="14" />
          Level 4: Mutasi Bank &amp; Baris Impor Mentah ({{ level4BankRows.length }})
        </h3>
        <div v-if="level4BankRows.length > 0" class="space-y-2.5">
          <article
            v-for="row in level4BankRows"
            :key="row.key"
            class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 space-y-2.5"
          >
            <!-- Bank Transaction Metadata -->
            <div v-if="row.bankTxId || row.amountLabel || row.description" class="space-y-1.5">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-1.5">
                  <StatusPill
                    v-if="row.direction"
                    plain
                    :tone="row.direction === 'IN' ? 'good' : 'warn'"
                  >
                    {{ row.direction === 'IN' ? 'Kas Masuk (IN)' : 'Kas Keluar (OUT)' }}
                  </StatusPill>
                  <span class="font-semibold text-[var(--ink)]">
                    {{ row.bankName || 'Mutasi Bank' }}
                  </span>
                  <span v-if="row.accountNumber" class="font-mono-num text-[11px] text-[var(--muted)]">
                    ({{ row.accountNumber }})
                  </span>
                </div>
                <span v-if="row.amountLabel" class="font-mono-num font-bold text-[var(--ink)]">
                  {{ row.amountLabel }}
                </span>
              </div>

              <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-1 text-[11px]">
                <p v-if="row.transactionDate">
                  <span class="text-[var(--muted)]">Tanggal Bank: </span>
                  <span class="font-mono-num text-[var(--ink)]">{{ row.transactionDate }}</span>
                </p>
                <p v-if="row.referenceNumber">
                  <span class="text-[var(--muted)]">Referensi: </span>
                  <span class="font-mono-num text-[var(--ink)]">{{ row.referenceNumber }}</span>
                </p>
                <p v-if="row.reconciliationStatus">
                  <span class="text-[var(--muted)]">Rekonsiliasi: </span>
                  <span class="font-semibold text-[var(--ink)]">{{ row.reconciliationStatus }}</span>
                </p>
                <p v-if="row.fingerprint">
                  <span class="text-[var(--muted)]">Fingerprint: </span>
                  <span class="font-mono-num text-[var(--muted)]">{{ row.fingerprint.slice(0, 16) }}…</span>
                </p>
              </div>

              <p v-if="row.description" class="text-[11px] text-[var(--ink-2)]">
                {{ row.description }}
              </p>

              <div v-if="row.bankTxId" class="flex justify-end">
                <AppButton
                  variant="ghost"
                  size="sm"
                  @click="emit('navigate', 'bank_transaction', row.bankTxId)"
                >
                  Trace Mutasi Bank <ArrowRight :size="13" />
                </AppButton>
              </div>
            </div>

            <!-- Raw Import File & Row Metadata -->
            <div
              v-if="row.rawSource"
              class="rounded-lg border border-[var(--line)] bg-[var(--card)] p-3 space-y-2"
            >
              <div class="flex items-center gap-1.5 font-semibold text-[var(--ink)] text-[11px]">
                <FileSpreadsheet :size="13" />
                <span>Bukti Baris Impor Rekening Koran</span>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-1 text-[11px]">
                <p v-if="row.rawSource.sourceFile">
                  <span class="text-[var(--muted)]">File Sumber: </span>
                  <span class="font-mono-num text-[var(--ink)]">{{ row.rawSource.sourceFile }}</span>
                </p>
                <p v-if="row.rawSource.sourceSheet">
                  <span class="text-[var(--muted)]">Sheet: </span>
                  <span class="font-mono-num text-[var(--ink)]">{{ row.rawSource.sourceSheet }}</span>
                </p>
                <p v-if="row.rawSource.sourceRow">
                  <span class="text-[var(--muted)]">Nomor Baris: </span>
                  <span class="font-mono-num font-semibold text-[var(--ink)]">#{{ row.rawSource.sourceRow }}</span>
                </p>
                <p v-if="row.rawSource.rowFingerprint">
                  <span class="text-[var(--muted)]">Hash Baris: </span>
                  <span class="font-mono-num text-[var(--muted)]">{{ row.rawSource.rowFingerprint.slice(0, 16) }}…</span>
                </p>
              </div>

              <div v-if="row.rawSource.rawEntries.length > 0" class="pt-1.5 border-t border-[var(--line)]">
                <table class="w-full text-[11px]">
                  <tbody>
                    <tr
                      v-for="entry in row.rawSource.rawEntries"
                      :key="entry.key"
                      class="border-b border-[var(--line)]/50 last:border-b-0"
                    >
                      <td class="py-1 pr-3 text-[var(--muted)] capitalize whitespace-nowrap">{{ entry.key }}</td>
                      <td class="py-1 font-mono-num text-[var(--ink)] break-all">{{ entry.value }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </article>
        </div>
        <p v-else class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 text-[var(--muted)] italic">
          Tidak ada mutasi bank atau baris impor mentah yang terhubung langsung (jurnal manual / akrual / saldo awal).
        </p>
      </section>
    </div>

    <template #footer="{ close }">
      <AppButton variant="ghost" @click="close()">Tutup</AppButton>
    </template>
  </AppDrawer>
</template>
