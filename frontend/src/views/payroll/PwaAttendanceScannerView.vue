<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import jsQR from 'jsqr';
import {
  AlertTriangle,
  Camera,
  CheckCircle2,
  Clock,
  Download,
  KeyRound,
  MapPin,
  Navigation,
  QrCode,
  RefreshCw,
  ShieldCheck,
  XCircle,
} from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { extractApiError } from '@/services/api';
import {
  fetchPwaMyHistory,
  fetchPwaScannerContext,
  getStoredPwaDeviceToken,
  requestPwaScanChallenge,
  setStoredPwaDeviceToken,
  submitPwaAttendanceScan,
} from '@/services/payrollApi';
import { useAuthStore } from '@/stores/authStore';
import { useNotificationStore } from '@/stores/notificationStore';
import type { AttendanceModeCode, AttendanceScanEventRecord, PwaScannerContext } from '@/types/payroll';
import { evaluateClientGeofence, formatDistanceLabel, stopMediaStream } from '@/utils/geofence';

type ScannerStage = 'idle' | 'scanning_qr' | 'capturing_selfie' | 'submitting' | 'completed';

interface BeforeInstallPromptEvent extends Event {
  prompt: () => Promise<void>;
  userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}

const auth = useAuthStore();
const notify = useNotificationStore();

const loading = ref(false);
const context = ref<PwaScannerContext | null>(null);
const history = ref<AttendanceScanEventRecord[]>([]);
const nowWib = ref('');

const attendanceMode = ref<AttendanceModeCode>('office');
const dutyReason = ref('');
const dutyReasonTouched = ref(false);
const dutyReasonError = ref<string | null>(null);
const dutyReasonInputRef = ref<HTMLTextAreaElement | null>(null);

const deviceTokenInput = ref(getStoredPwaDeviceToken());
const editingPairing = ref(false);

const gpsState = ref<{
  loading: boolean;
  latitude: number | null;
  longitude: number | null;
  accuracyMeters: number | null;
  error: string | null;
  updatedAt: string | null;
}>({
  loading: false,
  latitude: null,
  longitude: null,
  accuracyMeters: null,
  error: null,
  updatedAt: null,
});

const stage = ref<ScannerStage>('idle');
const cameraError = ref<string | null>(null);
const decodedQrPayload = ref<string | null>(null);
const selfiePreviewUrl = ref<string | null>(null);
const lastResult = ref<{
  success: boolean;
  message: string;
  scanAction?: string;
  attendanceMode?: AttendanceModeCode;
  externalDutyReason?: string | null;
  computedStatus?: string;
  lateMinutes?: number;
  distanceMeters?: string | null;
  localTimeWib?: string;
} | null>(null);

const videoRef = ref<HTMLVideoElement | null>(null);
const canvasRef = ref<HTMLCanvasElement | null>(null);
const installPrompt = ref<BeforeInstallPromptEvent | null>(null);

let activeStream: MediaStream | null = null;
let scanRafId: number | null = null;
let selfieAutoTimer: number | null = null;
let clockIntervalId: number | null = null;

function updateWibClock(): void {
  try {
    nowWib.value = new Intl.DateTimeFormat('id-ID', {
      timeZone: context.value?.timezone || 'Asia/Jakarta',
      weekday: 'long',
      day: '2-digit',
      month: 'short',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hour12: false,
    }).format(new Date());
  } catch {
    nowWib.value = new Date().toLocaleTimeString('id-ID');
  }
}

const geofenceAssessment = computed(() => {
  const loc = context.value?.location;
  if (!loc) {
    return {
      status: 'unavailable' as const,
      canScan: false,
      distanceMeters: null,
      message: 'Belum ada lokasi koordinat kantor aktif yang disahkan Checker.',
    };
  }
  return evaluateClientGeofence({
    userLat: gpsState.value.latitude,
    userLng: gpsState.value.longitude,
    accuracyMeters: gpsState.value.accuracyMeters,
    targetLat: loc.latitude,
    targetLng: loc.longitude,
    radiusMeters: loc.radius_meters,
    maxAccuracyMeters: loc.max_gps_accuracy_meters,
    requireStrictGeofence: loc.require_strict_geofence,
    locationName: loc.name,
    attendanceMode: attendanceMode.value,
  });
});

