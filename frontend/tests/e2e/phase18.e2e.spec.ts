import { execFileSync } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test, type Page } from '@playwright/test';

interface P188Fixture {
  org_id: number;
  bank_account_id: number;
  attendance_period_id: number;
  users: {
    STAFF_KEUANGAN: string;
    SEKRETARIS: string;
    REPORT_VIEWER: string;
  };
}

const PASSWORD = 'password123';
const __filename = fileURLToPath(import.meta.url);
const __dirname = dirname(__filename);
const BACKEND_DIR = resolve(__dirname, '../../../backend');
const FIXTURE_SCRIPT = resolve(BACKEND_DIR, 'tests/Support/p188_e2e_fixture.php');

let fixture: P188Fixture | null = null;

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
  await expect(page.locator('aside').getByRole('button', { name: 'Keluar', exact: true })).toBeVisible({
    timeout: 12_000,
  });
}

async function uiLogout(page: Page) {
  await page.locator('aside').getByRole('button', { name: 'Keluar', exact: true }).click();
  await expect(page).toHaveURL(/\/login/, { timeout: 12_000 });
}

test.describe.configure({ mode: 'serial' });

test.describe('Phase 18 Live Browser E2E Suite (V-P18-15)', () => {
  test.beforeAll(() => {
    fixture = JSON.parse(runFixture(['setup'])) as P188Fixture;
  });

  test.afterAll(() => {
    if (fixture) {
      runFixture(['teardown', String(fixture.org_id)]);
      fixture = null;
    }
  });

  test('E2E-P18-01: Maker-Checker Payroll Run, GL 2300 Disbursement & Read-Only Viewer Guard', async ({
    page,
  }) => {
    const monitors = attachSafetyMonitors(page);
    const fx = fixture!;

    // 1. STAFF_KEUANGAN creates PayrollRun from approved attendance period
    await uiLogin(page, fx.users.STAFF_KEUANGAN);
    await page.goto('/payroll');
    await expect(page.getByRole('heading', { name: /Absensi & Honor Staff/ })).toBeVisible({ timeout: 12_000 });

    await page.getByTestId('btn-new-payroll-run').click();
    await page.getByRole('button', { name: 'Hitung & Ajukan' }).click();
    await expect(page.getByText('HNR-202612-001').first()).toBeVisible({ timeout: 12_000 });
    await expect(page.getByText('Rp 1.750.000,00').first()).toBeVisible({ timeout: 10_000 });
    await uiLogout(page);

    // 2. SEKRETARIS approves PayrollRun (GL 5110/2300), creates & approves Disbursement (GL 2300/1120)
    await uiLogin(page, fx.users.SEKRETARIS);
    await page.goto('/payroll');
    await expect(page.getByText('HNR-202612-001').first()).toBeVisible({ timeout: 12_000 });

    await page.getByRole('button', { name: 'Sahkan & Post' }).first().click();
    await page.locator('dialog[open]').getByRole('button', { name: 'Sahkan & Posting' }).click();
    await expect(page.getByText('Rp 1.750.000,00').first()).toBeVisible({ timeout: 10_000 });
    await expect(page.getByRole('button', { name: 'Slip PDF' }).first()).toBeVisible({ timeout: 10_000 });

    // Switch to Pencairan & Kontrol 2300 tab -> create & approve full disbursement
    await page.getByRole('button', { name: 'Pencairan & Kontrol 2300' }).click();
    await expect(page.getByText('2300 SEIMBANG (0.00)')).toBeVisible({ timeout: 10_000 });

    await page.getByTestId('btn-new-disbursement').click();
    await page.getByRole('button', { name: 'Ajukan Pencairan Penuh' }).click();
    await expect(page.getByText('PCN-202612-001').first()).toBeVisible({ timeout: 12_000 });
    await uiLogout(page);

    // 3. REPORT_VIEWER verifies read-only access with zero mutation controls & zero R14/L3
    await uiLogin(page, fx.users.REPORT_VIEWER);
    await page.goto('/payroll');
    await expect(page.getByText('HNR-202612-001').first()).toBeVisible({ timeout: 12_000 });
    await expect(page.getByTestId('btn-new-payroll-run')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Sahkan & Post' })).toHaveCount(0);

    await page.getByRole('button', { name: 'Pencairan & Kontrol 2300' }).click();
    await expect(page.getByTestId('btn-new-disbursement')).toHaveCount(0);

    await page.getByRole('button', { name: 'Master Staff & Skema' }).click();
    await expect(page.getByText('Ahmad Muzakki E2E').first()).toBeVisible({ timeout: 10_000 });
    await expect(page.getByRole('button', { name: 'Tambah Staff' })).toHaveCount(0);

    const bodyText = (await page.locator('body').innerText()).toUpperCase();
    expect(bodyText).not.toContain('RINCIAN MAKMUR');

    await uiLogout(page);
    monitors.assertClean();
  });
});
