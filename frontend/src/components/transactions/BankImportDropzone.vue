<script setup lang="ts">
import { computed, ref, useId } from 'vue';
import { useMutation, useQueryClient } from '@tanstack/vue-query';
import { AlertTriangle, FileSpreadsheet, UploadCloud, X } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import AppField from '@/components/ui/AppField.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { uploadBankImport } from '@/services/transactionsApi';
import { extractApiError } from '@/services/api';
import { useNotificationStore } from '@/stores/notificationStore';
import type { BankAccountRecord } from '@/types/accounting';
import type { BankImportRecord } from '@/types/transactions';

const props = defineProps<{
  bankAccounts: BankAccountRecord[];
}>();

const emit = defineEmits<{
  imported: [batch: BankImportRecord];
}>();

const queryClient = useQueryClient();
const notifications = useNotificationStore();

const fileInputId = useId();
const fileInputRef = ref<HTMLInputElement | null>(null);
const selectedBankId = ref<string>(props.bankAccounts[0] ? String(props.bankAccounts[0].id) : '');
const sheetName = ref('');
const selectedFile = ref<File | null>(null);
const isDragging = ref(false);
const uploadProgress = ref(0);
const fileError = ref('');
const duplicateConflict = ref<string | null>(null);

const activeBankAccounts = computed(() => props.bankAccounts.filter((b) => b.is_active && b.type !== 'cash'));

function validateAndSetFile(file: File | null) {
  fileError.value = '';
  duplicateConflict.value = null;
  if (!file) {
    selectedFile.value = null;
    return;
  }
  const ext = file.name.split('.').pop()?.toLowerCase() ?? '';
  if (!['xlsx', 'csv', 'txt'].includes(ext)) {
    fileError.value = `Format file .${ext || 'tidak dikenal'} belum didukung. Gunakan file .xlsx, .csv, atau .txt.`;
    selectedFile.value = null;
    return;
  }
  selectedFile.value = file;
}

function handleFileChange(event: Event) {
  const input = event.target as HTMLInputElement;
  validateAndSetFile(input.files?.[0] ?? null);
}

function handleDrop(event: DragEvent) {
  isDragging.value = false;
  const file = event.dataTransfer?.files?.[0] ?? null;
  validateAndSetFile(file);
}

function clearFile() {
  selectedFile.value = null;
  fileError.value = '';
  duplicateConflict.value = null;
  if (fileInputRef.value) {
    fileInputRef.value.value = '';
  }
}

const uploadMutation = useMutation({
  mutationFn: (allowDuplicate: boolean) => {
    if (!selectedFile.value || !selectedBankId.value) {
      throw new Error('Pilih rekening bank dan file rekening koran terlebih dahulu.');
    }
    uploadProgress.value = 0;
    return uploadBankImport(
      {
        file: selectedFile.value,
        bank_account_id: Number(selectedBankId.value),
        sheet_name: sheetName.value.trim() || undefined,
        allow_duplicate_file: allowDuplicate,
      },
      (pct) => {
        uploadProgress.value = pct;
      }
    );
  },
  onSuccess: async (batch) => {
    duplicateConflict.value = null;
    uploadProgress.value = 100;
    notifications.push(
      `Berhasil mengimpor ${batch.imported_rows} baris dari ${batch.filename}.`,
      batch.has_discrepancies ? 'warn' : 'good'
    );
    clearFile();
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['bank-imports'] }),
      queryClient.invalidateQueries({ queryKey: ['bank-transactions'] }),
      queryClient.invalidateQueries({ queryKey: ['unclassified-transactions'] }),
    ]);
    emit('imported', batch);
  },
  onError: (err) => {
    uploadProgress.value = 0;
    const info = extractApiError(err);
    if (info.status === 409 || info.code === 'DUPLICATE_IMPORT') {
      duplicateConflict.value = info.message;
      return;
    }
    fileError.value = info.message;
    notifications.push(info.message, 'bad');
  },
});

function submitImport(allowDuplicate = false) {
  fileError.value = '';
  if (!selectedBankId.value) {
    fileError.value = 'Pilih rekening bank BRI tujuan sebelum mengunggah.';
    return;
  }
  if (!selectedFile.value) {
    fileError.value = 'Pilih atau seret file rekening koran (.xlsx, .csv, .txt).';
    return;
  }
  uploadMutation.mutate(allowDuplicate);
}
</script>