function validateDutyReason(): boolean {
  if (attendanceMode.value !== 'field_duty') {
    dutyReasonError.value = null;
    return true;
  }
  const clean = dutyReason.value.trim();
  if (clean.length < 5) {
    dutyReasonError.value = 'Alasan dinas luar wajib diisi minimal 5 karakter.';
    return false;
  }
  if (clean.length > 500) {
    dutyReasonError.value = 'Alasan dinas luar maksimal 500 karakter.';
    return false;
  }
  dutyReasonError.value = null;
  return true;
}

function validateDutyReasonOnBlur(): void {
  if (!dutyReasonTouched.value && dutyReason.value.trim() === '') return;
  dutyReasonTouched.value = true;
  validateDutyReason();
}

function clearDutyReasonError(e?: Event): void {
  dutyReasonTouched.value = true;
  if (dutyReasonError.value && dutyReason.value.trim().length >= 5) {
    dutyReasonError.value = null;
  }
  const el = (e?.target as HTMLTextAreaElement | null) ?? dutyReasonInputRef.value;
  if (el) {
    el.style.height = 'auto';
    el.style.height = `${Math.max(72, el.scrollHeight)}px`;
  }
}

const canStartScan = computed(() => {
  return (
    stage.value === 'idle' &&
    Boolean(context.value?.device_paired) &&
    geofenceAssessment.value.canScan &&
    context.value?.attendance_period?.status === 'open'
  );
});

let loadSeq = 0;

async function loadAll(): Promise<void> {
  const mySeq = ++loadSeq;
  loading.value = true;
  try {
    const [ctx, hist] = await Promise.all([
      fetchPwaScannerContext(),
      auth.isAuthenticated ? fetchPwaMyHistory().catch(() => []) : Promise.resolve([]),
    ]);
    if (mySeq !== loadSeq) return;
    context.value = ctx;
    history.value = hist;
    updateWibClock();
  } catch (err) {
    if (mySeq !== loadSeq) return;
    const info = extractApiError(err);
    notify.push(`Gagal memuat konteks PWA: ${info.message}`, 'bad');
  } finally {
    if (mySeq === loadSeq) {
      loading.value = false;
    }
  }
}

function savePairingToken(): void {
  const clean = deviceTokenInput.value.trim();
  if (!clean) {
    notify.push('Masukkan token pairing perangkat dari Sekretaris/Ketua.', 'bad');
    return;
  }
  setStoredPwaDeviceToken(clean);
  editingPairing.value = false;
  void loadAll();
}

function clearPairingToken(): void {
  setStoredPwaDeviceToken('');
  deviceTokenInput.value = '';
  editingPairing.value = true;
  void loadAll();
}

function refreshGps(): Promise<void> {
  return new Promise((resolve) => {
    if (typeof navigator === 'undefined' || !navigator.geolocation) {
      gpsState.value.error = 'Perangkat/browser ini tidak mendukung layanan GPS (Geolocation).';
      resolve();
      return;
    }
    gpsState.value.loading = true;
    gpsState.value.error = null;
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        gpsState.value = {
          loading: false,
          latitude: pos.coords.latitude,
          longitude: pos.coords.longitude,
          accuracyMeters: pos.coords.accuracy,
          error: null,
          updatedAt: new Date().toLocaleTimeString('id-ID'),
        };
        resolve();
      },
      (err) => {
        gpsState.value.loading = false;
        gpsState.value.error =
          err.code === 1
            ? 'Izin lokasi GPS ditolak. Izinkan akses lokasi di browser HP Anda.'
            : 'Gagal membaca sinyal GPS. Pastikan GPS HP aktif lalu coba lagi.';
        resolve();
      },
      { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
    );
  });
}

function teardownCamera(): void {
  if (scanRafId !== null) {
    cancelAnimationFrame(scanRafId);
    scanRafId = null;
  }
  if (selfieAutoTimer !== null) {
    window.clearTimeout(selfieAutoTimer);
    selfieAutoTimer = null;
  }
  stopMediaStream(activeStream);
  activeStream = null;
  if (videoRef.value) {
    videoRef.value.srcObject = null;
  }
}

function cancelScan(): void {
  teardownCamera();
  decodedQrPayload.value = null;
  stage.value = 'idle';
  cameraError.value = null;
}

async function attachStreamToVideo(stream: MediaStream): Promise<void> {
  activeStream = stream;
  const video = videoRef.value;
  if (!video) return;
  video.srcObject = stream;
  try {
    await video.play();
  } catch {
    /* Mobile Safari autoplay may settle slightly after metadata loaded */
  }
}

