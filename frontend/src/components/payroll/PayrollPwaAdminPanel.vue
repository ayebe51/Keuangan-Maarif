<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import {
  CheckCircle2,
  Clock,
  Copy,
  Download,
  Eye,
  KeyRound,
  LocateFixed,
  MapPin,
  Plus,
  QrCode,
  RefreshCw,
  ShieldAlert,
  Smartphone,
} from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import AppCard from '@/components/ui/AppCard.vue';
import AppModal from '@/components/ui/AppModal.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { usePermission } from '@/composables/usePermission';
import { extractApiError } from '@/services/api';
import {
  approveAttendanceDevice,
  approveAttendanceLocation,
  deactivateAttendanceLocation,
  downloadStaffBadgePdf,
  fetchAttendanceDevices,
  fetchAttendanceLocations,
  fetchAttendanceScanEvents,
  fetchAttendanceShifts,
  fetchPayrollStaff,
  fetchScanEventSnapshotBlobUrl,
  fetchStaffBadges,
  issueStaffBadge,
  registerAttendanceDevice,
  revokeAttendanceDevice,
  revokeStaffBadge,
  saveAttendanceLocation,
  saveAttendanceShift,
  submitAttendanceLocation,
} from '@/services/payrollApi';
import { useNotificationStore } from '@/stores/notificationStore';
import type {
  AttendanceDeviceRecord,
  AttendanceLocationRecord,
  AttendanceScanEventRecord,
  AttendanceShiftRecord,
  StaffBadgeRecord,
  StaffProfileRecord,
} from '@/types/payroll';

const { hasPermission, canApproveRecord } = usePermission();
const notify = useNotificationStore();

const loading = ref(false);
const saving = ref(false);
const capturingCoords = ref(false);
const capturedAccuracyNote = ref<string | null>(null);

const locations = ref<AttendanceLocationRecord[]>([]);
const shifts = ref<AttendanceShiftRecord[]>([]);
const badges = ref<StaffBadgeRecord[]>([]);
const devices = ref<AttendanceDeviceRecord[]>([]);
const scanEvents = ref<AttendanceScanEventRecord[]>([]);
const staffList = ref<StaffProfileRecord[]>([]);

const canManageDevices = computed(() => hasPermission('payroll.manage_devices'));
const canApprove = computed(() => hasPermission('payroll.approve'));
const canExport = computed(() => hasPermission('payroll.export') || hasPermission('payroll.view'));

// Modals state
const locationModalOpen = ref(false);
const locationForm = reactive({
  id: undefined as number | undefined,
  code: '',
  name: '',
  address: '',
  latitude: '-7.7279890',
  longitude: '109.0059130',
  radius_meters: 100,
  max_gps_accuracy_meters: 150,
  require_strict_geofence: true,
  is_default: true,
  submit: true,
});

const shiftModalOpen = ref(false);
const shiftForm = reactive({
  id: undefined as number | undefined,
  code: 'SHIFT-REGULER',
  name: "Jam Kerja Reguler LP Ma'arif",
  timezone: 'Asia/Jakarta',
  work_start_time: '07:30',
  work_end_time: '16:00',
  late_grace_minutes: 10,
  scan_cooldown_minutes: 5,
  min_checkout_minutes_after_checkin: 30,
  is_default: true,
  is_active: true,
});

const badgeModalOpen = ref(false);
const badgeForm = reactive({
  staff_profile_id: '' as string | number,
  expires_at: '',
});

const deviceModalOpen = ref(false);
const deviceForm = reactive({
  device_code: '',
  device_name: '',
  device_type: 'personal_pwa' as 'personal_pwa' | 'office_kiosk',
  bound_staff_profile_id: '' as string | number,
  attendance_location_id: '' as string | number,
  require_selfie: true,
});

const issuedTokenModalOpen = ref(false);
const issuedPlainToken = ref('');
const issuedDeviceName = ref('');

const snapshotModalOpen = ref(false);
const snapshotBlobUrl = ref<string | null>(null);
const snapshotCaption = ref('');

