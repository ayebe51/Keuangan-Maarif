<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { AlertTriangle, Plus, ShieldAlert, Trash2 } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppField from '@/components/ui/AppField.vue';
import AppModal from '@/components/ui/AppModal.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useMoney } from '@/composables/useMoney';
import { extractApiError } from '@/services/api';
import { createManualJournal, fetchFundOptions } from '@/services/journalsApi';
import { fetchAccounts, fetchBankAccounts, fetchCounterparties } from '@/services/masterDataApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type { AccountRecord, BankAccountRecord, CounterpartyRecord } from '@/types/accounting';
import {
  getProtectedControlAccountInfo,
  isProtectedManualJournalAccount,
  type FundOptionRecord,
  type JournalEntryRecord,
  type JournalEntryType,
} from '@/types/journals';

interface DraftLineRow {
  uid: number;
  account_id: number | null;
  debit: string;
  credit: string;
  description: string;
  bank_account_id: number | null;
  counterparty_id: number | null;
}

const props = defineProps<{
  open: boolean;
}>();

const emit = defineEmits<{
  close: [];
  created: [entry: JournalEntryRecord];
}>();

const {
  parseMoneyToCents,
  centsToDecimalString,
  formatRupiah,
} = useMoney();
const notify = useNotificationStore();

let lineUidSeed = 1;
function makeEmptyLine(): DraftLineRow {
  return {
    uid: lineUidSeed++,
    account_id: null,
    debit: '0',
    credit: '0',
    description: '',
    bank_account_id: null,
    counterparty_id: null,
  };
}

const loadingOptions = ref(false);
const submitting = ref(false);
const formError = ref<string | null>(null);
const accounts = ref<AccountRecord[]>([]);
const bankAccounts = ref<BankAccountRecord[]>([]);
const counterparties = ref<CounterpartyRecord[]>([]);
const funds = ref<FundOptionRecord[]>([]);

const form = reactive<{
  entry_date: string;
  entry_type: JournalEntryType;
  reference: string;
  description: string;
  lines: DraftLineRow[];
}>({
  entry_date: new Date().toISOString().slice(0, 10),
  entry_type: 'adjustment',
  reference: '',
  description: '',
  lines: [makeEmptyLine(), makeEmptyLine()],
});

const postableAccounts = computed(() =>
  accounts.value.filter((a) => a.is_postable && a.is_active !== false)
);

const fundBoundAccountIds = computed(() => {
  const ids = new Set<number>();
  for (const fund of funds.value) {
    if (typeof fund.account_id === 'number') {
      ids.add(fund.account_id);
    }
  }
  return ids;
});

function isAccountBlocked(account: AccountRecord): boolean {
  return isProtectedManualJournalAccount(account, fundBoundAccountIds.value);
}

function getAccountBlockBadge(account: AccountRecord): string | null {
  return getProtectedControlAccountInfo(account, fundBoundAccountIds.value)?.badge ?? null;
}

const selectedBlockedAccounts = computed(() => {
  const blocked: AccountRecord[] = [];
  for (const line of form.lines) {
    if (!line.account_id) continue;
    const acc = postableAccounts.value.find((a) => a.id === line.account_id);
    if (acc && isAccountBlocked(acc)) {
      blocked.push(acc);
    }
  }
  return blocked;
});

function safeParseCents(val: string): bigint | null {
  try {
    return parseMoneyToCents(val);
  } catch {
    return null;
  }
}

const totalDebitCents = computed<bigint>(() => {
  let acc = 0n;
  for (const line of form.lines) {
    const cents = safeParseCents(line.debit);
    if (cents !== null && cents > 0n) acc += cents;
  }
  return acc;
});

const totalCreditCents = computed<bigint>(() => {
  let acc = 0n;
  for (const line of form.lines) {
    const cents = safeParseCents(line.credit);
    if (cents !== null && cents > 0n) acc += cents;
  }
  return acc;
});

const diffCents = computed<bigint>(() => totalDebitCents.value - totalCreditCents.value);

