import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import PayrollPwaAdminPanel from '@/components/payroll/PayrollPwaAdminPanel.vue';
import PwaAttendanceScannerView from '@/views/payroll/PwaAttendanceScannerView.vue';
import { NAV_ITEMS } from '@/router/navigation';
import { apiClient } from '@/services/api';
import { useAuthStore } from '@/stores/authStore';
import { evaluateClientGeofence, formatDistanceLabel, haversineDistanceMeters } from '@/utils/geofence';

describe('Phase 19 PWA Scanner Geofence, Admin Coordinate Picker & RBAC Navigation', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.restoreAllMocks();
    Element.prototype.animate = vi.fn().mockImplementation(() => ({
      finished: Promise.resolve(),
      cancel: vi.fn(),
      play: vi.fn(),
      pause: vi.fn(),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    })) as unknown as typeof Element.prototype.animate;
    HTMLDialogElement.prototype.showModal = vi.fn();
    HTMLDialogElement.prototype.close = vi.fn();
    Object.defineProperty(window, 'matchMedia', {
      writable: true,
      value: vi.fn().mockImplementation((query: string) => ({
        matches: false,
        media: query,
        onchange: null,
        addListener: vi.fn(),
        removeListener: vi.fn(),
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
        dispatchEvent: vi.fn(),
      })),
    });
  });

  it('computes haversine distance and enforces strict client geofence thresholds', () => {
    const zero = haversineDistanceMeters(-7.727989, 109.005913, -7.727989, 109.005913);
    expect(zero).toBe(0);

    const inside = evaluateClientGeofence({
      userLat: -7.7281,
      userLng: 109.00595,
      accuracyMeters: 18,
      targetLat: '-7.7279890',
      targetLng: '109.0059130',
      radiusMeters: 100,
      maxAccuracyMeters: 150,
      requireStrictGeofence: true,
      locationName: 'Kantor PCNU Cilacap',
    });
    expect(inside.status).toBe('inside');
    expect(inside.canScan).toBe(true);
    expect(inside.distanceMeters).not.toBeNull();
    expect(inside.distanceMeters!).toBeLessThan(30);

    const lowAcc = evaluateClientGeofence({
      userLat: -7.727989,
      userLng: 109.005913,
      accuracyMeters: 310,
      targetLat: '-7.7279890',
      targetLng: '109.0059130',
      radiusMeters: 100,
      maxAccuracyMeters: 150,
      requireStrictGeofence: true,
    });
    expect(lowAcc.status).toBe('accuracy_too_low');
    expect(lowAcc.canScan).toBe(false);

    const outside = evaluateClientGeofence({
      userLat: -7.734,
      userLng: 109.005913,
      accuracyMeters: 12,
      targetLat: '-7.7279890',
      targetLng: '109.0059130',
      radiusMeters: 100,
      maxAccuracyMeters: 150,
      requireStrictGeofence: true,
      locationName: 'Kantor PCNU Cilacap',
    });
    expect(outside.status).toBe('outside');
    expect(outside.canScan).toBe(false);
    expect(formatDistanceLabel(outside.distanceMeters)).toContain('m');

    const fieldDuty = evaluateClientGeofence({
      userLat: -7.734,
      userLng: 109.005913,
      accuracyMeters: 12,
      targetLat: '-7.7279890',
      targetLng: '109.0059130',
      radiusMeters: 100,
      maxAccuracyMeters: 150,
      requireStrictGeofence: true,
      locationName: 'Kantor PCNU Cilacap',
      attendanceMode: 'field_duty',
    });
    expect(fieldDuty.status).toBe('field_duty_ready');
    expect(fieldDuty.canScan).toBe(true);
  });

  it('exposes 14 navigation modules and restricts STAFF_ABSENSI strictly to Scan Absensi QR & Settings', () => {
    expect(NAV_ITEMS).toHaveLength(14);
    const staffAbsensiVisible = NAV_ITEMS.filter(
      (item) => item.permissions.length === 0 || item.permissions.includes('payroll.pwa_scan')
    ).map((i) => i.id);

    expect(staffAbsensiVisible).toEqual(['pwa-absensi', 'settings']);
  });

  it('mounts PayrollPwaAdminPanel, enforces DEC-002 self-approval guard, and captures GPS coordinates', async () => {
    const auth = useAuthStore();
    auth.token = 'test-token';
    auth.user = {
      id: 7,
      name: 'Sekretaris',
      email: 'sekretaris@maarif-cilacap.org',
      organization: { id: 1, code: 'LP-MAARIF-CLP', name: "LP Ma'arif Cilacap" },
      roles: ['SEKRETARIS'],
      permissions: ['payroll.view', 'payroll.manage_devices', 'payroll.approve', 'payroll.export'],
    };

    const getSpy = vi.spyOn(apiClient, 'get').mockImplementation(async (url: string) => {
      if (url === '/payroll/locations') {
        return {
          data: {
            data: [
              {
                id: 11,
                organization_id: 1,
                code: 'LOC-SELF',
                name: 'Lokasi Dibuat Sendiri',
                address: 'Cilacap',
                latitude: '-7.7279890',
                longitude: '109.0059130',
                radius_meters: 100,
                max_gps_accuracy_meters: 150,
                require_strict_geofence: true,
                is_default: true,
                status: 'pending_approval',
                rejection_reason: null,
                created_by: 7,
                approved_by: null,
                approved_at: null,
              },
            ],
          },
        };
      }
      if (url === '/payroll/shifts') {
        return {
          data: {
            data: [
              {
                id: 1,
                organization_id: 1,
                code: 'SHIFT-REGULER',
                name: 'Jam Kerja Reguler',
                timezone: 'Asia/Jakarta',
                work_start_time: '07:30',
                work_end_time: '16:00',
                late_grace_minutes: 10,
                scan_cooldown_minutes: 5,
                min_checkout_minutes_after_checkin: 30,
                is_default: true,
                is_active: true,
              },
            ],
          },
        };
      }
      return { data: { data: [] } };
    });

    const postSpy = vi.spyOn(apiClient, 'post').mockResolvedValue({
      data: { message: 'Koordinat lokasi absensi berhasil disimpan.', data: { id: 12 } },
    });

    Object.defineProperty(globalThis.navigator, 'geolocation', {
      configurable: true,
      value: {
        getCurrentPosition: (success: PositionCallback) => {
          success({
            coords: {
              latitude: -7.7291234,
              longitude: 109.0076543,
              accuracy: 14,
              altitude: null,
              altitudeAccuracy: null,
              heading: null,
              speed: null,
              toJSON: () => ({}),
            },
            timestamp: Date.now(),
            toJSON: () => ({}),
          } as GeolocationPosition);
        },
      },
    });

    const wrapper = mount(PayrollPwaAdminPanel, {
      global: { stubs: { RouterLink: true } },
    });
    await flushPromises();

    expect(getSpy).toHaveBeenCalledWith('/payroll/locations');
    expect(wrapper.text()).toContain('Lokasi Dibuat Sendiri');
    expect(wrapper.text()).toContain('07:30–16:00 Asia/Jakarta');

    // DEC-002: Approve button on own created location MUST be disabled
    const approveBtn = wrapper.findAll('button').find((b) => b.text().includes('Sahkan'));
    expect(approveBtn?.attributes('disabled')).toBeDefined();

    // Open coordinate modal & click "Ambil Koordinat Saya Sekarang"
    const addBtn = wrapper.findAll('button').find((b) => b.text().includes('Tambah Titik Lokasi'));
    expect(addBtn).toBeDefined();
    await addBtn!.trigger('click');
    await flushPromises();

    const captureBtn = wrapper.findAll('button').find((b) => b.text().includes('Ambil Koordinat Saya Sekarang'));
    expect(captureBtn).toBeDefined();
    await captureBtn!.trigger('click');
    await flushPromises();

    expect((wrapper.find('#loc-lat').element as HTMLInputElement).value).toBe('-7.7291234');
    expect((wrapper.find('#loc-lng').element as HTMLInputElement).value).toBe('109.0076543');

    await wrapper.find('#loc-code').setValue('LOC-BARU');
    await wrapper.find('#loc-name').setValue('Kantor Cabang Baru');
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    expect(postSpy).toHaveBeenCalledWith(
      '/payroll/locations',
      expect.objectContaining({
        code: 'LOC-BARU',
        name: 'Kantor Cabang Baru',
        latitude: '-7.7291234',
        longitude: '109.0076543',
      })
    );
  });

  it('renders public PWA scanner without login, enforces 2-option Di Kantor/Dinas Luar radio selector & privacy mode', async () => {
    const auth = useAuthStore();
    auth.token = null;
    auth.user = null;

    localStorage.setItem('maarif_pwa_device_token', 'MDEV-TEST-PUBLIC');

    const getSpy = vi.spyOn(apiClient, 'get').mockImplementation(async (url: string) => {
      if (url === '/pwa-attendance/context') {
        return {
          data: {
            data: {
              server_time_utc: '2026-12-18T02:00:00Z',
              server_time_local: '2026-12-18T09:00:00+07:00',
              local_date: '2026-12-18',
              timezone: 'Asia/Jakarta',
              device_paired: true,
              device: {
                id: 1,
                device_code: 'HP-PUBLIC-01',
                device_name: 'HP Publik',
                device_type: 'personal_pwa',
                require_selfie: true,
                bound_staff_profile_id: 1,
              },
              staff: { id: 1, employee_code: 'NIP-1', full_name: 'Siti', position_title: 'Staf' },
              shift: null,
              location: {
                id: 1,
                code: 'LOC-1',
                name: 'Kantor PCNU Cilacap',
                address: null,
                latitude: '-7.7279890',
                longitude: '109.0059130',
                radius_meters: 100,
                max_gps_accuracy_meters: 150,
                require_strict_geofence: true,
              },
              attendance_period: { id: 1, code: 'ATT-202612', name: 'Desember 2026', status: 'open' },
              today_record: null,
            },
          },
        };
      }
      return { data: { data: [] } };
    });

    Object.defineProperty(globalThis.navigator, 'geolocation', {
      configurable: true,
      value: {
        getCurrentPosition: (success: PositionCallback) => {
          success({
            coords: {
              latitude: -7.734,
              longitude: 109.005913,
              accuracy: 12,
              altitude: null,
              altitudeAccuracy: null,
              heading: null,
              speed: null,
              toJSON: () => ({}),
            },
            timestamp: Date.now(),
            toJSON: () => ({}),
          } as GeolocationPosition);
        },
      },
    });

    const wrapper = mount(PwaAttendanceScannerView, {
      global: { stubs: { RouterLink: true } },
    });
    await flushPromises();

    // Privacy mode: public scanner NEVER requests /my-history when logged out
    expect(getSpy).toHaveBeenCalledWith('/pwa-attendance/context', expect.anything());
    expect(getSpy).not.toHaveBeenCalledWith('/pwa-attendance/my-history');
    expect(wrapper.text()).toContain('Mode publik privasi aktif');

    // Mode 1: Di Kantor -> blocked outside radius
    expect(wrapper.text()).toContain('Di luar radius Kantor PCNU Cilacap');
    const scanBtn = wrapper.findAll('button').find((b) => b.text().includes('Mulai Scan QR Check-In'));
    expect(scanBtn?.attributes('disabled')).toBeDefined();

    // Switch to Mode 2: Dinas Luar -> textarea appears, button enabled, clicking empty validates reason
    await wrapper.find('#pwa-mode-field-duty').setValue(true);
    await flushPromises();
    expect(wrapper.find('#pwa-duty-reason').exists()).toBe(true);
    expect(wrapper.text()).toContain('Mode Dinas Luar aktif');
    expect(scanBtn?.attributes('disabled')).toBeUndefined();

    await scanBtn!.trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('Alasan dinas luar wajib diisi minimal 5 karakter.');
  });
});