async function startQrScan(): Promise<void> {
  cameraError.value = null;
  lastResult.value = null;
  decodedQrPayload.value = null;
  if (selfiePreviewUrl.value) {
    URL.revokeObjectURL(selfiePreviewUrl.value);
    selfiePreviewUrl.value = null;
  }

  if (!validateDutyReason()) {
    dutyReasonInputRef.value?.focus();
    return;
  }

  await refreshGps();
  if (!geofenceAssessment.value.canScan) {
    cameraError.value = geofenceAssessment.value.message;
    return;
  }

  if (typeof navigator === 'undefined' || !navigator.mediaDevices?.getUserMedia) {
    cameraError.value = 'Kamera browser tidak tersedia (pastikan situs diakses via HTTPS atau localhost).';
    return;
  }

  stage.value = 'scanning_qr';
  try {
    const rearStream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: { ideal: 'environment' }, width: { ideal: 720 }, height: { ideal: 720 } },
      audio: false,
    });
    await attachStreamToVideo(rearStream);
    pumpQrScannerFrame();
  } catch (err) {
    teardownCamera();
    stage.value = 'idle';
    cameraError.value = err instanceof Error ? `Gagal membuka kamera belakang: ${err.message}` : 'Izin kamera belakang ditolak.';
  }
}

function pumpQrScannerFrame(): void {
  if (stage.value !== 'scanning_qr') return;
  const video = videoRef.value;
  const canvas = canvasRef.value;
  if (video && canvas && video.readyState >= 2 && video.videoWidth > 0 && video.videoHeight > 0) {
    canvas.width = video.videoWidth;
    canvas.height = video.videoHeight;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    if (ctx) {
      ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
      const imageData = ctx.getImageData(0, 0, canvas.width, canvas.height);
      const decoded = jsQR(imageData.data, imageData.width, imageData.height, { inversionAttempts: 'attemptBoth' });
      if (decoded?.data) {
        decodedQrPayload.value = decoded.data.trim();
        void transitionToSelfieCapture();
        return;
      }
    }
  }
  scanRafId = requestAnimationFrame(pumpQrScannerFrame);
}

async function transitionToSelfieCapture(): Promise<void> {
  // Explicitly release rear camera stream BEFORE requesting front camera (prevents Android/iOS camera lock)
  teardownCamera();

  const requireSelfie = context.value?.device?.require_selfie ?? true;
  if (!requireSelfie) {
    await executeScanSubmit(null);
    return;
  }

  stage.value = 'capturing_selfie';
  try {
    await new Promise((resolve) => window.setTimeout(resolve, 250));
    const frontStream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: { ideal: 'user' }, width: { ideal: 640 }, height: { ideal: 640 } },
      audio: false,
    });
    await attachStreamToVideo(frontStream);

    selfieAutoTimer = window.setTimeout(() => {
      void captureSelfieAndSubmit();
    }, 650);
  } catch (err) {
    cameraError.value =
      err instanceof Error
        ? `Gagal membuka kamera depan otomatis (${err.message}). Ketuk tombol "Ambil Foto & Kirim" untuk mencoba ulang.`
        : 'Kamera depan gagal dibuka otomatis.';
  }
}

async function captureSelfieAndSubmit(): Promise<void> {
  if (stage.value !== 'capturing_selfie') return;
  if (selfieAutoTimer !== null) {
    window.clearTimeout(selfieAutoTimer);
    selfieAutoTimer = null;
  }

  let video = videoRef.value;
  if (!activeStream && navigator.mediaDevices?.getUserMedia) {
    try {
      const retryStream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: { ideal: 'user' }, width: { ideal: 640 }, height: { ideal: 640 } },
        audio: false,
      });
      await attachStreamToVideo(retryStream);
      video = videoRef.value;
    } catch (err) {
      cameraError.value = err instanceof Error ? err.message : 'Kamera depan tidak dapat diakses.';
      return;
    }
  }

  const canvas = canvasRef.value;
  if (!video || !canvas || video.videoWidth === 0 || video.videoHeight === 0) {
    cameraError.value = 'Frame kamera selfie belum siap. Ketuk tombol "Ambil Foto & Kirim" lagi.';
    return;
  }

  canvas.width = video.videoWidth;
  canvas.height = video.videoHeight;
  const ctx = canvas.getContext('2d');
  if (!ctx) return;
  ctx.drawImage(video, 0, 0, canvas.width, canvas.height);

  const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.85));
  teardownCamera();

  if (!blob) {
    stage.value = 'idle';
    cameraError.value = 'Gagal mengompresi foto kamera depan.';
    return;
  }

  selfiePreviewUrl.value = URL.createObjectURL(blob);
  await executeScanSubmit(blob);
}

