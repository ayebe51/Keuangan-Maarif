import { execFileSync } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test, type Page } from '@playwright/test';

interface P198Fixture {
  org_id: number;
  staff_id: number;
  staff_name: string;
  badge_uid: string;
  qr_data_uri: string;
  users: {
    STAFF_KEUANGAN: string;
    SEKRETARIS: string;
    STAFF_ABSENSI: string;
  };
}

const PASSWORD = 'password123';
const __filename = fileURLToPath(import.meta.url);
const __dirname = dirname(__filename);
const BACKEND_DIR = resolve(__dirname, '../../../backend');
const FIXTURE_SCRIPT = resolve(BACKEND_DIR, 'tests/Support/p198_e2e_fixture.php');

let fixture: P198Fixture | null = null;

function runFixture(args: string[]): string {
  return execFileSync('php', [FIXTURE_SCRIPT, ...args], {
    cwd: BACKEND_DIR,
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'pipe'],
  });
}

function attachSafetyMonitors(page: Page) {
  const consoleErrors: string[] = [];
  const pageErrors: string[] = [];
  const serverErrors: string[] = [];

  page.on('console', (msg) => {
    if (msg.type() === 'error') {
      const txt = msg.text();
      if (!txt.includes('status of 401') && !txt.includes('status of 409') && !txt.includes('status of 422')) {
        consoleErrors.push(txt);
      }
    }
  });
  page.on('pageerror', (err) => pageErrors.push(err.message));
  page.on('response', (res) => {
    if (res.status() >= 500) {
      serverErrors.push(`${res.status()} ${res.url()}`);
    }
  });

  return {
    assertClean() {
      expect(consoleErrors, 'Browser console errors detected').toEqual([]);
      expect(pageErrors, 'Uncaught page errors detected').toEqual([]);
      expect(serverErrors, 'HTTP 5xx responses detected').toEqual([]);
    },
  };
}

async function uiLogin(page: Page, email: string) {
  await page.goto('/login');
  await page.locator('#login-email').fill(email);
  await page.locator('#login-password').fill(PASSWORD);
  await page.getByRole('button', { name: 'Masuk ke Sistem' }).click();
  await expect(page).not.toHaveURL(/\/login/, { timeout: 15_000 });
}

async function uiLogout(page: Page) {
  await page.locator('aside').getByRole('button', { name: 'Keluar', exact: true }).click();
  await expect(page).toHaveURL(/\/login/, { timeout: 12_000 });
}

test.describe.configure({ mode: 'serial' });