<template>
  <AppCard>
    <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
      <div>
        <h2 class="text-base font-semibold text-[var(--ink)]">Unggah Rekening Koran Bank</h2>
        <p class="text-xs text-[var(--muted)] mt-0.5">
          Mendukung format resmi BRI (.xlsx, .csv, .txt) hingga 10 MB dengan deteksi duplikat otomatis.
        </p>
      </div>
      <StatusPill tone="info" plain>Single Source Ingestion</StatusPill>
    </div>

    <div class="grid md:grid-cols-12 gap-4 items-start">
      <div class="md:col-span-4 space-y-3">
        <AppField label="Rekening Bank Tujuan" required>
          <template #default="{ id }">
            <select :id="id" v-model="selectedBankId" class="maarif-input">
              <option value="">Pilih rekening bank...</option>
              <option v-for="bank in activeBankAccounts" :key="bank.id" :value="String(bank.id)">
                {{ bank.bank_name }} - {{ bank.account_number }}
              </option>
            </select>
          </template>
        </AppField>

        <AppField label="Nama Sheet Excel (Opsional)" hint="Kosongkan untuk membaca sheet pertama.">
          <template #default="{ id, describedBy }">
            <input
              :id="id"
              v-model="sheetName"
              type="text"
              :aria-describedby="describedBy"
              class="maarif-input"
              placeholder="Contoh: BRI_308"
            />
          </template>
        </AppField>
      </div>

      <div class="md:col-span-8 space-y-3">
        <div
          :class="[
            'rounded-[14px] border-2 border-dashed p-5 transition-colors text-center',
            isDragging
              ? 'border-[var(--accent)] bg-[var(--accent-soft)]/35'
              : 'border-[var(--line-2)] bg-[var(--card-2)]',
          ]"
          @dragover.prevent="isDragging = true"
          @dragleave.prevent="isDragging = false"
          @drop.prevent="handleDrop"
        >
          <input
            :id="fileInputId"
            ref="fileInputRef"
            type="file"
            accept=".xlsx,.csv,.txt"
            class="visually-hidden"
            @change="handleFileChange"
          />

          <div v-if="!selectedFile" class="space-y-2.5">
            <div class="w-11 h-11 rounded-xl bg-[var(--accent-soft)] text-[var(--accent-text)] grid place-items-center mx-auto">
              <UploadCloud class="w-5 h-5" aria-hidden="true" />
            </div>
            <div class="text-sm font-semibold text-[var(--ink)]">
              Seret file rekening koran ke sini, atau pilih dari perangkat Anda
            </div>
            <p class="text-xs text-[var(--muted)]">
              Ekstensi diizinkan: .xlsx, .csv, .txt
            </p>
            <div class="pt-1">
              <AppButton type="button" size="sm" variant="secondary" @click="fileInputRef?.click()">
                Pilih File Rekening Koran
              </AppButton>
            </div>
          </div>

          <div v-else class="flex flex-wrap items-center justify-between gap-3 text-left">
            <div class="flex items-center gap-3 min-w-0">
              <span class="w-10 h-10 rounded-xl bg-[var(--accent-soft)] text-[var(--accent-text)] grid place-items-center shrink-0">
                <FileSpreadsheet class="w-5 h-5" aria-hidden="true" />
              </span>
              <div class="min-w-0">
                <div class="text-sm font-semibold text-[var(--ink)] truncate">{{ selectedFile.name }}</div>
                <div class="text-xs text-[var(--muted)] font-mono-num">
                  {{ Math.max(1, Math.round(selectedFile.size / 1024)) }} KB
                </div>
              </div>
            </div>
            <div class="flex items-center gap-2">
              <AppButton
                size="sm"
                variant="ghost"
                :aria-label="`Hapus file ${selectedFile.name}`"
                @click="clearFile"
              >
                <X class="w-4 h-4" aria-hidden="true" />
                Ganti File
              </AppButton>
              <AppButton
                size="sm"
                variant="primary"
                :loading="uploadMutation.isPending.value"
                @click="submitImport(false)"
              >
                Unggah &amp; Normalisasi
              </AppButton>
            </div>
          </div>
        </div>

        <!-- Upload Progress -->
        <div v-if="uploadMutation.isPending.value" class="space-y-1.5" role="status" aria-live="polite">
          <div class="flex items-center justify-between text-xs font-semibold text-[var(--ink-2)]">
            <label :for="`${fileInputId}-progress`">Mengunggah dan memproses mutasi rekening koran...</label>
            <span class="font-mono-num">{{ uploadProgress }}%</span>
          </div>
          <progress
            :id="`${fileInputId}-progress`"
            class="maarif-progress"
            :value="uploadProgress > 0 ? uploadProgress : undefined"
            max="100"
          />
        </div>

        <!-- Validation / Format Error -->
        <div
          v-if="fileError"
          role="alert"
          class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] px-3.5 py-2.5 text-xs font-semibold"
        >
          {{ fileError }}
        </div>

        <!-- 409 DUPLICATE_IMPORT Conflict Prompt -->
        <div
          v-if="duplicateConflict"
          role="alert"
          class="rounded-xl bg-[var(--warn-soft)] border border-[var(--warn)]/40 p-3.5 flex flex-wrap items-center justify-between gap-3"
        >
          <div class="flex items-start gap-2.5 text-xs text-[var(--warn)]">
            <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
            <div>
              <p class="font-bold">File Terdeteksi Duplikat (409 DUPLICATE_IMPORT)</p>
              <p class="text-[var(--ink-2)] mt-0.5">{{ duplicateConflict }}</p>
            </div>
          </div>
          <div class="flex items-center gap-2">
            <AppButton size="sm" variant="ghost" @click="duplicateConflict = null">Batalkan</AppButton>
            <AppButton
              size="sm"
              variant="gold"
              :loading="uploadMutation.isPending.value"
              @click="submitImport(true)"
            >
              Tetap Impor (Izinkan Duplikat)
            </AppButton>
          </div>
        </div>
      </div>
    </div>
  </AppCard>
</template>