async function executeScanSubmit(selfieBlob: Blob | null): Promise<void> {
  if (!decodedQrPayload.value) {
    stage.value = 'idle';
    return;
  }

  stage.value = 'submitting';
  try {
    const challenge = await requestPwaScanChallenge();
    const form = new FormData();
    form.append('challenge_nonce', challenge.challenge_nonce);
    form.append('qr_payload', decodedQrPayload.value);
    form.append('attendance_mode', attendanceMode.value);
    if (attendanceMode.value === 'field_duty') {
      form.append('external_duty_reason', dutyReason.value.trim());
    }
    if (gpsState.value.latitude !== null) form.append('latitude', String(gpsState.value.latitude));
    if (gpsState.value.longitude !== null) form.append('longitude', String(gpsState.value.longitude));
    if (gpsState.value.accuracyMeters !== null) {
      form.append('gps_accuracy_meters', String(gpsState.value.accuracyMeters));
    }
    form.append('idempotency_key', `PWA-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`);
    if (selfieBlob) {
      form.append('snapshot', selfieBlob, 'selfie.jpg');
    }

    const res = await submitPwaAttendanceScan(form);
    lastResult.value = {
      success: true,
      message: res.message,
      scanAction: res.data.scan_action,
      attendanceMode: res.data.attendance_mode,
      externalDutyReason: res.data.external_duty_reason,
      computedStatus: res.data.computed_status,
      lateMinutes: res.data.computed_late_minutes,
      distanceMeters: res.data.distance_meters,
      localTimeWib: res.data.local_time_wib,
    };
    stage.value = 'completed';
    notify.push(res.message, 'good');
    await loadAll();
  } catch (err) {
    const info = extractApiError(err);
    lastResult.value = {
      success: false,
      message: info.message,
    };
    stage.value = 'completed';
    notify.push(`Scan absensi ditolak: ${info.message}`, 'bad');
    await loadAll();
  }
}

async function installPwaApp(): Promise<void> {
  if (!installPrompt.value) return;
  await installPrompt.value.prompt();
  await installPrompt.value.userChoice;
  installPrompt.value = null;
}

function handleBeforeInstall(e: Event): void {
  e.preventDefault();
  installPrompt.value = e as BeforeInstallPromptEvent;
}

function formatWibDateTime(iso: string | null): string {
  if (!iso) return '-';
  try {
    return new Intl.DateTimeFormat('id-ID', {
      timeZone: 'Asia/Jakarta',
      day: '2-digit',
      month: 'short',
      hour: '2-digit',
      minute: '2-digit',
      hour12: false,
    }).format(new Date(iso));
  } catch {
    return iso;
  }
}

onMounted(() => {
  updateWibClock();
  clockIntervalId = window.setInterval(updateWibClock, 1000);
  window.addEventListener('beforeinstallprompt', handleBeforeInstall);
  void loadAll();
  void refreshGps();
});

onBeforeUnmount(() => {
  teardownCamera();
  if (clockIntervalId !== null) window.clearInterval(clockIntervalId);
  if (selfiePreviewUrl.value) URL.revokeObjectURL(selfiePreviewUrl.value);
  window.removeEventListener('beforeinstallprompt', handleBeforeInstall);
});
</script>

