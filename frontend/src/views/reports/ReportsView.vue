<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { Download, FileSpreadsheet, FileText, RefreshCw, Search } from 'lucide-vue-next';
import ForensicDrillDownDrawer from '@/components/reports/ForensicDrillDownDrawer.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AnimatedMoney from '@/components/ui/AnimatedMoney.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import { fetchAccounts, fetchBankAccounts } from '@/services/masterDataApi';
import {
  exportOfficialReportBlob,
  fetchOfficialReport,
  triggerBrowserBlobDownload,
} from '@/services/reportsApi';
import { useNotificationStore } from '@/stores/notificationStore';
import { useTenantStore } from '@/stores/tenantStore';
import type { AccountRecord, BankAccountRecord } from '@/types/accounting';
import {
  OFFICIAL_REPORTS_CATALOG,
  type DrillDownTargetType,
  type OfficialReportType,
  type ReportFilterParams,
} from '@/types/reports';

const { formatRupiah } = useMoney();
const { hasPermission } = usePermission();
const notify = useNotificationStore();
const tenant = useTenantStore();

const sectionRef = ref<HTMLElement | null>(null);
const reportPanelRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);
useSplitHeading(
  headingRef,
  computed(() => 'Portal 13 Laporan Keuangan Resmi')
);

const selectedReport = ref<OfficialReportType>('balance-sheet');
const loading = ref(false);
const exportingFormat = ref<'pdf' | 'xlsx' | null>(null);
const reportData = ref<Record<string, unknown> | null>(null);
const reportError = ref<string | null>(null);

usePageMotion(sectionRef, [selectedReport, reportData], {
  directionalTargetRef: reportPanelRef,
});

const bankAccounts = ref<BankAccountRecord[]>([]);
const accounts = ref<AccountRecord[]>([]);

const filters = reactive({
  fiscal_period_id: '',
  date_from: '',
  date_to: '',
  as_of_date: new Date().toISOString().slice(0, 10),
  bank_account_id: '',
  account_id: '',
  include_zero_balance: false,
});

const drillOpen = ref(false);
const drillTargetType = ref<DrillDownTargetType | null>(null);
const drillTargetId = ref<number | null>(null);

const canExport = computed(() => hasPermission('report.export'));
const activeMeta = computed(
  () => OFFICIAL_REPORTS_CATALOG.find((r) => r.type === selectedReport.value) ?? OFFICIAL_REPORTS_CATALOG[0]
);

function buildParams(): ReportFilterParams {
  const params: ReportFilterParams = {};
  if (filters.fiscal_period_id) params.fiscal_period_id = Number(filters.fiscal_period_id);
  if (filters.date_from) params.date_from = filters.date_from;
  if (filters.date_to) params.date_to = filters.date_to;
  if (activeMeta.value.usesAsOfDate && filters.as_of_date) params.as_of_date = filters.as_of_date;
  if (activeMeta.value.usesBankFilter && filters.bank_account_id) {
    params.bank_account_id = Number(filters.bank_account_id);
  }
  if (activeMeta.value.usesAccountFilter && filters.account_id) {
    params.account_id = Number(filters.account_id);
  }
  if (filters.include_zero_balance) params.include_zero_balance = true;
  return params;
}

const primaryRows = computed<Array<Record<string, unknown>>>(() => {
  const d = reportData.value;
  if (!d) return [];
  const candidates = [
    d.rows,
    d.lines,
    d.entries,
    d.accounts,
    d.by_fund,
    d.by_counterparty,
    d.reconciliations,
    d.receivables,
    d.items,
  ];
  for (const cand of candidates) {
    if (Array.isArray(cand)) return cand as Array<Record<string, unknown>>;
  }
  return [];
});

const detectedColumns = computed<string[]>(() => {
  const first = primaryRows.value[0];
  if (!first) return [];
  return Object.keys(first).slice(0, 8);
});

const summaryEntries = computed<Array<{ key: string; raw: string; isMoney: boolean; value: string }>>(() => {
  const rawSummary = (reportData.value?.summary ?? reportData.value?.totals) as
    | Record<string, unknown>
    | undefined;
  if (!rawSummary || typeof rawSummary !== 'object') return [];
  return Object.entries(rawSummary)
    .filter(([, val]) => typeof val === 'string' || typeof val === 'number' || typeof val === 'boolean')
    .slice(0, 8)
    .map(([key, val]) => {
      const money = isDecimalLike(val);
      return {
        key: key.replace(/_/g, ' '),
        raw: String(val),
        isMoney: money,
        value: money ? formatRupiah(String(val)) : String(val),
      };
    });
});

function isDecimalLike(val: unknown): boolean {
  return typeof val === 'string' && /^-?\d+\.\d{2}$/.test(val);
}

