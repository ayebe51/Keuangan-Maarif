import { execFileSync } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test, type Page } from '@playwright/test';

interface P178Fixture {
  org_id: number;
  bank_account_id: number;
  academic_year_id: number;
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
const FIXTURE_SCRIPT = resolve(BACKEND_DIR, 'tests/Support/p178_e2e_fixture.php');

let fixture: P178Fixture | null = null;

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

async function assertNoStuckOpacity(page: Page) {
  await expect(async () => {
    const stuck = await page.evaluate(() => {
      const root = document.querySelector('main');
      if (!root) return [];
      const candidates = root.querySelectorAll<HTMLElement>('[data-animate], .hero-card, [role="tabpanel"]');
      const hidden: string[] = [];
      candidates.forEach((el) => {
        const style = window.getComputedStyle(el);
        const rect = el.getBoundingClientRect();
        if (rect.width > 0 && rect.height > 0 && rect.top < window.innerHeight && parseFloat(style.opacity) < 0.9) {
          hidden.push(`${el.tagName}.${el.className.slice(0, 32)}=opacity:${style.opacity}`);
        }
      });
      return hidden;
    });
    expect(stuck, `Elements stuck invisible: ${stuck.join(', ')}`).toEqual([]);
  }).toPass({ timeout: 6_000 });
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

test.describe('Phase 17 Live Browser E2E Suite (V-P17-15)', () => {
  test.beforeAll(() => {
    fixture = JSON.parse(runFixture(['setup'])) as P178Fixture;
  });

  test.afterAll(() => {
    if (fixture) {
      runFixture(['teardown', String(fixture.org_id)]);
      fixture = null;
    }
  });

  test('E2E-P17-01: Maker-Checker Tuition Batch Billing, BRIVA Export & Read-Only Viewer Guard', async ({
    page,
  }) => {
    const monitors = attachSafetyMonitors(page);
    const fx = fixture!;

    // 1. STAFF_KEUANGAN creates & submits tuition billing batch for 2026-07
    await uiLogin(page, fx.users.STAFF_KEUANGAN);
    await page.goto('/tuition');
    await expect(page.getByRole('heading', { name: 'Iuran Siswa & BRIVA' })).toBeVisible({ timeout: 12_000 });
    await assertNoStuckOpacity(page);

    await page.getByRole('tab', { name: 'Batch Tagihan & BRIVA' }).or(page.getByRole('button', { name: 'Batch Tagihan & BRIVA' })).click();
    await expect(page.getByRole('button', { name: 'Generate Batch Baru' })).toBeVisible({ timeout: 10_000 });
    await page.getByRole('button', { name: 'Generate Batch Baru' }).click();

    await page.getByLabel(/Periode Tagihan/).fill('2026-07');
    await page.getByLabel(/Tanggal Terbit/).fill('2026-07-01');
    await page.getByRole('button', { name: 'Pratinjau Hitungan' }).click();
    await expect(page.getByText('Rp 50.000,00')).toBeVisible({ timeout: 10_000 });

    await page.getByRole('button', { name: 'Simpan Draf Batch' }).click();
    await expect(page.getByText('Draft').first()).toBeVisible({ timeout: 10_000 });

    await page.getByRole('button', { name: 'Ajukan' }).first().click();
    await expect(page.getByText('Menunggu Approval').first()).toBeVisible({ timeout: 10_000 });
    await uiLogout(page);

    // 2. SEKRETARIS approves & issues batch -> GL 1210 / 4100 + BRIVA download ready + Matrix shows Rp 50.000,00
    await uiLogin(page, fx.users.SEKRETARIS);
    await page.goto('/tuition');
    await page.getByRole('tab', { name: 'Batch Tagihan & BRIVA' }).or(page.getByRole('button', { name: 'Batch Tagihan & BRIVA' })).click();

    await page.getByRole('button', { name: 'Approve & Terbitkan' }).first().click();
    await page.locator('dialog[open]').getByRole('button', { name: 'Approve & Terbitkan' }).click();
    await expect(page.getByText('Terbit (GL 1210)').first()).toBeVisible({ timeout: 12_000 });
    await expect(page.getByRole('button', { name: 'BRIVA .xls' }).first()).toBeVisible({ timeout: 10_000 });

    await page.getByRole('tab', { name: 'Matriks & Tunggakan' }).or(page.getByRole('button', { name: 'Matriks & Tunggakan' })).click();
    await expect(page.getByText("MI Ma'arif E2E Kroya")).toBeVisible({ timeout: 10_000 });
    await expect(page.getByText('Rp 50.000,00').first()).toBeVisible({ timeout: 10_000 });
    await uiLogout(page);

    // 3. REPORT_VIEWER sees Matrix + export buttons and can view all tabs read-only with ZERO mutation buttons
    await uiLogin(page, fx.users.REPORT_VIEWER);
    await page.goto('/tuition');
    await expect(page.getByText("MI Ma'arif E2E Kroya")).toBeVisible({ timeout: 10_000 });
    await expect(page.getByRole('button', { name: 'Unduh XLSX' })).toBeVisible();

    await page.getByRole('button', { name: 'Batch Tagihan & BRIVA' }).click();
    await expect(page.getByText('Terbit (GL 1210)').first()).toBeVisible({ timeout: 10_000 });
    await expect(page.getByRole('button', { name: 'Generate Batch Baru' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Approve & Terbitkan' })).toHaveCount(0);

    await page.getByRole('button', { name: 'Data Siswa Semester' }).click();
    await expect(page.getByRole('button', { name: 'Input Data Siswa' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Approve Massal' })).toHaveCount(0);

    await page.getByRole('button', { name: 'Master & Impor Excel' }).click();
    await expect(page.getByRole('button', { name: 'Tambah Madrasah' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Pratinjau & Validasi File' })).toHaveCount(0);

    const bodyText = (await page.locator('body').innerText()).toUpperCase();
    expect(bodyText).not.toContain('RINCIAN MAKMUR');

    await uiLogout(page);
    monitors.assertClean();
  });
});
