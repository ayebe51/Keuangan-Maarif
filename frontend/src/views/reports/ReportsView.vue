<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Download, FileSpreadsheet, RefreshCw, RotateCcw } from 'lucide-vue-next';
import ForensicDrillDownDrawer from '@/components/reports/ForensicDrillDownDrawer.vue';
import ActivityStatementReportView from '@/components/reports/renderers/ActivityStatementReportView.vue';
import BalanceSheetReportView from '@/components/reports/renderers/BalanceSheetReportView.vue';
import BankBookReportView from '@/components/reports/renderers/BankBookReportView.vue';
import BankReconciliationReportView from '@/components/reports/renderers/BankReconciliationReportView.vue';
import CashFlowReportView from '@/components/reports/renderers/CashFlowReportView.vue';
import DashboardReportView from '@/components/reports/renderers/DashboardReportView.vue';
import FundAllocationsReportView from '@/components/reports/renderers/FundAllocationsReportView.vue';
import GeneralJournalReportView from '@/components/reports/renderers/GeneralJournalReportView.vue';
import GeneralLedgerReportView from '@/components/reports/renderers/GeneralLedgerReportView.vue';
import RealCashBreakdownReportView from '@/components/reports/renderers/RealCashBreakdownReportView.vue';
import ReceivableAgingReportView from '@/components/reports/renderers/ReceivableAgingReportView.vue';
import ReceivablesReportView from '@/components/reports/renderers/ReceivablesReportView.vue';
import TrialBalanceReportView from '@/components/reports/renderers/TrialBalanceReportView.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { usePageMotion, useSplitHeading } from '@/composables/useMotionEffects';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import { fetchFunds } from '@/services/fundsApi';
import {
  fetchAccounts,
  fetchBankAccounts,
  fetchCounterparties,
  fetchPrograms,
} from '@/services/masterDataApi';
import {
  exportOfficialReportBlob,
  fetchOfficialReport,
  triggerBrowserBlobDownload,
} from '@/services/reportsApi';
import { useNotificationStore } from '@/stores/notificationStore';
import { useTenantStore } from '@/stores/tenantStore';
import type {
  AccountRecord,
  BankAccountRecord,
  CounterpartyRecord,
  ProgramRecord,
} from '@/types/accounting';
import type { FundRecord } from '@/types/funds';
import {
  OFFICIAL_REPORTS_CATALOG,
  type ActivityStatementReportPayload,
  type BalanceSheetReportPayload,
  type BankBookReportPayload,
  type BankReconciliationsReportPayload,
  type CashFlowReportPayload,
  type DashboardReportPayload,
  type DrillDownTargetType,
  type FundAllocationsReportPayload,
  type GeneralJournalReportPayload,
  type GeneralLedgerReportPayload,
  type OfficialReportType,
  type RealCashBreakdownReportPayload,
  type ReceivableAgingReportData,
  type ReceivablesReportPayload,
  type ReportFilterParams,
  type TrialBalanceReportPayload,
} from '@/types/reports';

const route = useRoute();
const router = useRouter();
const { hasPermission } = usePermission();
const notify = useNotificationStore();
const tenant = useTenantStore();

const VALID_REPORT_TYPES = new Set<OfficialReportType>(
  OFFICIAL_REPORTS_CATALOG.map((item) => item.type)
);

function parseReportQuery(raw: unknown): OfficialReportType {
  const val = Array.isArray(raw) ? raw[0] : raw;
  if (typeof val === 'string' && VALID_REPORT_TYPES.has(val as OfficialReportType)) {
    return val as OfficialReportType;
  }
  return 'balance-sheet';
}

const sectionRef = ref<HTMLElement | null>(null);
const headingRef = ref<HTMLElement | null>(null);
useSplitHeading(
  headingRef,
  computed(() => 'Portal 13 Laporan Keuangan Resmi')
);

// OBS-P215A-01: Mount-only entrance motion; never replay 13-button catalog stagger on report/filter reloads.
usePageMotion(sectionRef, []);

const selectedReport = ref<OfficialReportType>(parseReportQuery(route.query.report));
const loading = ref(false);
const exportingFormat = ref<'pdf' | 'xlsx' | null>(null);
const reportData = ref<Record<string, unknown> | null>(null);
const reportError = ref<string | null>(null);

