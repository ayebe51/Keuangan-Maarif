<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ChevronDown, ChevronRight, Search } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  DrillDownTargetType,
  GeneralLedgerAccount,
  GeneralLedgerReportPayload,
} from '@/types/reports';

const props = defineProps<{
  report: GeneralLedgerReportPayload;
}>();

const emit = defineEmits<{
  drillDown: [targetType: DrillDownTargetType, targetId: number];
}>();

const { formatRupiah, parseMoneyToCents } = useMoney();

const expandedAccounts = ref<Set<number>>(new Set());

watch(
  () => props.report,
  () => {
    expandedAccounts.value = new Set();
  }
);

const accounts = computed<GeneralLedgerAccount[]>(() => props.report.accounts ?? []);
const summary = computed(() => props.report.summary ?? {});

function toggleAccount(accountId: number) {
  const next = new Set(expandedAccounts.value);
  if (next.has(accountId)) {
    next.delete(accountId);
  } else {
    next.add(accountId);
  }
  expandedAccounts.value = next;
}

function moneyText(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return '—';
  return formatRupiah(value);
}

function moneyToneClass(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') return 'text-[var(--muted)]';
  return parseMoneyToCents(value) < 0n ? 'text-[var(--bad)]' : 'text-[var(--ink)]';
}
</script>

<template>
  <div class="space-y-4" data-testid="general-ledger-renderer">
    <!-- Summary Strip -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Akun &amp; Mutasi</p>
        <p class="font-mono-num text-sm font-bold text-[var(--ink)] mt-1">
          {{ summary.account_count ?? accounts.length }} akun · {{ summary.movement_count ?? 0 }} mutasi
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Total Debit Periode</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.total_period_debit)">
          {{ moneyText(summary.total_period_debit) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Total Kredit Periode</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.total_period_credit)">
          {{ moneyText(summary.total_period_credit) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Keseimbangan Buku Besar</p>
        <div class="mt-1">
          <StatusPill
            :tone="
              summary.is_balanced === true
                ? 'good'
                : summary.is_balanced === false
                  ? 'bad'
                  : 'neutral'
            "
          >
            {{
              summary.is_balanced === true
                ? 'Seimbang'
                : summary.is_balanced === false
                  ? 'Tidak Seimbang'
                  : '—'
            }}
          </StatusPill>
        </div>
      </div>
    </div>

    <!-- Collapsible Account Sections -->
    <div v-if="accounts.length > 0" class="space-y-2.5">
      <section
        v-for="acc in accounts"
        :key="acc.account_id"
        class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
      >
        <div class="px-3.5 py-3 bg-[var(--card-2)] flex flex-wrap items-center justify-between gap-2">
          <button
            type="button"
            class="flex items-center gap-2 text-left min-w-0 flex-1 cursor-pointer"
            :aria-expanded="expandedAccounts.has(acc.account_id)"
            @click="toggleAccount(acc.account_id)"
          >
            <ChevronDown v-if="expandedAccounts.has(acc.account_id)" :size="15" class="shrink-0 text-[var(--muted)]" />
            <ChevronRight v-else :size="15" class="shrink-0 text-[var(--muted)]" />
            <div class="min-w-0">
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-mono-num text-xs font-bold text-[var(--ink)]">{{ acc.account_code }}</span>
                <span class="text-xs font-semibold text-[var(--ink)] truncate">{{ acc.account_name }}</span>
                <StatusPill plain tone="neutral">{{ acc.movement_count }} mutasi</StatusPill>
              </div>
              <div class="flex flex-wrap gap-x-4 gap-y-0.5 text-[11px] text-[var(--muted)] font-mono-num mt-0.5">
                <span>Awal: {{ moneyText(acc.opening_balance) }}</span>
                <span>Dr: {{ moneyText(acc.period_debit) }}</span>
                <span>Cr: {{ moneyText(acc.period_credit) }}</span>
              </div>
            </div>
          </button>

          <div class="flex items-center gap-3 shrink-0">
            <div class="text-right">
              <p class="text-[11px] text-[var(--muted)]">Saldo Akhir</p>
              <p class="font-mono-num text-xs font-bold" :class="moneyToneClass(acc.closing_balance)">
                {{ moneyText(acc.closing_balance) }}
              </p>
            </div>
            <AppButton
              v-if="typeof acc.account_id === 'number' && acc.account_id > 0"
              variant="ghost"
              size="sm"
              title="Telusuri jejak audit akun"
              @click="emit('drillDown', 'account', acc.account_id)"
            >
              <Search :size="13" />
              Akun
            </AppButton>
          </div>
        </div>

        <div v-if="expandedAccounts.has(acc.account_id)" class="border-t border-[var(--line)] p-3">
          <div v-if="acc.movements?.length" class="maarif-table-wrapper">
            <table class="maarif-table">
              <thead>
                <tr>
                  <th scope="col">Tanggal</th>
                  <th scope="col">No. Jurnal</th>
                  <th scope="col">Keterangan</th>
                  <th scope="col" class="!text-right">Debit</th>
                  <th scope="col" class="!text-right">Kredit</th>
                  <th scope="col" class="!text-right">Saldo Berjalan</th>
                  <th scope="col" class="!text-right">Telusuri</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="m in acc.movements" :key="m.journal_line_id">
                  <td class="font-mono-num text-xs whitespace-nowrap">{{ m.entry_date || '—' }}</td>
                  <td class="font-mono-num text-xs whitespace-nowrap">{{ m.entry_number }}</td>
                  <td class="text-xs text-[var(--ink)]">{{ m.description || '—' }}</td>
                  <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(m.debit) }}</td>
                  <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(m.credit) }}</td>
                  <td class="text-right font-mono-num text-xs font-semibold whitespace-nowrap" :class="moneyToneClass(m.running_balance)">
                    {{ moneyText(m.running_balance) }}
                  </td>
                  <td class="text-right whitespace-nowrap">
                    <AppButton
                      v-if="typeof m.journal_entry_id === 'number' && m.journal_entry_id > 0"
                      variant="ghost"
                      size="sm"
                      title="Telusuri jejak audit jurnal"
                      @click="emit('drillDown', 'journal_entry', m.journal_entry_id)"
                    >
                      <Search :size="13" />
                      Drill-Down
                    </AppButton>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <p v-else class="text-xs text-[var(--muted)] italic">
            Tidak ada mutasi dalam periode ini (saldo terbawa dari periode sebelumnya).
          </p>
        </div>
      </section>
    </div>

    <div
      v-else
      class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-6 text-center text-xs text-[var(--muted)]"
    >
      Belum ada data buku besar pada periode yang dipilih.
    </div>
  </div>
</template>