<template>
  <section class="mx-auto max-w-2xl space-y-4 pb-8">
    <!-- Top Header & Live WIB Clock -->
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-bold tracking-tight text-[var(--ink)]">
          Scan Absensi QR (PWA)
        </h1>
        <p class="mt-1 flex items-center gap-1.5 text-sm text-[var(--muted)] tabular-nums">
          <Clock class="h-4 w-4 shrink-0" aria-hidden="true" />
          <span>{{ nowWib }} WIB</span>
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <AppButton v-if="installPrompt" size="sm" variant="secondary" @click="installPwaApp">
          <Download class="h-4 w-4" aria-hidden="true" />
          <span>Pasang ke HP</span>
        </AppButton>
        <AppButton size="sm" variant="ghost" :loading="loading" @click="loadAll">
          <RefreshCw class="h-4 w-4" aria-hidden="true" />
          <span>Muat Ulang</span>
        </AppButton>
      </div>
    </div>

    <!-- Step 1: Device Pairing Card -->
    <AppCard v-if="!context?.device_paired || editingPairing">
      <h2 class="mb-3 text-base font-semibold text-[var(--ink)]">Tautkan Perangkat HP (Pairing Publik Tanpa Login)</h2>
      <form class="space-y-3" @submit.prevent="savePairingToken">
        <p class="text-xs text-[var(--muted)] leading-relaxed">
          Masukkan <strong>Token Perangkat</strong> (<code>MDEV-...</code>) satu kali yang diterbitkan oleh Sekretaris atau Ketua. Setelah tertaut, absensi dibuka langsung tanpa login dan tanpa PIN.
        </p>
        <div>
          <label for="pwa-device-token" class="mb-1.5 block text-xs font-semibold text-[var(--ink)]">
            Token Perangkat PWA <span aria-hidden="true" class="text-rose-500">*</span>
          </label>
          <input
            id="pwa-device-token"
            v-model="deviceTokenInput"
            type="text"
            name="device_token"
            required
            autocomplete="off"
            autocorrect="off"
            autocapitalize="none"
            spellcheck="false"
            placeholder="MDEV-..."
            class="min-h-[48px] w-full rounded-xl border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-base font-mono text-[var(--ink)]"
          />
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <AppButton type="submit" variant="primary" class="min-h-[48px]">
            <KeyRound class="h-4 w-4" aria-hidden="true" />
            <span>Simpan &amp; Verifikasi Perangkat</span>
          </AppButton>
          <AppButton v-if="context?.device_paired" type="button" variant="ghost" @click="editingPairing = false">
            Batal
          </AppButton>
        </div>
      </form>
    </AppCard>

    <AppCard v-else>
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-2.5">
          <ShieldCheck class="h-5 w-5 text-emerald-500 shrink-0" aria-hidden="true" />
          <div>
            <p class="text-sm font-semibold text-[var(--ink)]">
              {{ context.device?.device_name }} ({{ context.device?.device_code }})
            </p>
            <p class="text-xs text-[var(--muted)]">
              {{ context.staff?.full_name ? `${context.staff.full_name} • ` : '' }}{{ context.shift ? `Shift ${context.shift.work_start_time}–${context.shift.work_end_time} WIB` : 'Shift Default WIB' }}
            </p>
          </div>
        </div>
        <AppButton size="sm" variant="ghost" @click="editingPairing = true">
          Ganti Token
        </AppButton>
      </div>
    </AppCard>

    <!-- Step 1B: 2-Option Attendance Mode Selector (Di Kantor vs Dinas Luar + Alasan) -->
    <AppCard>
      <fieldset class="space-y-3">
        <legend class="text-base font-semibold text-[var(--ink)]">Pilih Jenis Kehadiran</legend>
        <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
          <label
            for="pwa-mode-office"
            class="flex min-h-[56px] cursor-pointer items-start gap-3 rounded-xl border p-3.5 transition-colors focus-within:ring-2 focus-within:ring-emerald-600"
            :class="attendanceMode === 'office'
              ? 'border-emerald-600 bg-emerald-600/10'
              : 'border-[var(--line)] bg-[var(--card-2)]'"
          >
            <input
              id="pwa-mode-office"
              v-model="attendanceMode"
              type="radio"
              name="attendance_mode"
              value="office"
              class="mt-1 h-4 w-4 accent-emerald-700"
              @change="dutyReasonError = null"
            />
            <div class="space-y-0.5">
              <span class="block text-sm font-semibold text-[var(--ink)]">Di Kantor</span>
              <span class="block text-xs text-[var(--muted)]">Wajib dalam radius koordinat kantor</span>
            </div>
          </label>

          <label
            for="pwa-mode-field-duty"
            class="flex min-h-[56px] cursor-pointer items-start gap-3 rounded-xl border p-3.5 transition-colors focus-within:ring-2 focus-within:ring-emerald-600"
            :class="attendanceMode === 'field_duty'
              ? 'border-emerald-600 bg-emerald-600/10'
              : 'border-[var(--line)] bg-[var(--card-2)]'"
          >
            <input
              id="pwa-mode-field-duty"
              v-model="attendanceMode"
              type="radio"
              name="attendance_mode"
              value="field_duty"
              class="mt-1 h-4 w-4 accent-emerald-700"
            />
            <div class="space-y-0.5">
              <span class="block text-sm font-semibold text-[var(--ink)]">Dinas Luar</span>
              <span class="block text-xs text-[var(--muted)]">Bebas radius kantor; GPS &amp; alasan wajib</span>
            </div>
          </label>
        </div>

        <div v-if="attendanceMode === 'field_duty'" class="space-y-1.5 pt-1">
          <label for="pwa-duty-reason" class="block text-xs font-semibold text-[var(--ink)]">
            Alasan Dinas Luar <span aria-hidden="true" class="text-rose-500">*</span>
          </label>
          <p id="pwa-duty-reason-help" class="text-xs text-[var(--muted)]">
            Wajib diisi minimal 5 karakter (contoh: Rapat koordinasi di MTs Ma'arif NU 01).
          </p>
          <textarea
            id="pwa-duty-reason"
            ref="dutyReasonInputRef"
            v-model="dutyReason"
            name="external_duty_reason"
            rows="3"
            required
            minlength="5"
            maxlength="500"
            :aria-invalid="dutyReasonError ? 'true' : undefined"
            :aria-describedby="dutyReasonError ? 'pwa-duty-reason-help pwa-duty-reason-error' : 'pwa-duty-reason-help'"
            placeholder="Tuliskan tujuan atau kegiatan dinas luar Anda..."
            style="field-sizing: content"
            class="min-h-[72px] w-full rounded-xl border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-base text-[var(--ink)]"
            @blur="validateDutyReasonOnBlur"
            @input="clearDutyReasonError"
          />
          <p
            v-if="dutyReasonError"
            id="pwa-duty-reason-error"
            role="alert"
            class="text-xs font-medium text-rose-500"
          >
            {{ dutyReasonError }}
          </p>
        </div>
      </fieldset>
    </AppCard>

    <!-- Step 2: Live Geofence Status Card -->
    <AppCard>
      <h2 class="mb-3 text-base font-semibold text-[var(--ink)]">
        {{ attendanceMode === 'field_duty' ? 'Status Lokasi GPS (Dinas Luar)' : 'Status Lokasi GPS (Strict Geofencing)' }}
      </h2>
      <div class="space-y-3" aria-live="polite">
        <div
          class="flex items-start gap-3 rounded-xl border p-3.5"
          :class="geofenceAssessment.canScan
            ? 'border-emerald-500/40 bg-emerald-500/10'
            : 'border-amber-500/40 bg-amber-500/10'"
        >
          <CheckCircle2
            v-if="geofenceAssessment.canScan"
            class="mt-0.5 h-5 w-5 shrink-0 text-emerald-500"
            aria-hidden="true"
          />
          <AlertTriangle v-else class="mt-0.5 h-5 w-5 shrink-0 text-amber-500" aria-hidden="true" />
          <div class="min-w-0 flex-1 space-y-1">
            <p class="text-sm font-semibold text-[var(--ink)]">
              {{ geofenceAssessment.message }}
            </p>
            <p v-if="gpsState.error" class="text-xs text-rose-500 font-medium">
              {{ gpsState.error }}
            </p>
            <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-[var(--muted)] tabular-nums">
              <span>Lokasi Tujuan: <strong>{{ context?.location?.name ?? '-' }}</strong></span>
              <span>Jarak: <strong>{{ formatDistanceLabel(geofenceAssessment.distanceMeters) }}</strong></span>
              <span>Akurasi GPS: <strong>{{ gpsState.accuracyMeters !== null ? `${Math.round(gpsState.accuracyMeters)} m` : '-' }}</strong></span>
            </div>
          </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="flex items-center gap-2 text-xs text-[var(--muted)]">
            <MapPin class="h-4 w-4 shrink-0" aria-hidden="true" />
            <span v-if="context?.attendance_period">
              Periode Aktif: <strong>{{ context.attendance_period.name }}</strong>
              <StatusPill class="ml-1" :status="context.attendance_period.status" />
            </span>
            <span v-else class="text-rose-500 font-medium">
              Periode absensi bulan ini belum dibuka di /payroll.
            </span>
          </div>
          <AppButton
            size="sm"
            variant="secondary"
            class="min-h-[44px]"
            :loading="gpsState.loading"
            @click="refreshGps"
          >
            <Navigation class="h-4 w-4" aria-hidden="true" />
            <span>Segarkan GPS</span>
          </AppButton>
        </div>
      </div>
    </AppCard>

    <!-- Step 3: QR Camera Scanner & Auto-Selfie Capture -->
    <AppCard>
      <h2 class="mb-3 text-base font-semibold text-[var(--ink)]">Pemindai QR Kartu ID + Auto-Foto Selfie</h2>
      <div class="space-y-4">
        <!-- Live camera stage -->
        <div v-if="stage === 'scanning_qr' || stage === 'capturing_selfie'" class="space-y-3">
          <div class="relative overflow-hidden rounded-2xl border border-[var(--line)] bg-black">
            <video
              ref="videoRef"
              playsinline
              muted
              autoplay
              class="aspect-square w-full object-cover"
              :aria-label="stage === 'scanning_qr' ? 'Kamera pemindai QR Kartu ID' : 'Kamera depan foto selfie'"
            />
            <div class="pointer-events-none absolute inset-x-0 bottom-0 bg-black/70 px-3 py-2 text-center text-xs font-medium text-white">
              <span v-if="stage === 'scanning_qr'">Arahkan kamera belakang ke QR Code Kartu ID Anda...</span>
              <span v-else>QR Terbaca! Mengambil foto selfie kamera depan secara otomatis...</span>
            </div>
          </div>
          <div class="flex flex-wrap gap-2">
            <AppButton
              v-if="stage === 'capturing_selfie'"
              variant="primary"
              class="min-h-[48px] flex-1"
              @click="captureSelfieAndSubmit"
            >
              <Camera class="h-4 w-4" aria-hidden="true" />
              <span>Ambil Foto &amp; Kirim Sekarang</span>
            </AppButton>
            <AppButton variant="ghost" class="min-h-[48px]" @click="cancelScan">
              Batal
            </AppButton>
          </div>
        </div>

        <!-- Submitting / Loading -->
        <div v-else-if="stage === 'submitting'" class="py-8 text-center space-y-2" role="status" aria-live="polite">
          <p class="text-sm font-semibold text-[var(--ink)]">Memverifikasi lokasi, QR, &amp; foto selfie ke server...</p>
          <p class="text-xs text-[var(--muted)]">Mohon tunggu sebentar.</p>
        </div>

        <!-- Scan Outcome Card -->
        <div v-else-if="stage === 'completed' && lastResult" class="space-y-3" aria-live="polite">
          <div
            class="flex items-start gap-3 rounded-xl border p-4"
            :class="lastResult.success ? 'border-emerald-500/40 bg-emerald-500/10' : 'border-rose-500/40 bg-rose-500/10'"
          >
            <CheckCircle2 v-if="lastResult.success" class="h-6 w-6 shrink-0 text-emerald-500" aria-hidden="true" />
            <XCircle v-else class="h-6 w-6 shrink-0 text-rose-500" aria-hidden="true" />
            <div class="space-y-1">
              <p class="text-sm font-bold text-[var(--ink)]">{{ lastResult.message }}</p>
              <p v-if="lastResult.success" class="text-xs text-[var(--muted)] tabular-nums">
                Status: <strong>{{ lastResult.computedStatus }}</strong>
                <span v-if="lastResult.lateMinutes"> (Telat {{ lastResult.lateMinutes }} menit)</span>
                <span v-if="lastResult.attendanceMode === 'field_duty'"> &bull; Mode: <strong>Dinas Luar</strong></span>
                &bull; Jarak: <strong>{{ lastResult.distanceMeters }} m</strong>
                <span v-if="lastResult.localTimeWib"> &bull; {{ lastResult.localTimeWib }} WIB</span>
              </p>
              <p v-if="lastResult.success && lastResult.externalDutyReason" class="text-xs text-[var(--ink)]">
                Alasan: {{ lastResult.externalDutyReason }}
              </p>
            </div>
          </div>
          <img
            v-if="selfiePreviewUrl"
            :src="selfiePreviewUrl"
            alt="Foto verifikasi selfie absensi terbaru"
            class="h-28 w-28 rounded-xl border border-[var(--line)] object-cover"
          />
          <AppButton variant="primary" class="min-h-[48px] w-full" @click="stage = 'idle'">
            <QrCode class="h-4 w-4" aria-hidden="true" />
            <span>Kembali ke Scanner</span>
          </AppButton>
        </div>

        <!-- Idle Start CTA -->
        <div v-else class="space-y-3">
          <div v-if="context?.today_record" class="rounded-xl border border-[var(--line)] bg-[var(--card-2)] p-3 text-xs space-y-1 tabular-nums">
            <p class="font-semibold text-[var(--ink)]">Status Absensi Hari Ini ({{ context.local_date }}):</p>
            <p class="text-[var(--muted)]">
              Status: <strong>{{ context.today_record.status }}</strong>
              &bull; Masuk: <strong>{{ formatWibDateTime(context.today_record.check_in_at) }} WIB</strong>
              &bull; Pulang: <strong>{{ formatWibDateTime(context.today_record.check_out_at) }}</strong>
            </p>
          </div>

          <p v-if="cameraError" class="rounded-lg border border-rose-500/40 bg-rose-500/10 px-3 py-2 text-xs text-rose-500">
            {{ cameraError }}
          </p>

          <AppButton
            variant="primary"
            class="min-h-[52px] w-full text-base"
            :disabled="!canStartScan"
            @click="startQrScan"
          >
            <QrCode class="h-5 w-5" aria-hidden="true" />
            <span>
              {{ context?.today_record?.check_in_at && !context?.today_record?.check_out_at
                ? 'Mulai Scan QR Check-Out (Pulang)'
                : 'Mulai Scan QR Check-In (Masuk)' }}
            </span>
          </AppButton>

          <p class="text-xs text-[var(--muted)] leading-relaxed">
            Saat QR Kartu ID terbaca oleh kamera belakang, aplikasi otomatis mengambil 1 foto kamera depan secara langsung sebagai verifikasi MFA. Jam lembur tetap diinput terpisah oleh admin di modul <code>/payroll</code>.
          </p>
        </div>

        <canvas ref="canvasRef" class="hidden" aria-hidden="true" />
      </div>
    </AppCard>

    <!-- Step 4: Scan History (Authenticated only; Privacy mode in public access) -->
    <AppCard v-if="auth.isAuthenticated">
      <h2 class="mb-3 text-base font-semibold text-[var(--ink)]">Riwayat Scan Pribadi Terbaru</h2>
      <div v-if="history.length === 0" class="py-4 text-center text-xs text-[var(--muted)]">
        Belum ada riwayat scan QR untuk akun ini.
      </div>
      <ul v-else class="divide-y divide-[var(--line)]">
        <li v-for="item in history" :key="item.id" class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-xs">
          <div class="space-y-0.5">
            <p class="font-semibold text-[var(--ink)] tabular-nums">
              {{ formatWibDateTime(item.scanned_at) }} WIB — {{ item.scan_action }}
              <span v-if="item.computed_status"> ({{ item.computed_status }})</span>
              <span v-if="item.attendance_mode === 'field_duty'" class="ml-1 font-medium text-amber-600">[Dinas Luar]</span>
            </p>
            <p class="text-[var(--muted)]">
              {{ item.location?.name ?? 'Tanpa Lokasi' }}
              <span v-if="item.distance_meters"> &bull; {{ item.distance_meters }} m</span>
              <span v-if="item.external_duty_reason"> &bull; Alasan: {{ item.external_duty_reason }}</span>
              <span v-if="item.rejection_reason" class="text-rose-500 font-medium"> &bull; {{ item.rejection_reason }}</span>
            </p>
          </div>
          <StatusPill :status="item.verification_status" />
        </li>
      </ul>
      <div v-if="context?.device_paired" class="mt-3 pt-2 border-t border-[var(--line)] flex justify-end">
        <AppButton size="sm" variant="ghost" @click="clearPairingToken">
          Lepas Pairing HP Ini
        </AppButton>
      </div>
    </AppCard>
    <AppCard v-else>
      <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--muted)]">
        <p>Mode publik privasi aktif: riwayat pegawai lain disembunyikan untuk menjaga keamanan data.</p>
        <AppButton v-if="context?.device_paired" size="sm" variant="ghost" @click="clearPairingToken">
          Lepas Pairing HP Ini
        </AppButton>
      </div>
    </AppCard>
  </section>
</template>