const bankAccounts = ref<BankAccountRecord[]>([]);
const accounts = ref<AccountRecord[]>([]);
const funds = ref<FundRecord[]>([]);
const programs = ref<ProgramRecord[]>([]);
const counterparties = ref<CounterpartyRecord[]>([]);

const defaultAsOfDate = new Date().toISOString().slice(0, 10);

const filters = reactive({
  fiscal_period_id: '',
  date_from: '',
  date_to: '',
  as_of_date: defaultAsOfDate,
  bank_account_id: '',
  account_id: '',
  fund_id: '',
  program_id: '',
  counterparty_id: '',
  include_zero_balance: false,
});

const drillOpen = ref(false);
const drillTargetType = ref<DrillDownTargetType | null>(null);
const drillTargetId = ref<number | null>(null);

const canExport = computed(() => hasPermission('report.export'));
const activeMeta = computed(
  () => OFFICIAL_REPORTS_CATALOG.find((r) => r.type === selectedReport.value) ?? OFFICIAL_REPORTS_CATALOG[0]
);

const hasDimensionalFilters = computed(
  () =>
    Boolean(
      activeMeta.value.usesBankFilter ||
        activeMeta.value.usesAccountFilter ||
        activeMeta.value.usesFundFilter ||
        activeMeta.value.usesProgramFilter ||
        activeMeta.value.usesCounterpartyFilter
    )
);

const hasActiveFilterValue = computed(
  () =>
    Boolean(
      filters.fiscal_period_id ||
        filters.date_from ||
        filters.date_to ||
        filters.bank_account_id ||
        filters.account_id ||
        filters.fund_id ||
        filters.program_id ||
        filters.counterparty_id ||
        filters.include_zero_balance ||
        filters.as_of_date !== defaultAsOfDate
    )
);

function buildParams(): ReportFilterParams {
  const params: ReportFilterParams = {};
  const meta = activeMeta.value;
  const allowPeriodRange = meta.usesPeriodRangeFilters !== false;

  if (allowPeriodRange) {
    if (filters.fiscal_period_id) params.fiscal_period_id = Number(filters.fiscal_period_id);
    if (filters.date_from) params.date_from = filters.date_from;
    if (!meta.usesAsOfDate && filters.date_to) params.date_to = filters.date_to;
  }
  if (meta.usesAsOfDate && filters.as_of_date) params.as_of_date = filters.as_of_date;
  if (meta.usesBankFilter && filters.bank_account_id) {
    params.bank_account_id = Number(filters.bank_account_id);
  }
  if (meta.usesAccountFilter && filters.account_id) {
    params.account_id = Number(filters.account_id);
  }
  if (meta.usesFundFilter && filters.fund_id) {
    params.fund_id = Number(filters.fund_id);
  }
  if (meta.usesProgramFilter && filters.program_id) {
    params.program_id = Number(filters.program_id);
  }
  if (meta.usesCounterpartyFilter && filters.counterparty_id) {
    params.counterparty_id = Number(filters.counterparty_id);
  }
  if (meta.usesIncludeZeroBalance && filters.include_zero_balance) {
    params.include_zero_balance = true;
  }
  return params;
}

function resetFilters() {
  filters.fiscal_period_id = '';
  filters.date_from = '';
  filters.date_to = '';
  filters.as_of_date = defaultAsOfDate;
  filters.bank_account_id = '';
  filters.account_id = '';
  filters.fund_id = '';
  filters.program_id = '';
  filters.counterparty_id = '';
  filters.include_zero_balance = false;
  loadReport();
}

function selectReport(nextReport: OfficialReportType) {
  if (selectedReport.value === nextReport) return;
  selectedReport.value = nextReport;
  if (route.query.report !== nextReport) {
    router.push({ query: { ...route.query, report: nextReport } }).catch(() => {
      // Ignore redundant navigation errors
    });
  }
}

function openDrillDown(type: DrillDownTargetType, id: number) {
  drillTargetType.value = type;
  drillTargetId.value = id;
  drillOpen.value = true;
}

let activeRequestToken = 0;

