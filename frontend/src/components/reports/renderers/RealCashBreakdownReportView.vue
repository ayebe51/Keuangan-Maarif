<script setup lang="ts">
import { computed } from 'vue';
import { CheckCircle2, HelpCircle, Search, ShieldAlert } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  DrillDownTargetType,
  RealCashAccountRow,
  RealCashBreakdownReportPayload,
  RealCashFundBankMatrixRow,
  RealCashFundRow,
  RealCashProgramPoolRow,
} from '@/types/reports';

const props = defineProps<{
  report: RealCashBreakdownReportPayload;
}>();

const emit = defineEmits<{
  drillDown: [targetType: DrillDownTargetType, targetId: number];
}>();

const { formatRupiah, parseMoneyToCents } = useMoney();

function moneyText(value: string | null | undefined, emptyLabel = '—'): string {
  if (value === null || value === undefined || value === '') return emptyLabel;
  return formatRupiah(value);
}

function moneyToneClass(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return 'text-[var(--muted)]';
  return parseMoneyToCents(value) < 0n ? 'text-[var(--bad)]' : 'text-[var(--ink)]';
}

const summary = computed(() => props.report.summary ?? {});
const pinkBlock = computed(() => props.report.pink_block_breakdown);
const comp1 = computed(() => pinkBlock.value?.compartment_1_restricted_funds_21xx);
const comp2Programs = computed<RealCashProgramPoolRow[]>(
  () => pinkBlock.value?.compartment_2_program_pools ?? []
);
const comp3 = computed(() => pinkBlock.value?.compartment_3_cash_and_non_cash_bridge);

const cashAccounts = computed<RealCashAccountRow[]>(() => props.report.by_cash_account ?? []);
const funds = computed<RealCashFundRow[]>(() => props.report.by_fund ?? []);
const fundBankMatrix = computed<RealCashFundBankMatrixRow[]>(() => props.report.fund_x_bank_matrix ?? []);
const programs = computed<RealCashProgramPoolRow[]>(() => props.report.by_program ?? []);

const isBankFiltered = computed(
  () => summary.value.is_bank_filtered === true || comp3.value?.is_bank_filtered === true
);

const tieOutState = computed<'tied' | 'variance' | 'unknown'>(() => {
  if (summary.value.is_tied_to_gl === true) return 'tied';
  if (summary.value.is_tied_to_gl === false) return 'variance';
  return 'unknown';
});

function canDrillAccount(accountId: number | null | undefined): boolean {
  return typeof accountId === 'number' && Number.isInteger(accountId) && accountId > 0;
}

function canDrillFund(fundId: number | null | undefined): boolean {
  return typeof fundId === 'number' && Number.isInteger(fundId) && fundId > 0;
}

function fundTypeLabel(fundType: string): string {
  if (fundType === 'restricted') return 'Terikat';
  if (fundType === 'temporarily_restricted') return 'Terikat Temporer';
  if (fundType === 'unrestricted') return 'Tidak Terikat';
  return fundType;
}
</script>

