<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ChevronDown, ChevronRight, Landmark, Search } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import type {
  BankBookEntry,
  BankBookReportPayload,
  DrillDownTargetType,
} from '@/types/reports';

const props = defineProps<{
  report: BankBookReportPayload;
}>();

const emit = defineEmits<{
  drillDown: [targetType: DrillDownTargetType, targetId: number];
}>();

const { formatRupiah, parseMoneyToCents } = useMoney();

const bankBooks = computed<BankBookEntry[]>(() => props.report.bank_books ?? []);
const summary = computed(() => props.report.summary ?? {});

const expandedBankIds = ref<Set<number>>(new Set());

watch(
  bankBooks,
  (list) => {
    // Expand first bank account by default for immediate operational visibility
    if (list.length > 0 && expandedBankIds.value.size === 0) {
      expandedBankIds.value = new Set([list[0].bank_account.id]);
    }
  },
  { immediate: true }
);

function toggleBank(id: number) {
  const next = new Set(expandedBankIds.value);
  if (next.has(id)) {
    next.delete(id);
  } else {
    next.add(id);
  }
  expandedBankIds.value = next;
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
  <div class="space-y-4" data-testid="bank-book-renderer">
    <!-- Grand Summary -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Total Saldo Awal ({{ summary.bank_account_count ?? bankBooks.length }} Rekening)</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.total_opening_balance)">
          {{ moneyText(summary.total_opening_balance) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Total Masuk (Debit GL)</p>
        <p class="font-mono-num text-sm font-bold mt-1 text-[var(--good)]">
          {{ moneyText(summary.total_debit_in) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3">
        <p class="text-xs text-[var(--muted)]">Total Keluar (Kredit GL)</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.total_credit_out)">
          {{ moneyText(summary.total_credit_out) }}
        </p>
      </div>
      <div class="rounded-xl border border-[var(--accent)]/30 bg-[var(--accent-soft)] p-3">
        <p class="text-xs font-medium text-[var(--ink-2)]">Total Saldo Akhir Buku Bank</p>
        <p class="font-mono-num text-sm font-bold mt-1" :class="moneyToneClass(summary.total_closing_balance)">
          {{ moneyText(summary.total_closing_balance) }}
        </p>
      </div>
    </div>

    <!-- Separate Sections per Bank Account -->
    <div v-if="bankBooks.length > 0" class="space-y-3">
      <section
        v-for="book in bankBooks"
        :key="book.bank_account.id"
        class="rounded-xl border border-[var(--line)] bg-[var(--card)] overflow-hidden"
      >
        <header class="px-4 py-3 bg-[var(--card-2)] border-b border-[var(--line)] flex flex-wrap items-center justify-between gap-2">
          <button
            type="button"
            class="flex items-center gap-2 text-left min-w-0 flex-1 cursor-pointer"
            :aria-expanded="expandedBankIds.has(book.bank_account.id)"
            @click="toggleBank(book.bank_account.id)"
          >
            <ChevronDown v-if="expandedBankIds.has(book.bank_account.id)" :size="15" class="shrink-0 text-[var(--muted)]" />
            <ChevronRight v-else :size="15" class="shrink-0 text-[var(--muted)]" />
            <Landmark :size="15" class="shrink-0 text-[var(--accent-text)]" />
            <div class="min-w-0">
              <p class="text-xs font-bold text-[var(--ink)] truncate">
                {{ book.bank_account.bank_name }} — {{ book.bank_account.account_name || book.bank_account.account_number }}
              </p>
              <p class="text-[11px] font-mono-num text-[var(--muted)]">
                No. Rek: {{ book.bank_account.account_number || '—' }} · COA {{ book.bank_account.coa_code }} ({{ book.bank_account.coa_name }})
              </p>
            </div>
          </button>

          <div class="flex items-center gap-2 shrink-0">
            <StatusPill
              v-if="book.statement_summary?.latest_reconciliation"
              plain
              :tone="book.statement_summary.latest_reconciliation.status === 'completed' ? 'good' : 'warn'"
            >
              Rekon: {{ book.statement_summary.latest_reconciliation.status }}
            </StatusPill>
            <AppButton
              v-if="book.bank_account.coa_account_id > 0"
              variant="ghost"
              size="sm"
              title="Telusuri jejak audit akun GL bank"
              @click="emit('drillDown', 'account', book.bank_account.coa_account_id)"
            >
              <Search :size="13" />
              Akun GL
            </AppButton>
          </div>
        </header>

        <!-- Account KPI Strip -->
        <div class="px-4 py-3 grid grid-cols-2 lg:grid-cols-4 gap-3 text-xs border-b border-[var(--line)] bg-[var(--card)]">
          <div>
            <p class="text-[11px] text-[var(--muted)]">Saldo Awal GL</p>
            <p class="font-mono-num font-semibold" :class="moneyToneClass(book.gl_summary?.opening_balance)">
              {{ moneyText(book.gl_summary?.opening_balance) }}
            </p>
          </div>
          <div>
            <p class="text-[11px] text-[var(--muted)]">Mutasi Masuk / Keluar (GL)</p>
            <p class="font-mono-num">
              <span class="text-[var(--good)]">+{{ moneyText(book.gl_summary?.total_debit_in) }}</span>
              <span class="text-[var(--muted)]"> / </span>
              <span>-{{ moneyText(book.gl_summary?.total_credit_out) }}</span>
            </p>
          </div>
          <div>
            <p class="text-[11px] text-[var(--muted)]">Saldo Akhir GL ({{ book.gl_summary?.movement_count ?? 0 }} mutasi)</p>
            <p class="font-mono-num font-bold" :class="moneyToneClass(book.gl_summary?.closing_balance)">
              {{ moneyText(book.gl_summary?.closing_balance) }}
            </p>
          </div>
          <div>
            <p class="text-[11px] text-[var(--muted)]">Mutasi Rekening Koran ({{ book.statement_summary?.row_count ?? 0 }} baris)</p>
            <p class="font-mono-num text-[11px]">
              In {{ moneyText(book.statement_summary?.total_in) }} · Out {{ moneyText(book.statement_summary?.total_out) }}
            </p>
          </div>
        </div>

        <!-- Movements Table -->
        <div v-if="expandedBankIds.has(book.bank_account.id)" class="p-3">
          <div v-if="book.movements?.length" class="maarif-table-wrapper">
            <table class="maarif-table">
              <thead>
                <tr>
                  <th scope="col">Tanggal</th>
                  <th scope="col">No. Jurnal / Ref</th>
                  <th scope="col">Keterangan</th>
                  <th scope="col">Arah</th>
                  <th scope="col" class="!text-right">Masuk (Debit)</th>
                  <th scope="col" class="!text-right">Keluar (Kredit)</th>
                  <th scope="col" class="!text-right">Saldo Berjalan</th>
                  <th scope="col" class="!text-right">Telusuri</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="m in book.movements" :key="m.journal_line_id">
                  <td class="font-mono-num text-xs whitespace-nowrap">{{ m.entry_date || '—' }}</td>
                  <td class="font-mono-num text-xs whitespace-nowrap">
                    <p>{{ m.entry_number }}</p>
                    <p v-if="m.reference" class="text-[11px] text-[var(--muted)]">{{ m.reference }}</p>
                  </td>
                  <td class="text-xs text-[var(--ink)]">{{ m.description || '—' }}</td>
                  <td class="whitespace-nowrap">
                    <StatusPill plain :tone="m.direction === 'IN' ? 'good' : 'warn'">
                      {{ m.direction }}
                    </StatusPill>
                  </td>
                  <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(m.debit_in) }}</td>
                  <td class="text-right font-mono-num text-xs whitespace-nowrap">{{ moneyText(m.credit_out) }}</td>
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
            Tidak ada mutasi buku bank pada periode ini untuk rekening ini.
          </p>
        </div>
      </section>
    </div>

    <div
      v-else
      class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-6 text-center text-xs text-[var(--muted)]"
    >
      Belum ada rekening bank aktif untuk ditampilkan.
    </div>
  </div>
</template>