const isBalanced = computed(
  () => totalDebitCents.value > 0n && totalDebitCents.value === totalCreditCents.value
);

const hasPositiveLineWithAccount = computed(() =>
  form.lines.every((line) => {
    if (!line.account_id) return false;
    const dr = safeParseCents(line.debit);
    const cr = safeParseCents(line.credit);
    if (dr === null || cr === null) return false;
    if (dr < 0n || cr < 0n) return false;
    if (dr > 0n && cr > 0n) return false;
    return dr > 0n || cr > 0n;
  })
);

const canSubmit = computed(
  () =>
    !submitting.value &&
    form.lines.length >= 2 &&
    form.description.trim().length > 0 &&
    Boolean(form.entry_date) &&
    isBalanced.value &&
    hasPositiveLineWithAccount.value &&
    selectedBlockedAccounts.value.length === 0
);

async function loadOptions() {
  if (accounts.value.length > 0) return;
  loadingOptions.value = true;
  try {
    const [accList, bankList, cpList, fundList] = await Promise.all([
      fetchAccounts({ is_postable: true }),
      fetchBankAccounts({ is_active: true }),
      fetchCounterparties(),
      fetchFundOptions(),
    ]);
    accounts.value = accList;
    bankAccounts.value = bankList;
    counterparties.value = cpList;
    funds.value = fundList;
  } catch (err) {
    formError.value = extractApiError(err).message;
  } finally {
    loadingOptions.value = false;
  }
}

function resetForm() {
  form.entry_date = new Date().toISOString().slice(0, 10);
  form.entry_type = 'adjustment';
  form.reference = '';
  form.description = '';
  form.lines = [makeEmptyLine(), makeEmptyLine()];
  formError.value = null;
}

watch(
  () => props.open,
  (isOpen) => {
    if (isOpen) {
      resetForm();
      loadOptions();
    }
  }
);

onMounted(() => {
  if (props.open) {
    loadOptions();
  }
});

function addLine() {
  form.lines.push(makeEmptyLine());
}

function removeLine(idx: number) {
  if (form.lines.length <= 2) return;
  form.lines.splice(idx, 1);
}

function onDebitInput(line: DraftLineRow) {
  const dr = safeParseCents(line.debit);
  const cr = safeParseCents(line.credit);
  if (dr !== null && cr !== null && dr > 0n && cr > 0n) {
    line.credit = '0';
  }
}

function onCreditInput(line: DraftLineRow) {
  const dr = safeParseCents(line.debit);
  const cr = safeParseCents(line.credit);
  if (dr !== null && cr !== null && cr > 0n && dr > 0n) {
    line.debit = '0';
  }
}