function detectDrillTarget(row: Record<string, unknown>): { type: DrillDownTargetType; id: number } | null {
  if (typeof row.journal_entry_id === 'number') {
    return { type: 'journal_entry', id: row.journal_entry_id };
  }
  if (typeof row.account_id === 'number') {
    return { type: 'account', id: row.account_id };
  }
  if (typeof row.fund_id === 'number') {
    return { type: 'fund', id: row.fund_id };
  }
  if (typeof row.receivable_id === 'number') {
    return { type: 'receivable', id: row.receivable_id };
  }
  if (typeof row.bank_transaction_id === 'number') {
    return { type: 'bank_transaction', id: row.bank_transaction_id };
  }
  return null;
}

function openDrillDown(type: DrillDownTargetType, id: number) {
  drillTargetType.value = type;
  drillTargetId.value = id;
  drillOpen.value = true;
}

async function loadReport() {
  loading.value = true;
  reportError.value = null;
  try {
    reportData.value = await fetchOfficialReport(selectedReport.value, buildParams());
  } catch (err) {
    reportError.value = extractApiError(err).message;
  } finally {
    loading.value = false;
  }
}

async function handleExport(format: 'pdf' | 'xlsx') {
  if (!canExport.value) {
    notify.push('Akses ekspor laporan memerlukan izin report.export.', 'bad');
    return;
  }
  exportingFormat.value = format;
  try {
    const file = await exportOfficialReportBlob(selectedReport.value, format, buildParams());
    triggerBrowserBlobDownload(file.blob, file.filename);
    notify.push(`Ekspor ${format.toUpperCase()} (${file.filename}) berhasil diunduh.`, 'good');
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    exportingFormat.value = null;
  }
}

async function initOptions() {
  try {
    const [banks, accList] = await Promise.all([
      fetchBankAccounts().catch(() => []),
      fetchAccounts({ is_postable: true }).catch(() => []),
    ]);
    bankAccounts.value = banks;
    accounts.value = accList;
  } catch {
    // Graceful when viewer only has report.view
  }
}

watch(selectedReport, () => {
  loadReport();
});

onMounted(() => {
  initOptions();
  loadReport();
});
</script>