const locationColumns: TableColumn[] = [
  { key: 'code', label: 'Kode', mono: true },
  { key: 'name', label: 'Nama Lokasi' },
  { key: 'coordinates', label: 'Koordinat (Lat, Lng)', mono: true },
  { key: 'radius_meters', label: 'Radius (m)', align: 'right', mono: true },
  { key: 'max_gps_accuracy_meters', label: 'Maks Akurasi (m)', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi' },
];

const badgeColumns: TableColumn[] = [
  { key: 'badge_uid', label: 'UID Kartu QR', mono: true },
  { key: 'staff_name', label: 'Nama Staff' },
  { key: 'badge_version', label: 'Versi', align: 'right', mono: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi' },
];

const deviceColumns: TableColumn[] = [
  { key: 'device_code', label: 'Kode HP / Kiosk', mono: true },
  { key: 'device_name', label: 'Nama Perangkat' },
  { key: 'owner_name', label: 'Pemilik / Lokasi' },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: 'Aksi' },
];

const eventColumns: TableColumn[] = [
  { key: 'scanned_at', label: 'Waktu (WIB)', mono: true },
  { key: 'staff_name', label: 'Nama Staff' },
  { key: 'scan_action', label: 'Aksi' },
  { key: 'distance_meters', label: 'Jarak (m)', align: 'right', mono: true },
  { key: 'verification_status', label: 'Verifikasi' },
  { key: 'actions', label: 'Bukti Foto' },
];

const sliceSeq = { locations: 0, shifts: 0, badges: 0, devices: 0, events: 0, staff: 0 };

async function loadSlice<T>(key: keyof typeof sliceSeq, fetcher: () => Promise<T>, assign: (val: T) => void): Promise<void> {
  const token = ++sliceSeq[key];
  const val = await fetcher();
  if (token === sliceSeq[key]) {
    assign(val);
  }
}

function refreshLocations(): Promise<void> {
  return loadSlice('locations', fetchAttendanceLocations, (rows) => {
    locations.value = rows;
  });
}

function refreshShifts(): Promise<void> {
  return loadSlice('shifts', fetchAttendanceShifts, (rows) => {
    shifts.value = rows;
  });
}

function refreshBadges(): Promise<void> {
  return loadSlice('badges', fetchStaffBadges, (rows) => {
    badges.value = rows;
  });
}

function refreshDevices(): Promise<void> {
  return loadSlice('devices', fetchAttendanceDevices, (rows) => {
    devices.value = rows;
  });
}

function refreshEvents(): Promise<void> {
  return loadSlice('events', fetchAttendanceScanEvents, (rows) => {
    scanEvents.value = rows;
  });
}

function refreshStaff(): Promise<void> {
  return loadSlice('staff', () => fetchPayrollStaff({ is_active: 'true' }), (rows) => {
    staffList.value = rows;
  });
}

async function loadAll(): Promise<void> {
  loading.value = true;
  try {
    await Promise.all([
      refreshLocations(),
      refreshShifts(),
      refreshBadges(),
      refreshDevices(),
      refreshEvents(),
      refreshStaff(),
    ]);
  } catch (err) {
    notify.push(`Gagal memuat panel PWA absensi: ${extractApiError(err).message}`, 'bad');
  } finally {
    loading.value = false;
  }
}

function openCreateLocation(): void {
  locationForm.id = undefined;
  locationForm.code = '';
  locationForm.name = '';
  locationForm.address = '';
  locationForm.latitude = '-7.7279890';
  locationForm.longitude = '109.0059130';
  locationForm.radius_meters = 100;
  locationForm.max_gps_accuracy_meters = 150;
  locationForm.require_strict_geofence = true;
  locationForm.is_default = locations.value.length === 0;
  locationForm.submit = true;
  capturedAccuracyNote.value = null;
  locationModalOpen.value = true;
}

function openEditLocation(loc: AttendanceLocationRecord): void {
  locationForm.id = loc.id;
  locationForm.code = loc.code;
  locationForm.name = loc.name;
  locationForm.address = loc.address ?? '';
  locationForm.latitude = String(loc.latitude);
  locationForm.longitude = String(loc.longitude);
  locationForm.radius_meters = loc.radius_meters;
  locationForm.max_gps_accuracy_meters = loc.max_gps_accuracy_meters;
  locationForm.require_strict_geofence = loc.require_strict_geofence;
  locationForm.is_default = loc.is_default;
  locationForm.submit = true;
  capturedAccuracyNote.value = null;
  locationModalOpen.value = true;
}

function captureCurrentCoordinates(): void {
  if (typeof navigator === 'undefined' || !navigator.geolocation) {
    notify.push('Browser ini tidak mendukung pengambilan koordinat GPS otomatis.', 'bad');
    return;
  }
  capturingCoords.value = true;
  navigator.geolocation.getCurrentPosition(
    (pos) => {
      capturingCoords.value = false;
      locationForm.latitude = pos.coords.latitude.toFixed(7);
      locationForm.longitude = pos.coords.longitude.toFixed(7);
      capturedAccuracyNote.value = `Koordinat berhasil diambil (akurasi sekitar ${Math.round(pos.coords.accuracy)} meter).`;
      notify.push('Koordinat GPS Anda saat ini berhasil diisikan ke form lokasi.', 'good');
    },
    (err) => {
      capturingCoords.value = false;
      notify.push(
        err.code === 1
          ? 'Izin akses lokasi ditolak oleh browser.'
          : 'Gagal mendapatkan koordinat GPS saat ini.',
        'bad'
      );
    },
    { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
  );
}

async function handleSaveLocation(): Promise<void> {
  saving.value = true;
  try {
    const res = await saveAttendanceLocation({
      id: locationForm.id,
      code: locationForm.code,
      name: locationForm.name,
      address: locationForm.address || null,
      latitude: locationForm.latitude,
      longitude: locationForm.longitude,
      radius_meters: Number(locationForm.radius_meters),
      max_gps_accuracy_meters: Number(locationForm.max_gps_accuracy_meters),
      require_strict_geofence: locationForm.require_strict_geofence,
      is_default: locationForm.is_default,
      submit: locationForm.submit,
    });
    notify.push(res.message, 'good');
    locationModalOpen.value = false;
    await refreshLocations();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleSubmitLocation(id: number): Promise<void> {
  saving.value = true;
  try {
    const res = await submitAttendanceLocation(id);
    notify.push(res.message, 'good');
    await refreshLocations();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleApproveLocation(id: number): Promise<void> {
  saving.value = true;
  try {
    const res = await approveAttendanceLocation(id);
    notify.push(res.message, 'good');
    await refreshLocations();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleDeactivateLocation(id: number): Promise<void> {
  saving.value = true;
  try {
    const res = await deactivateAttendanceLocation(id);
    notify.push(res.message, 'warn');
    await refreshLocations();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

function openEditShift(shift?: AttendanceShiftRecord): void {
  if (shift) {
    shiftForm.id = shift.id;
    shiftForm.code = shift.code;
    shiftForm.name = shift.name;
    shiftForm.timezone = shift.timezone;
    shiftForm.work_start_time = shift.work_start_time;
    shiftForm.work_end_time = shift.work_end_time;
    shiftForm.late_grace_minutes = shift.late_grace_minutes;
    shiftForm.scan_cooldown_minutes = shift.scan_cooldown_minutes;
    shiftForm.min_checkout_minutes_after_checkin = shift.min_checkout_minutes_after_checkin;
    shiftForm.is_default = shift.is_default;
    shiftForm.is_active = shift.is_active;
  } else {
    shiftForm.id = undefined;
  }
  shiftModalOpen.value = true;
}

async function handleSaveShift(): Promise<void> {
  saving.value = true;
  try {
    const res = await saveAttendanceShift({ ...shiftForm });
    notify.push(res.message, 'good');
    shiftModalOpen.value = false;
    await refreshShifts();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleIssueBadge(): Promise<void> {
  if (!badgeForm.staff_profile_id) {
    notify.push('Pilih pegawai terlebih dahulu.', 'bad');
    return;
  }
  saving.value = true;
  try {
    const res = await issueStaffBadge({
      staff_profile_id: Number(badgeForm.staff_profile_id),
      expires_at: badgeForm.expires_at || null,
    });
    notify.push(res.message, 'good');
    badgeModalOpen.value = false;
    badgeForm.staff_profile_id = '';
    badgeForm.expires_at = '';
    await refreshBadges();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleRevokeBadge(badge: StaffBadgeRecord): Promise<void> {
  const reason = window.prompt(`Masukkan alasan pencabutan kartu QR ${badge.badge_uid}:`, 'Kartu rusak / hilang');
  if (!reason || !reason.trim()) return;
  saving.value = true;
  try {
    const res = await revokeStaffBadge(badge.id, reason.trim());
    notify.push(res.message, 'warn');
    await refreshBadges();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleDownloadBadgePdf(badge: StaffBadgeRecord): Promise<void> {
  try {
    await downloadStaffBadgePdf(badge.id, badge.badge_uid);
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  }
}

async function handleRegisterDevice(): Promise<void> {
  saving.value = true;
  try {
    const res = await registerAttendanceDevice({
      device_code: deviceForm.device_code,
      device_name: deviceForm.device_name,
      device_type: deviceForm.device_type,
      bound_staff_profile_id:
        deviceForm.device_type === 'personal_pwa' && deviceForm.bound_staff_profile_id
          ? Number(deviceForm.bound_staff_profile_id)
          : null,
      attendance_location_id: deviceForm.attendance_location_id ? Number(deviceForm.attendance_location_id) : null,
      require_selfie: deviceForm.require_selfie,
    });
    notify.push(res.message, 'good');
    deviceModalOpen.value = false;
    deviceForm.device_code = '';
    deviceForm.device_name = '';
    await refreshDevices();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleApproveDevice(dev: AttendanceDeviceRecord): Promise<void> {
  saving.value = true;
  try {
    const res = await approveAttendanceDevice(dev.id);
    issuedPlainToken.value = res.plain_token;
    issuedDeviceName.value = `${res.data.device_name} (${res.data.device_code})`;
    issuedTokenModalOpen.value = true;
    notify.push(res.message, 'good');
    await refreshDevices();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function handleRevokeDevice(dev: AttendanceDeviceRecord): Promise<void> {
  const reason = window.prompt(`Alasan mencabut token perangkat ${dev.device_code}:`, 'Ganti HP / perangkat hilang');
  if (!reason || !reason.trim()) return;
  saving.value = true;
  try {
    const res = await revokeAttendanceDevice(dev.id, reason.trim());
    notify.push(res.message, 'warn');
    await refreshDevices();
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  } finally {
    saving.value = false;
  }
}

async function copyIssuedToken(): Promise<void> {
  if (!issuedPlainToken.value || typeof navigator === 'undefined' || !navigator.clipboard) return;
  await navigator.clipboard.writeText(issuedPlainToken.value);
  notify.push('Token perangkat disalin ke clipboard.', 'good');
}

async function openSnapshotModal(evt: AttendanceScanEventRecord): Promise<void> {
  try {
    if (snapshotBlobUrl.value) {
      URL.revokeObjectURL(snapshotBlobUrl.value);
      snapshotBlobUrl.value = null;
    }
    snapshotBlobUrl.value = await fetchScanEventSnapshotBlobUrl(evt.id);
    snapshotCaption.value = `${evt.staff_profile?.full_name ?? 'Staff'} — ${formatWibDateTime(evt.scanned_at)} WIB`;
    snapshotModalOpen.value = true;
  } catch (err) {
    notify.push(extractApiError(err).message, 'bad');
  }
}

function closeSnapshotModal(): void {
  snapshotModalOpen.value = false;
  if (snapshotBlobUrl.value) {
    URL.revokeObjectURL(snapshotBlobUrl.value);
    snapshotBlobUrl.value = null;
  }
}

function asLocation(row: Record<string, unknown>): AttendanceLocationRecord {
  return row as unknown as AttendanceLocationRecord;
}

function asBadge(row: Record<string, unknown>): StaffBadgeRecord {
  return row as unknown as StaffBadgeRecord;
}

function asDevice(row: Record<string, unknown>): AttendanceDeviceRecord {
  return row as unknown as AttendanceDeviceRecord;
}

function asScanEvent(row: Record<string, unknown>): AttendanceScanEventRecord {
  return row as unknown as AttendanceScanEventRecord;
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
  void loadAll();
});

onBeforeUnmount(() => {
  if (snapshotBlobUrl.value) {
    URL.revokeObjectURL(snapshotBlobUrl.value);
  }
});
</script>

<template>
  <div class="space-y-5">
    <!-- 1. Geofenced Locations (DEC-002 + Coordinate Picker) -->
    <AppCard>
      <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold text-[var(--ink)]">
            1. Titik Lokasi Koordinat Absensi (Strict Geofencing &bull; DEC-002)
          </h2>
          <p class="mt-0.5 text-xs text-[var(--muted)]">
            Scan QR melalui PWA HP wajib berada di dalam radius titik koordinat lokasi berstatus <strong>Aktif</strong>. Setiap penambahan/perubahan koordinat harus disahkan oleh Checker (<code>approved_by ≠ created_by</code>).
          </p>
        </div>
        <div class="flex flex-wrap gap-2">
          <AppButton size="sm" variant="ghost" :loading="loading" @click="loadAll">
            <RefreshCw class="h-4 w-4" aria-hidden="true" />
            <span>Segarkan</span>
          </AppButton>
          <AppButton v-if="canManageDevices" size="sm" variant="primary" @click="openCreateLocation">
            <Plus class="h-4 w-4" aria-hidden="true" />
            <span>Tambah Titik Lokasi</span>
          </AppButton>
        </div>
      </div>

      <DataTable
        label="Daftar Titik Lokasi Koordinat Absensi"
        :columns="locationColumns"
        :rows="locations as unknown as Record<string, unknown>[]"
        empty-text="Belum ada titik lokasi absensi."
      >
        <template #cell-coordinates="{ row }">
          <span class="text-xs font-mono">{{ asLocation(row).latitude }}, {{ asLocation(row).longitude }}</span>
        </template>
        <template #cell-status="{ row }">
          <StatusPill :status="asLocation(row).status" />
        </template>
        <template #cell-actions="{ row }">
          <div class="flex flex-wrap gap-1.5">
            <AppButton
              v-if="canManageDevices && asLocation(row).status !== 'inactive'"
              size="sm"
              variant="secondary"
              @click="openEditLocation(asLocation(row))"
            >
              <MapPin class="h-3.5 w-3.5" aria-hidden="true" />
              <span>Ubah Koordinat</span>
            </AppButton>
            <AppButton
              v-if="canManageDevices && asLocation(row).status === 'draft'"
              size="sm"
              variant="secondary"
              @click="handleSubmitLocation(asLocation(row).id)"
            >
              Ajukan
            </AppButton>
            <AppButton
              v-if="canApprove && asLocation(row).status === 'pending_approval'"
              size="sm"
              variant="primary"
              :disabled="!canApproveRecord('payroll.approve', asLocation(row).created_by).allowed"
              :title="canApproveRecord('payroll.approve', asLocation(row).created_by).reason ?? ''"
              @click="handleApproveLocation(asLocation(row).id)"
            >
              <CheckCircle2 class="h-3.5 w-3.5" aria-hidden="true" />
              <span>Sahkan</span>
            </AppButton>
            <AppButton
              v-if="canManageDevices && asLocation(row).status === 'active'"
              size="sm"
              variant="ghost"
              @click="handleDeactivateLocation(asLocation(row).id)"
            >
              Nonaktifkan
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <!-- 2. Shifts WIB & 3. QR Badges -->
    <div class="grid gap-5 lg:grid-cols-2">
      <AppCard>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
          <h2 class="text-base font-semibold text-[var(--ink)]">2. Shift Jam Kerja WIB (Asia/Jakarta)</h2>
          <AppButton v-if="canManageDevices" size="sm" variant="secondary" @click="openEditShift(shifts[0])">
            <Clock class="h-4 w-4" aria-hidden="true" />
            <span>Atur Shift</span>
          </AppButton>
        </div>

        <div v-if="shifts.length === 0" class="py-4 text-xs text-[var(--muted)]">Belum ada shift kerja terdaftar.</div>
        <ul v-else class="divide-y divide-[var(--line)]">
          <li v-for="shf in shifts" :key="shf.id" class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-xs">
            <div>
              <p class="font-semibold text-[var(--ink)]">
                {{ shf.name }} ({{ shf.code }})
                <span v-if="shf.is_default" class="ml-1 rounded bg-emerald-500/15 px-1.5 py-0.5 text-xs font-bold text-emerald-500">DEFAULT</span>
              </p>
              <p class="text-[var(--muted)] tabular-nums">
                {{ shf.work_start_time }}–{{ shf.work_end_time }} {{ shf.timezone }} &bull; Toleransi telat {{ shf.late_grace_minutes }} mnt &bull; Cooldown {{ shf.scan_cooldown_minutes }} mnt
              </p>
            </div>
            <AppButton v-if="canManageDevices" size="sm" variant="ghost" @click="openEditShift(shf)">
              Ubah
            </AppButton>
          </li>
        </ul>
      </AppCard>

      <AppCard>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
          <h2 class="text-base font-semibold text-[var(--ink)]">3. Kartu ID QR Staff &amp; Cetak PDF Offline</h2>
          <AppButton v-if="canManageDevices" size="sm" variant="primary" @click="badgeModalOpen = true">
            <QrCode class="h-4 w-4" aria-hidden="true" />
            <span>Terbitkan Kartu QR</span>
          </AppButton>
        </div>

        <DataTable
          label="Daftar Kartu ID QR Pegawai"
          :columns="badgeColumns"
          :rows="badges as unknown as Record<string, unknown>[]"
          empty-text="Belum ada kartu ID QR yang diterbitkan."
        >
          <template #cell-staff_name="{ row }">
            <span>{{ asBadge(row).staff_profile?.full_name ?? '-' }}</span>
          </template>
          <template #cell-status="{ row }">
            <StatusPill :status="asBadge(row).status" />
          </template>
          <template #cell-actions="{ row }">
            <div class="flex flex-wrap gap-1.5">
              <AppButton
                v-if="canExport && asBadge(row).status === 'active'"
                size="sm"
                variant="secondary"
                @click="handleDownloadBadgePdf(asBadge(row))"
              >
                <Download class="h-3.5 w-3.5" aria-hidden="true" />
                <span>Kartu PDF</span>
              </AppButton>
              <AppButton
                v-if="canManageDevices && asBadge(row).status === 'active'"
                size="sm"
                variant="danger"
                @click="handleRevokeBadge(asBadge(row))"
              >
                Cabut
              </AppButton>
            </div>
          </template>
        </DataTable>
      </AppCard>
    </div>

    <!-- 4. Registered Devices (DEC-002) -->
    <AppCard>
      <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-base font-semibold text-[var(--ink)]">4. Perangkat HP PWA Staff &amp; Kiosk (DEC-002)</h2>
        <AppButton v-if="canManageDevices" size="sm" variant="primary" @click="deviceModalOpen = true">
          <Smartphone class="h-4 w-4" aria-hidden="true" />
          <span>Daftarkan Perangkat HP</span>
        </AppButton>
      </div>

      <DataTable
        label="Daftar Perangkat HP PWA dan Kiosk"
        :columns="deviceColumns"
        :rows="devices as unknown as Record<string, unknown>[]"
        empty-text="Belum ada perangkat PWA yang didaftarkan."
      >
        <template #cell-owner_name="{ row }">
          <span class="text-xs">
            {{ asDevice(row).bound_staff_profile?.full_name ?? 'Kiosk Bersama' }}
            &bull; {{ asDevice(row).location?.name ?? 'Lokasi Default Organisasi' }}
          </span>
        </template>
        <template #cell-status="{ row }">
          <StatusPill :status="asDevice(row).status" />
        </template>
        <template #cell-actions="{ row }">
          <div class="flex flex-wrap gap-1.5">
            <AppButton
              v-if="canApprove && asDevice(row).status === 'pending_approval'"
              size="sm"
              variant="primary"
              :disabled="!canApproveRecord('payroll.approve', asDevice(row).created_by).allowed"
              :title="canApproveRecord('payroll.approve', asDevice(row).created_by).reason ?? ''"
              @click="handleApproveDevice(asDevice(row))"
            >
              <KeyRound class="h-3.5 w-3.5" aria-hidden="true" />
              <span>Sahkan &amp; Terbitkan Token</span>
            </AppButton>
            <AppButton
              v-if="canManageDevices && asDevice(row).status === 'active'"
              size="sm"
              variant="danger"
              @click="handleRevokeDevice(asDevice(row))"
            >
              Cabut Token
            </AppButton>
          </div>
        </template>
      </DataTable>
    </AppCard>

    <!-- 5. Immutable Scan Audit Log & Selfie Snapshots -->
    <AppCard>
      <h2 class="mb-3 text-base font-semibold text-[var(--ink)]">5. Log Audit Scan QR, Jarak GPS &amp; Foto Selfie (Append-Only)</h2>
      <DataTable
        label="Log Audit Scan QR Absensi"
        :columns="eventColumns"
        :rows="scanEvents as unknown as Record<string, unknown>[]"
        empty-text="Belum ada riwayat scan QR absensi."
      >
        <template #cell-scanned_at="{ row }">
          <span class="text-xs font-mono">{{ formatWibDateTime(asScanEvent(row).scanned_at) }}</span>
        </template>
        <template #cell-staff_name="{ row }">
          <span class="text-xs">{{ asScanEvent(row).staff_profile?.full_name ?? '-' }}</span>
        </template>
        <template #cell-scan_action="{ row }">
          <div class="text-xs">
            <strong>{{ asScanEvent(row).scan_action }}</strong>
            <span v-if="asScanEvent(row).computed_status"> ({{ asScanEvent(row).computed_status }})</span>
            <span v-if="asScanEvent(row).attendance_mode === 'field_duty'" class="ml-1 font-medium text-amber-600">[Dinas Luar]</span>
            <p v-if="asScanEvent(row).external_duty_reason" class="text-[var(--ink)]">
              Alasan: {{ asScanEvent(row).external_duty_reason }}
            </p>
            <p v-if="asScanEvent(row).rejection_reason" class="text-rose-500">{{ asScanEvent(row).rejection_reason }}</p>
          </div>
        </template>
        <template #cell-distance_meters="{ row }">
          <span class="text-xs font-mono">{{ asScanEvent(row).distance_meters ?? '-' }}</span>
        </template>
        <template #cell-verification_status="{ row }">
          <StatusPill :status="asScanEvent(row).verification_status" />
        </template>
        <template #cell-actions="{ row }">
          <AppButton
            v-if="asScanEvent(row).has_snapshot"
            size="sm"
            variant="secondary"
            @click="openSnapshotModal(asScanEvent(row))"
          >
            <Eye class="h-3.5 w-3.5" aria-hidden="true" />
            <span>Foto Selfie</span>
          </AppButton>
          <span v-else class="text-xs text-[var(--muted)]">-</span>
        </template>
      </DataTable>
    </AppCard>

    <!-- Modal: Location Coordinate Editor -->
    <AppModal
      v-model:open="locationModalOpen"
      :title="locationForm.id ? 'Ubah Koordinat Lokasi Absensi' : 'Tambah Titik Lokasi Absensi'"
    >
      <form class="space-y-3" @submit.prevent="handleSaveLocation">
        <div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 flex flex-wrap items-center justify-between gap-2">
          <div class="text-xs text-[var(--ink)]">
            <p class="font-semibold">Ambil Titik Koordinat Otomatis dari Perangkat Ini</p>
            <p class="text-[var(--muted)]">Berdiri di halaman/kantor lalu klik tombol di samping.</p>
          </div>
          <AppButton
            type="button"
            size="sm"
            variant="primary"
            :loading="capturingCoords"
            @click="captureCurrentCoordinates"
          >
            <LocateFixed class="h-4 w-4" aria-hidden="true" />
            <span>Ambil Koordinat Saya Sekarang</span>
          </AppButton>
        </div>

        <p v-if="capturedAccuracyNote" class="text-xs font-medium text-emerald-500">
          {{ capturedAccuracyNote }}
        </p>

        <div class="grid gap-3 sm:grid-cols-2">
          <div>
            <label for="loc-code" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Kode Lokasi *</label>
            <input id="loc-code" v-model="locationForm.code" type="text" required placeholder="LOC-KANTOR-PCNU" class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]" />
          </div>
          <div>
            <label for="loc-name" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Nama Lokasi *</label>
            <input id="loc-name" v-model="locationForm.name" type="text" required placeholder="Kantor PC LP Ma'arif Cilacap" class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]" />
          </div>
          <div>
            <label for="loc-lat" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Latitude (-90 s/d 90) *</label>
            <input id="loc-lat" v-model="locationForm.latitude" type="text" required class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm font-mono text-[var(--ink)]" />
          </div>
          <div>
            <label for="loc-lng" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Longitude (-180 s/d 180) *</label>
            <input id="loc-lng" v-model="locationForm.longitude" type="text" required class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm font-mono text-[var(--ink)]" />
          </div>
          <div>
            <label for="loc-radius" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Radius Sah (Meter, 10–5000)</label>
            <input id="loc-radius" v-model.number="locationForm.radius_meters" type="number" min="10" max="5000" required class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm font-mono text-[var(--ink)]" />
          </div>
          <div>
            <label for="loc-acc" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Batas Maks Akurasi GPS (Meter)</label>
            <input id="loc-acc" v-model.number="locationForm.max_gps_accuracy_meters" type="number" min="10" max="1000" required class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm font-mono text-[var(--ink)]" />
          </div>
        </div>

        <div>
          <label for="loc-addr" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Alamat Fisik</label>
          <input id="loc-addr" v-model="locationForm.address" type="text" placeholder="Jl. Kemerdekaan Barat..." class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]" />
        </div>

        <div class="flex flex-wrap gap-4 pt-1 text-xs">
          <label class="inline-flex items-center gap-2">
            <input v-model="locationForm.require_strict_geofence" type="checkbox" />
            <span>Wajib Strict Geofencing (tolak di luar radius)</span>
          </label>
          <label class="inline-flex items-center gap-2">
            <input v-model="locationForm.is_default" type="checkbox" />
            <span>Jadikan Lokasi Default Organisasi</span>
          </label>
          <label class="inline-flex items-center gap-2">
            <input v-model="locationForm.submit" type="checkbox" />
            <span>Langsung Ajukan ke Checker (DEC-002)</span>
          </label>
        </div>

        <div class="flex justify-end gap-2 pt-2">
          <AppButton type="button" variant="ghost" @click="locationModalOpen = false">Batal</AppButton>
          <AppButton type="submit" variant="primary" :loading="saving">Simpan Koordinat Lokasi</AppButton>
        </div>
      </form>
    </AppModal>

    <!-- Modal: Shift WIB -->
    <AppModal v-model:open="shiftModalOpen" title="Pengaturan Shift Jam Kerja (WIB)" max-width="480px">
      <form class="space-y-3" @submit.prevent="handleSaveShift">
        <div class="grid gap-3 sm:grid-cols-2">
          <div>
            <label for="shf-code" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Kode Shift *</label>
            <input id="shf-code" v-model="shiftForm.code" type="text" required class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]" />
          </div>
          <div>
            <label for="shf-name" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Nama Shift *</label>
            <input id="shf-name" v-model="shiftForm.name" type="text" required class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]" />
          </div>
          <div>
            <label for="shf-start" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Jam Masuk (HH:MM) *</label>
            <input id="shf-start" v-model="shiftForm.work_start_time" type="text" required pattern="\d{2}:\d{2}" class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm font-mono text-[var(--ink)]" />
          </div>
          <div>
            <label for="shf-end" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Jam Pulang (HH:MM) *</label>
            <input id="shf-end" v-model="shiftForm.work_end_time" type="text" required pattern="\d{2}:\d{2}" class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm font-mono text-[var(--ink)]" />
          </div>
          <div>
            <label for="shf-grace" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Toleransi Telat (Menit)</label>
            <input id="shf-grace" v-model.number="shiftForm.late_grace_minutes" type="number" min="0" max="180" class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm font-mono text-[var(--ink)]" />
          </div>
          <div>
            <label for="shf-cool" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Cooldown Scan (Menit)</label>
            <input id="shf-cool" v-model.number="shiftForm.scan_cooldown_minutes" type="number" min="1" max="120" class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm font-mono text-[var(--ink)]" />
          </div>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton type="button" variant="ghost" @click="shiftModalOpen = false">Batal</AppButton>
          <AppButton type="submit" variant="primary" :loading="saving">Simpan Shift</AppButton>
        </div>
      </form>
    </AppModal>

    <!-- Modal: Issue QR Badge -->
    <AppModal v-model:open="badgeModalOpen" title="Terbitkan Kartu ID QR Pegawai" max-width="440px">
      <form class="space-y-3" @submit.prevent="handleIssueBadge">
        <div>
          <label for="bdg-staff" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Pilih Pegawai *</label>
          <select id="bdg-staff" v-model="badgeForm.staff_profile_id" required class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]">
            <option value="">-- Pilih Staff --</option>
            <option v-for="stf in staffList" :key="stf.id" :value="stf.id">
              {{ stf.full_name }} ({{ stf.employee_code }})
            </option>
          </select>
        </div>
        <div>
          <label for="bdg-exp" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Masa Berlaku (Opsional)</label>
          <input id="bdg-exp" v-model="badgeForm.expires_at" type="date" class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]" />
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton type="button" variant="ghost" @click="badgeModalOpen = false">Batal</AppButton>
          <AppButton type="submit" variant="primary" :loading="saving">Terbitkan Kartu QR</AppButton>
        </div>
      </form>
    </AppModal>

    <!-- Modal: Register Device -->
    <AppModal v-model:open="deviceModalOpen" title="Daftarkan Perangkat HP PWA / Kiosk" max-width="480px">
      <form class="space-y-3" @submit.prevent="handleRegisterDevice">
        <div class="grid gap-3 sm:grid-cols-2">
          <div>
            <label for="dev-code" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Kode Perangkat *</label>
            <input id="dev-code" v-model="deviceForm.device_code" type="text" required placeholder="HP-SITI-01" class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]" />
          </div>
          <div>
            <label for="dev-name" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Nama Perangkat *</label>
            <input id="dev-name" v-model="deviceForm.device_name" type="text" required placeholder="HP Android Siti" class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]" />
          </div>
        </div>
        <div>
          <label for="dev-type" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Mode Perangkat</label>
          <select id="dev-type" v-model="deviceForm.device_type" class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]">
            <option value="personal_pwa">HP Pribadi Staff (personal_pwa)</option>
            <option value="office_kiosk">Tablet Lobi Kantor Bersama (office_kiosk)</option>
          </select>
        </div>
        <div v-if="deviceForm.device_type === 'personal_pwa'">
          <label for="dev-staff" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Pemilik HP (Staff) *</label>
          <select id="dev-staff" v-model="deviceForm.bound_staff_profile_id" required class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]">
            <option value="">-- Pilih Staff Pemilik --</option>
            <option v-for="stf in staffList" :key="stf.id" :value="stf.id">
              {{ stf.full_name }} ({{ stf.employee_code }})
            </option>
          </select>
        </div>
        <div>
          <label for="dev-loc" class="mb-1 block text-xs font-semibold text-[var(--ink)]">Lokasi Geofencing Khusus (Opsional)</label>
          <select id="dev-loc" v-model="deviceForm.attendance_location_id" class="w-full rounded-lg border border-[var(--line)] bg-[var(--card-2)] px-3 py-2 text-sm text-[var(--ink)]">
            <option value="">Mengikuti Lokasi Default Aktif</option>
            <option v-for="loc in locations" :key="loc.id" :value="loc.id">
              {{ loc.name }} ({{ loc.code }})
            </option>
          </select>
        </div>
        <div class="flex justify-end gap-2 pt-2">
          <AppButton type="button" variant="ghost" @click="deviceModalOpen = false">Batal</AppButton>
          <AppButton type="submit" variant="primary" :loading="saving">Daftarkan (Menunggu Checker)</AppButton>
        </div>
      </form>
    </AppModal>

    <!-- Modal: One-Time Pairing Token -->
    <AppModal v-model:open="issuedTokenModalOpen" title="Token Pairing Perangkat PWA (Tampil Sekali)">
      <div class="space-y-3">
        <div class="flex items-start gap-2.5 rounded-xl border border-amber-500/40 bg-amber-500/10 p-3 text-xs">
          <ShieldAlert class="h-5 w-5 shrink-0 text-amber-500" aria-hidden="true" />
          <p class="text-[var(--ink)]">
            Salin dan masukkan token ini pada halaman <strong>/pwa-absensi</strong> di HP <strong>{{ issuedDeviceName }}</strong>. Token hanya ditampilkan satu kali demi keamanan.
          </p>
        </div>
        <div class="flex items-center gap-2 rounded-lg border border-[var(--line)] bg-[var(--card-2)] p-3">
          <code class="flex-1 break-all text-sm font-bold text-[var(--ink)]">{{ issuedPlainToken }}</code>
          <AppButton size="sm" variant="secondary" @click="copyIssuedToken">
            <Copy class="h-4 w-4" aria-hidden="true" />
            <span>Salin</span>
          </AppButton>
        </div>
        <div class="flex justify-end">
          <AppButton variant="primary" @click="issuedTokenModalOpen = false">Tutup</AppButton>
        </div>
      </div>
    </AppModal>

    <!-- Modal: Private Selfie Preview -->
    <AppModal v-model:open="snapshotModalOpen" :title="snapshotCaption || 'Foto Verifikasi Selfie'" @close="closeSnapshotModal">
      <div class="space-y-3 text-center">
        <img
          v-if="snapshotBlobUrl"
          :src="snapshotBlobUrl"
          :alt="snapshotCaption"
          class="mx-auto max-h-80 w-full rounded-xl border border-[var(--line)] object-contain bg-black"
        />
        <div class="flex justify-end">
          <AppButton variant="primary" @click="closeSnapshotModal">Tutup</AppButton>
        </div>
      </div>
    </AppModal>
  </div>
</template>