async function handleSubmit() {
  formError.value = null;

  if (selectedBlockedAccounts.value.length > 0) {
    const first = selectedBlockedAccounts.value[0];
    const info = getProtectedControlAccountInfo(first, fundBoundAccountIds.value);
    formError.value =
      info?.reason ??
      `Akun kontrol ${first.code} (${first.name}) diblokir pada jurnal manual. Gunakan workflow subledger resmi.`;
    return;
  }

  if (!isBalanced.value) {
    formError.value = 'Total Debit dan Kredit harus sama dan lebih besar dari Rp 0,00.';
    return;
  }

  if (!hasPositiveLineWithAccount.value) {
    formError.value = 'Setiap baris jurnal wajib memilih akun COA serta mengisi Debit atau Kredit secara terpisah.';
    return;
  }

  submitting.value = true;
  try {
    const res = await createManualJournal({
      entry_date: form.entry_date,
      entry_type: form.entry_type,
      reference: form.reference.trim() || null,
      description: form.description.trim(),
      lines: form.lines.map((line) => ({
        account_id: Number(line.account_id),
        debit: centsToDecimalString(parseMoneyToCents(line.debit)),
        credit: centsToDecimalString(parseMoneyToCents(line.credit)),
        description: line.description.trim() || null,
        bank_account_id: line.bank_account_id ?? null,
        counterparty_id: line.counterparty_id ?? null,
      })),
    });
    notify.push(res.message, 'good');
    emit('created', res.data);
    emit('close');
  } catch (err) {
    formError.value = extractApiError(err).message;
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <AppModal
    :open="open"
    wide
    title="Buat Draft Jurnal Manual"
    subtitle="Draft harus seimbang (Debit = Kredit) sebelum disimpan dan membutuhkan persetujuan Checker (DEC-002)."
    @close="emit('close')"
  >
    <div class="space-y-4">
      <div
        class="rounded-xl border border-[var(--warn)]/30 bg-[var(--warn-soft)] p-3.5 text-xs text-[var(--ink)] flex items-start gap-2.5"
      >
        <ShieldAlert :size="16" class="text-[var(--warn)] shrink-0 mt-0.5" />
        <div class="space-y-1">
          <p class="font-semibold">Proteksi Akun Kontrol Subledger</p>
          <p class="text-[var(--ink-2)]">
            Akun kontrol subledger — Piutang (<span class="font-mono-num font-semibold">1210</span>),
            Dana Terikat (<span class="font-mono-num font-semibold">21xx</span> / AD-F05),
            Titipan / Unapplied Cash (<span class="font-mono-num font-semibold">2200</span>), dan
            Utang Honor (<span class="font-mono-num font-semibold">2300</span>) — diblokir dari jurnal manual langsung
            agar saldo buku besar dan subledger tetap sinkron 100%. Gunakan modul transaksi terkait untuk akun tersebut.
          </p>
        </div>
      </div>

      <div
        v-if="formError"
        role="alert"
        class="rounded-xl border border-[var(--bad)]/30 bg-[var(--bad-soft)] p-3 text-xs text-[var(--bad)] flex items-start gap-2"
      >
        <AlertTriangle :size="15" class="shrink-0 mt-0.5" />
        <span>{{ formError }}</span>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <AppField v-slot="{ id }" label="Tanggal Jurnal" required>
          <input :id="id" v-model="form.entry_date" type="date" class="maarif-input" />
        </AppField>

        <AppField v-slot="{ id }" label="Jenis Jurnal" required>
          <select :id="id" v-model="form.entry_type" class="maarif-input">
            <option value="adjustment">Penyesuaian (Adjustment)</option>
            <option value="receipt">Penerimaan (Receipt)</option>
            <option value="payment">Pengeluaran (Payment)</option>
          </select>
        </AppField>

        <AppField v-slot="{ id }" label="Nomor Referensi (Opsional)">
          <input
            :id="id"
            v-model="form.reference"
            type="text"
            maxlength="100"
            class="maarif-input"
            placeholder="Contoh: MEMO-2026-001"
          />
        </AppField>
      </div>

      <AppField v-slot="{ id }" label="Uraian / Keterangan Umum" required>
        <textarea
          :id="id"
          v-model="form.description"
          rows="2"
          maxlength="500"
          class="maarif-input"
          placeholder="Contoh: Penyesuaian reklasifikasi beban operasional bulan berjalan"
        />
      </AppField>

      <div class="space-y-2.5">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-[var(--muted)]">
            Baris Akun Jurnal ({{ form.lines.length }} baris)
          </h3>
          <AppButton variant="secondary" size="sm" @click="addLine">
            <Plus :size="14" />
            Tambah Baris
          </AppButton>
        </div>

        <div class="space-y-3">
          <div
            v-for="(line, idx) in form.lines"
            :key="line.uid"
            class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3.5 space-y-3"
          >
            <div class="flex items-center justify-between gap-2">
              <span class="text-xs font-semibold text-[var(--ink-2)]">Baris #{{ idx + 1 }}</span>
              <AppButton
                v-if="form.lines.length > 2"
                variant="ghost"
                size="sm"
                aria-label="Hapus baris jurnal"
                @click="removeLine(idx)"
              >
                <Trash2 :size="14" class="text-[var(--bad)]" />
                Hapus
              </AppButton>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-12 gap-3">
              <div class="md:col-span-6">
                <AppField v-slot="{ id }" label="Akun COA" required>
                  <select :id="id" v-model="line.account_id" class="maarif-input">
                    <option :value="null">-- Pilih Akun COA --</option>
                    <option
                      v-for="acc in postableAccounts"
                      :key="acc.id"
                      :value="acc.id"
                      :disabled="isAccountBlocked(acc)"
                    >
                      {{ acc.code }} - {{ acc.name }}{{ getAccountBlockBadge(acc) ? ` ${getAccountBlockBadge(acc)}` : '' }}
                    </option>
                  </select>
                </AppField>
              </div>

              <div class="md:col-span-3">
                <AppField v-slot="{ id }" label="Debit (Rp)">
                  <input
                    :id="id"
                    v-model="line.debit"
                    type="text"
                    inputmode="decimal"
                    class="maarif-input font-mono-num text-right"
                    @input="onDebitInput(line)"
                  />
                </AppField>
              </div>

              <div class="md:col-span-3">
                <AppField v-slot="{ id }" label="Kredit (Rp)">
                  <input
                    :id="id"
                    v-model="line.credit"
                    type="text"
                    inputmode="decimal"
                    class="maarif-input font-mono-num text-right"
                    @input="onCreditInput(line)"
                  />
                </AppField>
              </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
              <AppField v-slot="{ id }" label="Keterangan Baris (Opsional)">
                <input
                  :id="id"
                  v-model="line.description"
                  type="text"
                  maxlength="300"
                  class="maarif-input"
                  placeholder="Detail baris..."
                />
              </AppField>

              <AppField v-slot="{ id }" label="Rekening Bank (Opsional)">
                <select :id="id" v-model="line.bank_account_id" class="maarif-input">
                  <option :value="null">-- Tidak ditentukan --</option>
                  <option v-for="bank in bankAccounts" :key="bank.id" :value="bank.id">
                    {{ bank.account_name }} ({{ bank.account_number }})
                  </option>
                </select>
              </AppField>

              <AppField v-slot="{ id }" label="Pihak Terkait (Opsional)">
                <select :id="id" v-model="line.counterparty_id" class="maarif-input">
                  <option :value="null">-- Tidak ditentukan --</option>
                  <option v-for="cp in counterparties" :key="cp.id" :value="cp.id">
                    {{ cp.name }}
                  </option>
                </select>
              </AppField>
            </div>
          </div>
        </div>
      </div>

      <div
        role="status"
        aria-live="polite"
        data-testid="manual-journal-balance-bar"
        class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-4 flex flex-wrap items-center justify-between gap-3"
      >
        <div class="flex flex-wrap items-center gap-5 text-xs">
          <div>
            <p class="text-[var(--muted)]">Total Debit</p>
            <p class="font-mono-num text-sm font-bold text-[var(--debit-text)]">
              {{ formatRupiah(centsToDecimalString(totalDebitCents)) }}
            </p>
          </div>
          <div>
            <p class="text-[var(--muted)]">Total Kredit</p>
            <p class="font-mono-num text-sm font-bold text-[var(--credit-text)]">
              {{ formatRupiah(centsToDecimalString(totalCreditCents)) }}
            </p>
          </div>
          <div>
            <p class="text-[var(--muted)]">Selisih</p>
            <p
              :class="[
                'font-mono-num text-sm font-bold',
                diffCents === 0n ? 'text-[var(--good)]' : 'text-[var(--bad)]',
              ]"
            >
              {{ formatRupiah(centsToDecimalString(diffCents)) }}
            </p>
          </div>
        </div>

        <StatusPill :tone="isBalanced ? 'good' : 'warn'">
          {{ isBalanced ? 'Seimbang (Debit = Kredit)' : 'Belum Seimbang' }}
        </StatusPill>
      </div>
    </div>

    <template #footer="{ close }">
      <AppButton variant="ghost" @click="close">Batal</AppButton>
      <AppButton
        variant="primary"
        :loading="submitting || loadingOptions"
        :disabled="!canSubmit"
        @click="handleSubmit"
      >
        Simpan Draft Jurnal
      </AppButton>
    </template>
  </AppModal>
</template>