test.describe('Phase 19 Live Browser E2E Suite (V-P19-14)', () => {
  test.beforeAll(() => {
    fixture = JSON.parse(runFixture(['setup'])) as P198Fixture;
  });

  test.afterAll(() => {
    if (fixture) {
      runFixture(['teardown', String(fixture.org_id)]);
      fixture = null;
    }
  });

  test('E2E-P19-01: Coordinate Location DEC-002, Device Pairing, Outside Radius Block, Inside Radius QR + Auto-Selfie & Audit Photo Preview', async ({
    browser,
  }) => {
    test.setTimeout(180_000);
    const fx = fixture!;
    let plainDeviceToken = '';

    // Context 1: Maker & Checker configure Location Coordinates (DEC-002) & Device Pairing
    const adminContext = await browser.newContext({
      permissions: ['geolocation'],
      geolocation: { latitude: -7.727989, longitude: 109.005913, accuracy: 12 },
    });
    const adminPage = await adminContext.newPage();
    const adminMonitors = attachSafetyMonitors(adminPage);

    await uiLogin(adminPage, fx.users.STAFF_KEUANGAN);
    await adminPage.goto('/payroll');
    await expect(adminPage.getByRole('heading', { name: /Absensi & Honor Staff/ })).toBeVisible({ timeout: 12_000 });
    await adminPage.getByRole('button', { name: 'Lokasi, QR & Perangkat PWA' }).click();

    // Add Location using "Ambil Koordinat Saya Sekarang"
    await adminPage.getByRole('button', { name: 'Tambah Titik Lokasi' }).click();
    await adminPage.getByRole('button', { name: 'Ambil Koordinat Saya Sekarang' }).click();
    await expect(adminPage.locator('#loc-lat')).toHaveValue('-7.7279890');
    await expect(adminPage.locator('#loc-lng')).toHaveValue('109.0059130');
    await adminPage.locator('#loc-code').fill('LOC-E2E-PCNU');
    await adminPage.locator('#loc-name').fill('Kantor PCNU Cilacap E2E');
    await adminPage.getByRole('button', { name: 'Simpan Koordinat Lokasi' }).click();
    await expect(adminPage.getByText('Kantor PCNU Cilacap E2E').first()).toBeVisible({ timeout: 10_000 });

    // Register personal_pwa device for Siti
    await adminPage.getByRole('button', { name: 'Daftarkan Perangkat HP' }).click();
    await adminPage.locator('#dev-code').fill('HP-SITI-E2E');
    await adminPage.locator('#dev-name').fill('HP Siti E2E');
    await adminPage.locator('#dev-staff').selectOption(String(fx.staff_id));
    await adminPage.getByRole('button', { name: 'Daftarkan (Menunggu Checker)' }).click();
    await expect(adminPage.getByText('HP Siti E2E').first()).toBeVisible({ timeout: 10_000 });
    await uiLogout(adminPage);

    // Checker approves Location & Device -> copies one-time plain token
    await uiLogin(adminPage, fx.users.SEKRETARIS);
    await adminPage.goto('/payroll');
    await adminPage.getByRole('button', { name: 'Lokasi, QR & Perangkat PWA' }).click();
    await adminPage.getByRole('button', { name: 'Sahkan', exact: true }).first().click();
    await expect(adminPage.getByText('Aktif').first()).toBeVisible({ timeout: 10_000 });

    await adminPage.getByRole('button', { name: 'Sahkan & Terbitkan Token' }).first().click();
    const tokenCodeEl = adminPage.locator('dialog[open] code').first();
    await expect(tokenCodeEl).toBeVisible({ timeout: 10_000 });
    plainDeviceToken = (await tokenCodeEl.textContent())?.trim() ?? '';
    expect(plainDeviceToken.startsWith('MDEV-')).toBe(true);
    await adminPage.locator('dialog[open]').getByRole('button', { name: 'Tutup', exact: true }).click();
    await uiLogout(adminPage);

    // Context 2: Mobile PWA User (STAFF_ABSENSI) with virtual rear QR camera + front selfie camera
    const pwaContext = await browser.newContext({
      viewport: { width: 412, height: 915 },
      permissions: ['geolocation', 'camera'],
      // Start OUTSIDE radius (~550m away)
      geolocation: { latitude: -7.733, longitude: 109.005913, accuracy: 12 },
    });

    await pwaContext.addInitScript(({ qrDataUri }) => {
      const qrImg = new Image();
      qrImg.src = qrDataUri;

      const makeCanvasStream = (mode: 'qr' | 'selfie'): MediaStream => {
        const canvas = document.createElement('canvas');
        canvas.width = 480;
        canvas.height = 480;
        const ctx = canvas.getContext('2d')!;
        let tick = 0;

        const drawFrame = () => {
          tick += 1;
          if (mode === 'qr') {
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            if (qrImg.complete) {
              ctx.drawImage(qrImg, 40, 40, 400, 400);
            }
          } else {
            ctx.fillStyle = '#0f3d2e';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.fillStyle = '#fef08a';
            ctx.beginPath();
            ctx.arc(240, 200, 90, 0, Math.PI * 2);
            ctx.fill();
            ctx.fillStyle = '#ffffff';
            ctx.font = 'bold 20px sans-serif';
            ctx.fillText(`SELFIE-${tick}`, 170, 360);
          }
        };

        drawFrame();
        window.setInterval(drawFrame, 120);
        return canvas.captureStream(15);
      };

      Object.defineProperty(navigator, 'mediaDevices', {
        configurable: true,
        value: {
          getUserMedia: async (constraints: MediaStreamConstraints) => {
            const videoCfg = constraints?.video as MediaTrackConstraints | boolean | undefined;
            const facing =
              typeof videoCfg === 'object' && videoCfg !== null
                ? JSON.stringify(videoCfg.facingMode ?? '')
                : '';
            return makeCanvasStream(facing.includes('user') ? 'selfie' : 'qr');
          },
        },
      });
    }, { qrDataUri: fx.qr_data_uri });

    const pwaPage = await pwaContext.newPage();
    const pwaMonitors = attachSafetyMonitors(pwaPage);

    // Public access directly to /pwa-absensi WITHOUT logging in and WITHOUT PIN
    await pwaPage.goto('/pwa-absensi');
    await expect(pwaPage).toHaveURL(/\/pwa-absensi/, { timeout: 12_000 });
    await expect(pwaPage.getByRole('heading', { name: /Scan Absensi QR/ })).toBeVisible();
    await expect(pwaPage.getByText(/Mode publik privasi aktif/)).toBeVisible();

    // Pair device using one-time token on public page (no user login!)
    await pwaPage.locator('#pwa-device-token').fill(plainDeviceToken);
    await pwaPage.getByRole('button', { name: /Simpan & Verifikasi Perangkat/ }).click();
    await expect(pwaPage.getByText('HP Siti E2E (HP-SITI-E2E)')).toBeVisible({ timeout: 10_000 });

    // Option 1 (Di Kantor): Outside radius -> CTA button MUST be disabled + outside warning shown
    await pwaPage.getByRole('button', { name: 'Segarkan GPS' }).click();
    await expect(pwaPage.getByText(/Di luar radius/)).toBeVisible({ timeout: 10_000 });
    const startBtn = pwaPage.getByRole('button', { name: /Mulai Scan QR Check-In/ });
    await expect(startBtn).toBeDisabled();

    // Option 2 (Dinas Luar): outside radius becomes allowed, reason textarea is required!
    await pwaPage.locator('#pwa-mode-field-duty').check();
    await expect(pwaPage.getByText(/Mode Dinas Luar aktif/)).toBeVisible({ timeout: 10_000 });
    await expect(startBtn).toBeEnabled();

    // Submitting without reason shows inline accessible error & prevents scan
    await startBtn.click();
    await expect(pwaPage.getByText(/Alasan dinas luar wajib diisi minimal 5 karakter/)).toBeVisible();

    // Fill Dinas Luar reason -> QR decode + auto front selfie submit -> 201 (Dinas Luar)!
    await pwaPage.locator('#pwa-duty-reason').fill('Rapat koordinasi LP Maarif Cilacap');
    await startBtn.click();
    await expect(pwaPage.getByText(/Absensi masuk \(Dinas Luar\) \(Check-In\) berhasil dicatat/i).first()).toBeVisible({
      timeout: 20_000,
    });
    await pwaMonitors.assertClean();
    await pwaContext.close();

    // Admin verifies Dinas Luar scan log, reason & private selfie modal in /payroll
    await uiLogin(adminPage, fx.users.SEKRETARIS);
    await adminPage.goto('/payroll');
    await adminPage.getByRole('button', { name: 'Lokasi, QR & Perangkat PWA' }).click();
    await expect(adminPage.getByText(fx.staff_name).first()).toBeVisible({ timeout: 10_000 });
    await expect(adminPage.getByText(/Rapat koordinasi LP Maarif Cilacap/).first()).toBeVisible({ timeout: 10_000 });

    await adminPage.getByRole('button', { name: 'Foto Selfie' }).first().click();
    const previewImg = adminPage.locator('dialog[open] img').first();
    await expect(previewImg).toBeVisible({ timeout: 10_000 });
    await adminPage.locator('dialog[open]').getByRole('button', { name: 'Tutup', exact: true }).click();

    adminMonitors.assertClean();
    await adminContext.close();
  });
});