async function loadReport() {
  const token = ++activeRequestToken;
  loading.value = true;
  reportError.value = null;
  reportData.value = null;
  try {
    const data = await fetchOfficialReport(selectedReport.value, buildParams());
    if (token === activeRequestToken) {
      reportData.value = data;
    }
  } catch (err) {
    if (token === activeRequestToken) {
      reportError.value = extractApiError(err).message;
    }
  } finally {
    if (token === activeRequestToken) {
      loading.value = false;
    }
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
    const [banks, accList, fundList, progList, cpList] = await Promise.all([
      fetchBankAccounts().catch(() => []),
      fetchAccounts({ is_postable: true }).catch(() => []),
      fetchFunds().catch(() => []),
      fetchPrograms().catch(() => []),
      fetchCounterparties({ is_active: true }).catch(() => []),
    ]);
    bankAccounts.value = banks;
    accounts.value = accList;
    funds.value = fundList;
    programs.value = progList;
    counterparties.value = cpList;
  } catch {
    // Graceful when viewer only has report.view
  }
}

// Keep browser back/forward history in sync with selectedReport without double-fetching
watch(
  () => route.query.report,
  (raw) => {
    const next = parseReportQuery(raw);
    if (next !== selectedReport.value) {
      selectedReport.value = next;
    }
  }
);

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

    <!-- OBS-P215A-02: Widened 9-column report canvas on desktop (3 / 9 split) for full table visibility -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
      <AppCard class="lg:col-span-3 space-y-2">
        <h2 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)] mb-2">
          Katalog 13 Laporan Resmi
        </h2>
        <div class="space-y-1.5">
          <button
            v-for="rep in OFFICIAL_REPORTS_CATALOG"
            :key="rep.type"
            type="button"
            :class="[
              'w-full text-left rounded-xl p-2.5 border transition-[background-color,border-color] duration-150 cursor-pointer',
              selectedReport === rep.type
                ? 'border-[var(--accent)] bg-[var(--accent-soft)] text-[var(--ink)]'
                : 'border-[var(--line)] bg-[var(--card)] hover:bg-[var(--card-2)] text-[var(--ink-2)]',
            ]"
            @click="selectReport(rep.type)"
          >
            <div class="flex items-start justify-between gap-1.5">
              <span class="text-xs font-semibold leading-snug">{{ rep.label }}</span>
              <StatusPill plain :tone="selectedReport === rep.type ? 'good' : 'neutral'">
                {{ rep.category }}
              </StatusPill>
            </div>
            <p class="text-[11px] text-[var(--muted)] mt-1 leading-snug">{{ rep.description }}</p>
          </button>
        </div>
      </AppCard>

      <div class="lg:col-span-9 space-y-4 min-w-0">
        <AppCard>
          <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
            <div>
              <h2 class="text-base font-bold text-[var(--ink)]">{{ activeMeta.label }}</h2>
              <p class="text-xs text-[var(--muted)] mt-0.5">{{ activeMeta.description }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <AppButton
                v-if="hasActiveFilterValue"
                variant="ghost"
                size="sm"
                @click="resetFilters"
              >
                <RotateCcw :size="14" />
                Reset Filter
              </AppButton>
              <AppButton variant="secondary" size="sm" :loading="loading" @click="loadReport">
                <RefreshCw :size="15" />
                Muat Laporan
              </AppButton>
            </div>
          </div>

          <!-- Primary Period & Date Filters -->
          <div class="grid grid-cols-1 md:grid-cols-3 gap-3 mb-3">
            <select
              v-if="activeMeta.usesPeriodRangeFilters !== false"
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
              v-if="activeMeta.usesPeriodRangeFilters !== false"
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

          <!-- Dimensional Filters (Only shown for reports that officially support them) -->
          <div
            v-if="hasDimensionalFilters || activeMeta.usesIncludeZeroBalance"
            class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 mb-4"
          >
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

            <select
              v-if="activeMeta.usesFundFilter"
              v-model="filters.fund_id"
              aria-label="Filter dana program"
              class="maarif-input"
              @change="loadReport"
            >
              <option value="">Semua Dana (21xx)</option>
              <option v-for="f in funds" :key="f.id" :value="String(f.id)">
                {{ f.code }} - {{ f.name }}
              </option>
            </select>

            <select
              v-if="activeMeta.usesProgramFilter"
              v-model="filters.program_id"
              aria-label="Filter program"
              class="maarif-input"
              @change="loadReport"
            >
              <option value="">Semua Program</option>
              <option v-for="p in programs" :key="p.id" :value="String(p.id)">
                {{ p.code }} - {{ p.name }}
              </option>
            </select>

            <select
              v-if="activeMeta.usesCounterpartyFilter"
              v-model="filters.counterparty_id"
              aria-label="Filter madrasah atau counterparty"
              class="maarif-input"
              @change="loadReport"
            >
              <option value="">Semua Madrasah / Counterparty</option>
              <option v-for="cp in counterparties" :key="cp.id" :value="String(cp.id)">
                {{ cp.code ? `${cp.code} - ` : '' }}{{ cp.name }}
              </option>
            </select>

            <label
              v-if="activeMeta.usesIncludeZeroBalance"
              class="inline-flex items-center gap-2 rounded-xl border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-xs text-[var(--ink-2)] cursor-pointer select-none"
            >
              <input
                v-model="filters.include_zero_balance"
                type="checkbox"
                aria-label="Tampilkan akun bersaldo nol"
                class="rounded border-[var(--line)]"
                @change="loadReport"
              />
              <span>Tampilkan akun bersaldo nol</span>
            </label>
          </div>

          <div v-if="reportError" role="alert" class="rounded-xl bg-[var(--bad-soft)] p-3.5 text-xs text-[var(--bad)]">
            {{ reportError }}
          </div>

          <div v-else-if="loading" class="py-10 text-center text-sm text-[var(--muted)]">
            Memuat data {{ activeMeta.label }}...
          </div>

          <!-- All 13 Official Financial Report Renderers (ZERO raw <pre> JSON fallback) -->
          <div v-else-if="reportData" data-testid="report-content-panel" class="space-y-4">
            <BalanceSheetReportView
              v-if="selectedReport === 'balance-sheet'"
              :report="reportData as BalanceSheetReportPayload"
              @drill-down="openDrillDown"
            />
            <ActivityStatementReportView
              v-else-if="selectedReport === 'activity-statement'"
              :report="reportData as ActivityStatementReportPayload"
              @drill-down="openDrillDown"
            />
            <CashFlowReportView
              v-else-if="selectedReport === 'cash-flow'"
              :report="reportData as CashFlowReportPayload"
              @drill-down="openDrillDown"
            />
            <RealCashBreakdownReportView
              v-else-if="selectedReport === 'real-cash-breakdown'"
              :report="reportData as RealCashBreakdownReportPayload"
              @drill-down="openDrillDown"
            />
            <TrialBalanceReportView
              v-else-if="selectedReport === 'trial-balance'"
              :report="reportData as TrialBalanceReportPayload"
              @drill-down="openDrillDown"
            />
            <GeneralJournalReportView
              v-else-if="selectedReport === 'general-journal'"
              :report="reportData as GeneralJournalReportPayload"
              @drill-down="openDrillDown"
            />
            <GeneralLedgerReportView
              v-else-if="selectedReport === 'general-ledger'"
              :report="reportData as GeneralLedgerReportPayload"
              @drill-down="openDrillDown"
            />
            <BankBookReportView
              v-else-if="selectedReport === 'bank-book'"
              :report="reportData as BankBookReportPayload"
              @drill-down="openDrillDown"
            />
            <ReceivablesReportView
              v-else-if="selectedReport === 'receivables'"
              :report="reportData as ReceivablesReportPayload"
              @drill-down="openDrillDown"
            />
            <ReceivableAgingReportView
              v-else-if="selectedReport === 'receivable-aging'"
              :report="reportData as ReceivableAgingReportData"
              :as-of-date="filters.as_of_date"
              :counterparty-id="filters.counterparty_id ? Number(filters.counterparty_id) : undefined"
              @drill-down="openDrillDown"
            />
            <FundAllocationsReportView
              v-else-if="selectedReport === 'fund-allocations'"
              :report="reportData as FundAllocationsReportPayload"
              @drill-down="openDrillDown"
            />
            <BankReconciliationReportView
              v-else-if="selectedReport === 'bank-reconciliations'"
              :report="reportData as BankReconciliationsReportPayload"
            />
            <DashboardReportView
              v-else-if="selectedReport === 'dashboard'"
              :report="reportData as DashboardReportPayload"
              @drill-down="openDrillDown"
              @select-report="selectReport"
            />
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