<template>
  <section ref="sectionRef" class="space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 ref="headingRef" class="text-[1.75rem] font-bold tracking-tight text-[var(--ink)]">
          Laporan Keuangan Resmi
        </h1>
        <p class="text-sm text-[var(--muted)] mt-1">
          Akses seluruh 13 laporan akuntansi resmi (ISAK 35) PCNU LP Ma'arif Cilacap, penelusuran forensik 4 level, serta ekspor PDF dan Excel.
        </p>
      </div>

      <div v-if="canExport" class="flex flex-wrap items-center gap-2">
        <AppButton
          variant="secondary"
          size="sm"
          :loading="exportingFormat === 'xlsx'"
          @click="handleExport('xlsx')"
        >
          <FileSpreadsheet :size="15" />
          Ekspor Excel (.xlsx)
        </AppButton>
        <AppButton
          variant="primary"
          size="sm"
          :loading="exportingFormat === 'pdf'"
          @click="handleExport('pdf')"
        >
          <Download :size="15" />
          Ekspor PDF
        </AppButton>
      </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
      <AppCard class="lg:col-span-4 space-y-2">
        <h2 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)] mb-2">
          Katalog 13 Laporan Resmi
        </h2>
        <div class="space-y-1.5">
          <button
            v-for="rep in OFFICIAL_REPORTS_CATALOG"
            :key="rep.type"
            type="button"
            data-animate="row"
            :class="[
              'w-full text-left rounded-xl p-3 border transition-[background-color,border-color,transform] duration-200 ease-[var(--ease)] cursor-pointer hover:-translate-y-0.5',
              selectedReport === rep.type
                ? 'border-[var(--accent)] bg-[var(--accent-soft)] text-[var(--ink)]'
                : 'border-[var(--line)] bg-[var(--card)] hover:bg-[var(--card-2)] text-[var(--ink-2)]',
            ]"
            @click="selectedReport = rep.type"
          >
            <div class="flex items-center justify-between gap-2">
              <span class="text-xs font-semibold">{{ rep.label }}</span>
              <StatusPill plain :tone="selectedReport === rep.type ? 'good' : 'neutral'">
                {{ rep.category }}
              </StatusPill>
            </div>
            <p class="text-xs text-[var(--muted)] mt-1">{{ rep.description }}</p>
          </button>
        </div>
      </AppCard>

      <div ref="reportPanelRef" class="lg:col-span-8 space-y-4">
        <AppCard>
          <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
            <div>
              <h2 class="text-base font-bold text-[var(--ink)]">{{ activeMeta.label }}</h2>
              <p class="text-xs text-[var(--muted)] mt-0.5">{{ activeMeta.description }}</p>
            </div>
            <AppButton variant="secondary" size="sm" :loading="loading" @click="loadReport">
              <RefreshCw :size="15" />
              Muat Laporan
            </AppButton>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-3 gap-3 mb-4">
            <select
              v-model="filters.fiscal_period_id"
              aria-label="Filter periode fiskal"
              class="maarif-input"
              @change="loadReport"
            >
              <option value="">Semua Periode Aktif</option>
              <option v-for="fp in tenant.fiscalPeriods" :key="fp.id" :value="String(fp.id)">
                {{ fp.name }}
              </option>
            </select>

            <input
              v-model="filters.date_from"
              type="date"
              aria-label="Dari tanggal"
              class="maarif-input"
              @change="loadReport"
            />

            <input
              v-if="activeMeta.usesAsOfDate"
              v-model="filters.as_of_date"
              type="date"
              aria-label="Per tanggal posisi"
              class="maarif-input"
              @change="loadReport"
            />
            <input
              v-else
              v-model="filters.date_to"
              type="date"
              aria-label="Sampai tanggal"
              class="maarif-input"
              @change="loadReport"
            />
          </div>

          <div v-if="activeMeta.usesBankFilter || activeMeta.usesAccountFilter" class="grid grid-cols-1 md:grid-cols-2 gap-3 mb-4">
            <select
              v-if="activeMeta.usesBankFilter"
              v-model="filters.bank_account_id"
              aria-label="Filter rekening bank"
              class="maarif-input"
              @change="loadReport"
            >
              <option value="">Semua Rekening BRI</option>
              <option v-for="b in bankAccounts" :key="b.id" :value="String(b.id)">
                {{ b.account_name }} ({{ b.account_number }})
              </option>
            </select>

            <select
              v-if="activeMeta.usesAccountFilter"
              v-model="filters.account_id"
              aria-label="Filter akun COA"
              class="maarif-input"
              @change="loadReport"
            >
              <option value="">Semua Akun COA</option>
              <option v-for="acc in accounts" :key="acc.id" :value="String(acc.id)">
                {{ acc.code }} - {{ acc.name }}
              </option>
            </select>
          </div>

          <div v-if="reportError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3.5 text-xs text-[var(--bad)]">
            {{ reportError }}
          </div>

          <div v-else-if="loading" class="py-10 text-center text-sm text-[var(--muted)]">
            Memuat data {{ activeMeta.label }}...
          </div>

          <div v-else-if="reportData" class="space-y-4">
            <div v-if="summaryEntries.length > 0" class="grid grid-cols-2 md:grid-cols-4 gap-3">
              <div
                v-for="item in summaryEntries"
                :key="item.key"
                data-animate="tile"
                class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 transition-[transform,background-color] duration-200 ease-[var(--ease)] hover:-translate-y-0.5 hover:bg-[var(--well)]"
              >
                <p class="text-xs text-[var(--muted)] capitalize">{{ item.key }}</p>
                <p class="font-mono-num text-sm font-bold text-[var(--ink)] mt-1">
                  <AnimatedMoney v-if="item.isMoney" :value="item.raw" />
                  <template v-else>{{ item.value }}</template>
                </p>
              </div>
            </div>

            <div v-if="primaryRows.length > 0" class="maarif-table-wrapper">
              <table class="maarif-table">
                <thead>
                  <tr>
                    <th v-for="col in detectedColumns" :key="col" scope="col">
                      {{ col.replace(/_/g, ' ') }}
                    </th>
                    <th scope="col" class="!text-right">Forensik</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(row, rIdx) in primaryRows" :key="rIdx">
                    <td v-for="col in detectedColumns" :key="col" class="text-xs">
                      <span :class="isDecimalLike(row[col]) ? 'font-mono-num font-semibold' : ''">
                        {{ isDecimalLike(row[col]) ? formatRupiah(String(row[col])) : (row[col] ?? '-') }}
                      </span>
                    </td>
                    <td class="text-right">
                      <AppButton
                        v-if="detectDrillTarget(row)"
                        variant="ghost"
                        size="sm"
                        @click="openDrillDown(detectDrillTarget(row)!.type, detectDrillTarget(row)!.id)"
                      >
                        <Search :size="14" />
                        Drill-Down
                      </AppButton>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>

            <div
              v-else
              class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-4 text-xs space-y-2"
            >
              <div class="flex items-center gap-2 font-semibold text-[var(--ink)]">
                <FileText :size="15" />
                <span>Struktur Ringkasan Laporan</span>
              </div>
              <pre class="overflow-x-auto text-xs text-[var(--ink-2)]">{{ JSON.stringify(reportData, null, 2) }}</pre>
            </div>
          </div>
        </AppCard>
      </div>
    </div>

    <ForensicDrillDownDrawer
      :open="drillOpen"
      :target-type="drillTargetType"
      :target-id="drillTargetId"
      :date-from="filters.date_from"
      :date-to="filters.date_to"
      :as-of-date="filters.as_of_date"
      :fiscal-period-id="filters.fiscal_period_id ? Number(filters.fiscal_period_id) : undefined"
      @close="drillOpen = false"
      @navigate="(t, id) => openDrillDown(t, id)"
    />
  </section>
</template>