<template>
  <div class="space-y-5" data-testid="real-cash-breakdown-renderer">
    <!-- Tie-Out & Subledger Health Banner -->
    <div
      role="status"
      :class="[
        'rounded-xl border p-4 flex flex-wrap items-center justify-between gap-3',
        tieOutState === 'tied'
          ? 'border-[var(--good)]/30 bg-[var(--good-soft)]'
          : tieOutState === 'variance'
            ? 'border-[var(--bad)]/35 bg-[var(--bad-soft)]'
            : 'border-[var(--line)] bg-[var(--card-2)]',
      ]"
    >
      <div class="flex items-start gap-2.5">
        <CheckCircle2 v-if="tieOutState === 'tied'" :size="18" class="text-[var(--good)] shrink-0 mt-0.5" />
        <ShieldAlert v-else-if="tieOutState === 'variance'" :size="18" class="text-[var(--bad)] shrink-0 mt-0.5" />
        <HelpCircle v-else :size="18" class="text-[var(--muted)] shrink-0 mt-0.5" />
        <div class="space-y-0.5">
          <p class="text-xs font-semibold text-[var(--ink)]">
            {{ pinkBlock?.guideline_reference || 'RINCIAN KAS RIIL ($I$1:$O$88 Blok Merah Muda)' }}
          </p>
          <p class="text-xs text-[var(--ink-2)]">
            Status Subledger Dana 21xx vs GL:
            <span class="font-mono-num font-semibold">{{ summary.fund_subledger_gl_status || '—' }}</span>
            <span v-if="report.as_of_date" class="ml-2 text-[var(--muted)]">
              · Posisi per {{ report.as_of_date }}
            </span>
          </p>
        </div>
      </div>

      <div class="flex flex-col items-end gap-1">
        <StatusPill
          :tone="tieOutState === 'tied' ? 'good' : tieOutState === 'variance' ? 'bad' : 'neutral'"
        >
          {{
            tieOutState === 'tied'
              ? 'Tie-Out GL 100% Seimbang'
              : tieOutState === 'variance'
                ? 'Terdapat Selisih Tie-Out GL'
                : 'Tie-Out Tidak Tersedia'
          }}
        </StatusPill>
        <span class="text-[11px] font-mono-num text-[var(--muted)]">
          Selisih GL Tie-Out: {{ moneyText(summary.gl_tie_out_variance) }}
        </span>
      </div>
    </div>

    <!-- F. KPI Utama Summary Grid -->
    <section aria-label="Ringkasan KPI Rincian Kas Riil" class="space-y-2.5">
      <h3 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
        Ringkasan Posisi Kas, Dana Terikat &amp; Likuiditas
      </h3>
      <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3">
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
          <p class="text-xs text-[var(--muted)]">Total Kas Riil (GL 11xx)</p>
          <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.total_cash_and_bank_gl)">
            {{ moneyText(summary.total_cash_and_bank_gl) }}
          </p>
        </div>
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
          <p class="text-xs text-[var(--muted)]">Dana Terikat (21xx)</p>
          <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.total_restricted_funds_21xx)">
            {{ moneyText(summary.total_restricted_funds_21xx) }}
          </p>
        </div>
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
          <p class="text-xs text-[var(--muted)]">Titipan / Unapplied Cash (2200)</p>
          <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.total_unapplied_cash_2200)">
            {{ moneyText(summary.total_unapplied_cash_2200) }}
          </p>
        </div>
        <div class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3.5">
          <p class="text-xs font-medium text-[var(--ink-2)]">Kas Bebas Siap Pakai (Spendable Free Cash)</p>
          <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.spendable_free_cash)">
            {{ moneyText(summary.spendable_free_cash) }}
          </p>
        </div>
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
          <p class="text-xs text-[var(--muted)]">Piutang Madrasah (1210 Backing 21xx)</p>
          <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.receivables_1210_backing_21xx)">
            {{
              moneyText(
                summary.receivables_1210_backing_21xx,
                isBankFiltered ? 'N/A (Filter 1 Rekening)' : '—'
              )
            }}
          </p>
        </div>
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
          <p class="text-xs text-[var(--muted)]">Piutang Karyawan / Kasbon (1220)</p>
          <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.employee_advances_1220_kasbon)">
            {{
              moneyText(
                summary.employee_advances_1220_kasbon,
                isBankFiltered ? 'N/A (Filter 1 Rekening)' : '—'
              )
            }}
          </p>
        </div>
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
          <p class="text-xs text-[var(--muted)]">Kas Setelah Program Aktif</p>
          <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.cash_after_active_programs)">
            {{ moneyText(summary.cash_after_active_programs) }}
          </p>
        </div>
        <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5">
          <p class="text-xs text-[var(--muted)]">GL Tie-Out Variance</p>
          <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.gl_tie_out_variance)">
            {{ moneyText(summary.gl_tie_out_variance) }}
          </p>
        </div>
      </div>
    </section>

    <!-- A. BLOK MERAH MUDA (3 Kompartemen Resmi DEC P20) -->
    <section
      aria-label="Blok Merah Muda Rincian Kas Riil"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">
          A. Blok Merah Muda — Jembatan Manajerial Resmi (3 Kompartemen)
        </h3>
        <p class="text-[11px] text-[var(--muted)] mt-0.5">
          Pedoman kanonik {{ pinkBlock?.guideline_reference || 'RINCIAN KAS RIIL ($I$1:$O$88)' }}.
        </p>
      </header>

      <div class="p-4 space-y-4">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <!-- Kompartemen 1 -->
          <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-4 space-y-2 text-xs">
            <h4 class="font-bold text-[var(--ink)]">
              Kompartemen 1 — Kewajiban Akrual Dana Terikat (21xx)
            </h4>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Total Kewajiban Akrual Dana 21xx</span>
              <span class="font-mono-num font-bold" :class="moneyToneClass(comp1?.total_accrual_liability_21xx)">
                {{ moneyText(comp1?.total_accrual_liability_21xx) }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Dana Terikat Program Aktif (21xx)</span>
              <span class="font-mono-num font-semibold" :class="moneyToneClass(comp1?.active_program_restricted_funds_21xx)">
                {{ moneyText(comp1?.active_program_restricted_funds_21xx) }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Dana Terikat Historis (21xx)</span>
              <span class="font-mono-num font-semibold" :class="moneyToneClass(comp1?.historical_restricted_funds_21xx)">
                {{ moneyText(comp1?.historical_restricted_funds_21xx) }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Total Komitmen Dana</span>
              <span class="font-mono-num" :class="moneyToneClass(comp1?.total_committed)">
                {{ moneyText(comp1?.total_committed) }}
              </span>
            </div>
            <div class="pt-1.5 border-t border-[var(--line)] flex items-center justify-between gap-2 font-semibold">
              <span class="text-[var(--ink)]">Total Saldo Kewajiban Tersedia</span>
              <span class="font-mono-num" :class="moneyToneClass(comp1?.total_available_obligation)">
                {{ moneyText(comp1?.total_available_obligation) }}
              </span>
            </div>
            <p v-if="comp1?.note" class="text-[11px] text-[var(--muted)] pt-1">{{ comp1.note }}</p>
          </div>

          <!-- Kompartemen 3 -->
          <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-4 space-y-2 text-xs">
            <div class="flex items-center justify-between gap-2">
              <h4 class="font-bold text-[var(--ink)]">
                Kompartemen 3 — Jembatan Kas &amp; Aset Non-Kas
              </h4>
              <StatusPill v-if="isBankFiltered" tone="warn">Filter 1 Rekening</StatusPill>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Kas &amp; Bank GL (11xx)</span>
              <span class="font-mono-num font-bold" :class="moneyToneClass(comp3?.gl_cash_and_bank_11xx)">
                {{ moneyText(comp3?.gl_cash_and_bank_11xx) }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Kas Bebas Siap Pakai (Spendable Free Cash)</span>
              <span class="font-mono-num font-semibold" :class="moneyToneClass(comp3?.spendable_free_cash)">
                {{ moneyText(comp3?.spendable_free_cash) }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Kas Setelah Program Aktif</span>
              <span class="font-mono-num font-semibold" :class="moneyToneClass(comp3?.cash_after_active_programs)">
                {{ moneyText(comp3?.cash_after_active_programs) }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Titipan / Unapplied Cash (2200)</span>
              <span class="font-mono-num" :class="moneyToneClass(comp3?.unapplied_cash_2200)">
                {{ moneyText(comp3?.unapplied_cash_2200) }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Kas Bebas Neto Setelah Seluruh 21xx</span>
              <span class="font-mono-num font-semibold" :class="moneyToneClass(comp3?.net_unrestricted_cash_after_full_21xx)">
                {{ moneyText(comp3?.net_unrestricted_cash_after_full_21xx) }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Piutang Madrasah 1210 (Backing 21xx)</span>
              <span class="font-mono-num" :class="moneyToneClass(comp3?.receivables_1210_backing_21xx)">
                {{
                  moneyText(
                    comp3?.receivables_1210_backing_21xx,
                    isBankFiltered ? 'N/A (Filter 1 Rekening)' : '—'
                  )
                }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Kasbon Karyawan (1220)</span>
              <span class="font-mono-num" :class="moneyToneClass(comp3?.employee_advances_1220_kasbon)">
                {{
                  moneyText(
                    comp3?.employee_advances_1220_kasbon,
                    isBankFiltered ? 'N/A (Filter 1 Rekening)' : '—'
                  )
                }}
              </span>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="text-[var(--muted)]">Kas + Piutang 1210 − (21xx + 2200)</span>
              <span class="font-mono-num font-semibold" :class="moneyToneClass(comp3?.economic_cash_plus_receivables_less_21xx_2200)">
                {{ moneyText(comp3?.economic_cash_plus_receivables_less_21xx_2200) }}
              </span>
            </div>
            <div class="pt-1.5 border-t border-[var(--line)] flex items-center justify-between gap-2 font-semibold">
              <span class="text-[var(--ink)]">Likuiditas Ekonomis Bersih (Kas + AR + Kasbon)</span>
              <span class="font-mono-num" :class="moneyToneClass(comp3?.net_economic_liquidity_with_ar_and_bon)">
                {{
                  moneyText(
                    comp3?.net_economic_liquidity_with_ar_and_bon,
                    isBankFiltered ? 'N/A (Filter 1 Rekening)' : '—'
                  )
                }}
              </span>
            </div>
          </div>
        </div>

        <!-- Kompartemen 2: Pool Program -->
        <div class="space-y-2">
          <h4 class="text-xs font-bold text-[var(--ink)]">
            Kompartemen 2 — Pool Dana per Program ({{ comp2Programs.length }} program)
          </h4>
          <div v-if="comp2Programs.length > 0" class="maarif-table-wrapper">
            <table class="maarif-table">
              <thead>
                <tr>
                  <th scope="col">Program</th>
                  <th scope="col" class="!text-right">Jumlah Dana</th>
                  <th scope="col" class="!text-right">Dialokasikan</th>
                  <th scope="col" class="!text-right">Realisasi Neto</th>
                  <th scope="col" class="!text-right">Saldo GL 21xx</th>
                  <th scope="col" class="!text-right">Saldo Tersedia</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="prog in comp2Programs" :key="prog.program_id ?? prog.program_name">
                  <td class="text-xs">
                    <span v-if="prog.program_code" class="font-mono-num font-semibold mr-1.5">
                      {{ prog.program_code }}
                    </span>
                    <span class="text-[var(--ink)]">{{ prog.program_name }}</span>
                  </td>
                  <td class="text-right font-mono-num text-xs">{{ prog.funds_count }}</td>
                  <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(prog.allocated) }}</td>
                  <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(prog.net_realized) }}</td>
                  <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(prog.gl_carrying_balance)">
                    {{ moneyText(prog.gl_carrying_balance) }}
                  </td>
                  <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(prog.available_balance)">
                    {{ moneyText(prog.available_balance) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <p v-else class="text-xs text-[var(--muted)] italic">Belum ada pool program pada Kompartemen 2.</p>
        </div>
      </div>
    </section>

    <!-- B. Posisi Kas per Rekening (`by_cash_account`) -->
    <section
      aria-label="Posisi Kas per Rekening"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">B. Posisi Kas per Rekening Bank &amp; Kas (11xx)</h3>
      </header>
      <div v-if="cashAccounts.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Kode Akun</th>
              <th scope="col">Rekening / Akun Kas</th>
              <th scope="col">No. Rekening</th>
              <th scope="col" class="!text-right">Saldo Kas GL</th>
              <th scope="col" class="!text-right">Dana Terikat</th>
              <th scope="col" class="!text-right">Kas Bebas Neto</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="acc in cashAccounts" :key="acc.account_id">
              <td class="font-mono-num text-xs whitespace-nowrap">{{ acc.account_code }}</td>
              <td class="text-xs">
                <p class="font-medium text-[var(--ink)]">{{ acc.account_name }}</p>
                <p v-if="acc.bank_name" class="text-[11px] text-[var(--muted)]">{{ acc.bank_name }}</p>
              </td>
              <td class="font-mono-num text-xs whitespace-nowrap">{{ acc.bank_account_number || '—' }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(acc.gl_cash_balance)">
                {{ moneyText(acc.gl_cash_balance) }}
              </td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap" :class="moneyToneClass(acc.restricted_fund_balance)">
                {{ moneyText(acc.restricted_fund_balance) }}
              </td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(acc.net_unrestricted_cash)">
                {{ moneyText(acc.net_unrestricted_cash) }}
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="canDrillAccount(acc.account_id)"
                  variant="ghost"
                  size="sm"
                  @click="emit('drillDown', 'account', acc.account_id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Tidak ada akun kas/bank tercatat.</p>
    </section>

    <!-- C. Posisi Dana (`by_fund`) -->
    <section
      aria-label="Posisi Dana"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">C. Posisi Dana per Master Dana (Subledger 21xx)</h3>
      </header>
      <div v-if="funds.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Kode &amp; Nama Dana</th>
              <th scope="col">Klasifikasi &amp; Akun</th>
              <th scope="col" class="!text-right">Dialokasikan</th>
              <th scope="col" class="!text-right">Komitmen</th>
              <th scope="col" class="!text-right">Realisasi Neto</th>
              <th scope="col" class="!text-right">Saldo GL 21xx</th>
              <th scope="col" class="!text-right">Saldo Tersedia</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="fund in funds" :key="fund.fund_id">
              <td class="text-xs">
                <p class="font-mono-num font-semibold text-[var(--ink)]">{{ fund.fund_code }}</p>
                <p class="text-[var(--ink-2)]">{{ fund.fund_name }}</p>
                <p v-if="fund.program_name" class="text-[11px] text-[var(--muted)]">
                  Program: {{ fund.program_name }}
                </p>
              </td>
              <td class="text-xs">
                <p>{{ fundTypeLabel(fund.fund_type) }}</p>
                <p class="font-mono-num text-[11px] text-[var(--muted)]">
                  {{ fund.control_account_code || '—' }}
                  <span v-if="fund.academic_year">· {{ fund.academic_year }}</span>
                </p>
              </td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(fund.allocated) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(fund.committed) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(fund.net_realized) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(fund.gl_carrying_balance)">
                {{ moneyText(fund.gl_carrying_balance) }}
              </td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(fund.available_balance)">
                {{ moneyText(fund.available_balance) }}
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="canDrillFund(fund.fund_id)"
                  variant="ghost"
                  size="sm"
                  @click="emit('drillDown', 'fund', fund.fund_id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Belum ada posisi dana terikat.</p>
    </section>

    <!-- D. Matriks Dana × Rekening Bank (`fund_x_bank_matrix`) -->
    <section
      aria-label="Matriks Dana dan Rekening Bank"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">D. Matriks Dana × Rekening Bank</h3>
      </header>
      <div v-if="fundBankMatrix.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Dana</th>
              <th scope="col">Rekening Bank</th>
              <th scope="col" class="!text-right">Dana Masuk</th>
              <th scope="col" class="!text-right">Dana Keluar</th>
              <th scope="col" class="!text-right">Saldo Bersih</th>
              <th scope="col" class="!text-right">Telusuri</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in fundBankMatrix"
              :key="`${row.fund_id}-${row.bank_account_id ?? 'unbanked'}`"
            >
              <td class="text-xs">
                <p class="font-mono-num font-semibold text-[var(--ink)]">{{ row.fund_code }}</p>
                <p class="text-[var(--ink-2)]">{{ row.fund_name }}</p>
              </td>
              <td class="text-xs">
                <p class="text-[var(--ink)]">{{ row.bank_name }}</p>
                <p class="font-mono-num text-[11px] text-[var(--muted)]">
                  {{ row.account_number || 'Non-Rekening / Internal' }}
                </p>
              </td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(row.inflow) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(row.outflow) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(row.net_balance)">
                {{ moneyText(row.net_balance) }}
              </td>
              <td class="text-right whitespace-nowrap">
                <AppButton
                  v-if="canDrillFund(row.fund_id)"
                  variant="ghost"
                  size="sm"
                  @click="emit('drillDown', 'fund', row.fund_id)"
                >
                  <Search :size="13" />
                  Drill-Down
                </AppButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">
        Belum ada persilangan alokasi dana terhadap rekening bank pada tanggal ini.
      </p>
    </section>

    <!-- E. Posisi Program (`by_program`) -->
    <section
      aria-label="Posisi Dana per Program"
      class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
    >
      <header class="px-4 py-3 border-b border-[var(--line)] bg-[var(--card-2)]">
        <h3 class="text-sm font-bold text-[var(--ink)]">E. Ringkasan Posisi per Program</h3>
      </header>
      <div v-if="programs.length > 0" class="maarif-table-wrapper">
        <table class="maarif-table">
          <thead>
            <tr>
              <th scope="col">Kode Program</th>
              <th scope="col">Nama Program</th>
              <th scope="col" class="!text-right">Dana</th>
              <th scope="col" class="!text-right">Dialokasikan</th>
              <th scope="col" class="!text-right">Komitmen</th>
              <th scope="col" class="!text-right">Realisasi Neto</th>
              <th scope="col" class="!text-right">Saldo GL 21xx</th>
              <th scope="col" class="!text-right">Saldo Tersedia</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="prog in programs" :key="prog.program_id ?? prog.program_name">
              <td class="font-mono-num text-xs whitespace-nowrap">{{ prog.program_code || '—' }}</td>
              <td class="text-xs text-[var(--ink)]">{{ prog.program_name }}</td>
              <td class="text-right font-mono-num text-xs">{{ prog.funds_count }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(prog.allocated) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(prog.committed) }}</td>
              <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(prog.net_realized) }}</td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(prog.gl_carrying_balance)">
                {{ moneyText(prog.gl_carrying_balance) }}
              </td>
              <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(prog.available_balance)">
                {{ moneyText(prog.available_balance) }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="p-4 text-xs text-[var(--muted)] italic">Belum ada data posisi per program.</p>
    </section>
  </div>
</template>
