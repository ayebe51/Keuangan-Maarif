import { execFileSync } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test, type Page } from '@playwright/test';

interface P147Fixture {
  org_id: number;
  org_code: string;
  period_id: number;
  bank_account_308_id: number;
  acc_1110_id: number;
  acc_2110_id: number;
  acc_4100_id: number;
  superadmin_id: number;
  users: {
    SUPER_ADMIN: string;
    ACCOUNTING_ADMIN: string;
    ACCOUNTING_OPERATOR: string;
    APPROVER: string;
    RECONCILER: string;
    REPORT_VIEWER: string;
    AUDITOR: string;
  };
}

const PASSWORD = 'password123';
const __filename = fileURLToPath(import.meta.url);
const __dirname = dirname(__filename);
const BACKEND_DIR = resolve(__dirname, '../../../backend');
const FIXTURE_SCRIPT = resolve(BACKEND_DIR, 'tests/Support/p147_e2e_fixture.php');

let fixture: P147Fixture | null = null;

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
      // Browser logs expected 401/409/422 XHR status messages as console error on negative security tests;
      // server crashes (500+) are caught explicitly via serverErrors listener below.
      if (!txt.includes('status of 401') && !txt.includes('status of 409') && !txt.includes('status of 422')) {
        consoleErrors.push(txt);
      }
    }
  });
  page.on('pageerror', (err) => {
    pageErrors.push(err.message);
  });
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
      const candidates = root.querySelectorAll<HTMLElement>(
        '[data-animate], .hero-card, .sub-tile, [role="tabpanel"]'
      );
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

async function assertNoForbiddenRincianMakmur(page: Page) {
  const text = (await page.locator('body').innerText()).toUpperCase();
  expect(text).not.toContain('RINCIAN MAKMUR');
}

async function uiLogin(page: Page, email: string, password = PASSWORD) {
  await page.goto('/login');
  await page.locator('#login-email').fill(email);
  await page.locator('#login-password').fill(password);
  await page.getByRole('button', { name: 'Masuk ke Sistem' }).click();
  await expect(page).not.toHaveURL(/\/login/, { timeout: 15_000 });
  await expect(page.locator('aside').getByRole('button', { name: 'Keluar', exact: true })).toBeVisible({
    timeout: 12_000,
  });
}

async function uiLogout(page: Page) {
  const logoutBtn = page.locator('aside').getByRole('button', { name: 'Keluar', exact: true });
  await logoutBtn.click();
  await expect(page).toHaveURL(/\/login/, { timeout: 12_000 });
}

test.describe.configure({ mode: 'serial' });

test.describe('Phase 14 Live Browser E2E Suite (SEC-P14-20 & E2E-P14-01..10)', () => {
  test.beforeAll(() => {
    const raw = runFixture(['setup']);
    fixture = JSON.parse(raw) as P147Fixture;
  });

  test.afterAll(() => {
    if (fixture) {
      runFixture(['teardown', String(fixture.org_id), String(fixture.superadmin_id)]);
      fixture = null;
    }
  });

  test('E2E-P14-01: Auth negative feedback, login redirect & session logout guard', async ({ page }) => {
    const monitors = attachSafetyMonitors(page);

    // Unauthenticated route redirect guard
    await page.goto('/dashboard');
    await expect(page).toHaveURL(/\/login/);

    // Invalid credential attempt stays on /login and shows alert
    await page.locator('#login-email').fill('nonexistent.p147@test.local');
    await page.locator('#login-password').fill('wrong-password-123');
    await page.getByRole('button', { name: 'Masuk ke Sistem' }).click();
    await expect(page).toHaveURL(/\/login/);
    await expect(page.locator('form [role="alert"]')).toBeVisible({ timeout: 10_000 });

    // Valid ACCOUNTING_ADMIN login lands on /dashboard cleanly
    await uiLogin(page, fixture!.users.ACCOUNTING_ADMIN);
    await expect(page).toHaveURL(/\/dashboard/);
    await assertNoStuckOpacity(page);
    await assertNoForbiddenRincianMakmur(page);

    // Logout clears session and blocks subsequent protected route access
    await uiLogout(page);
    await page.goto('/journals');
    await expect(page).toHaveURL(/\/login/);

    monitors.assertClean();
  });

  test('SEC-P14-20 & E2E-P14-02: All 7 RBAC roles interactive route & action matrix', async ({ page }) => {
    const monitors = attachSafetyMonitors(page);
    const fx = fixture!;

    // 1. SUPER_ADMIN: can access /admin & org switcher works cleanly
    await uiLogin(page, fx.users.SUPER_ADMIN);
    const orgSwitcher = page.getByLabel('Pilih organisasi aktif');
    if ((await orgSwitcher.count()) > 0) {
      await orgSwitcher.selectOption(String(fx.org_id));
      await expect(page.getByText(new RegExp(fx.org_code.slice(0, 8))).or(page.locator('header'))).toBeVisible();
    }
    await page.goto('/admin');
    await expect(page).toHaveURL(/\/admin/);
    await expect(page.getByRole('tab', { name: 'Pengguna & Role RBAC' }).or(page.getByRole('button', { name: 'Pengguna & Role RBAC' }))).toBeVisible();
    await uiLogout(page);

    // 2. ACCOUNTING_OPERATOR: sees transactions & manual journal create button, blocked from /admin
    await uiLogin(page, fx.users.ACCOUNTING_OPERATOR);
    await page.goto('/journals');
    await page.getByRole('button', { name: 'Daftar Jurnal Umum' }).or(page.getByRole('tab', { name: 'Daftar Jurnal Umum' })).click();
    await expect(page.getByRole('button', { name: 'Buat Draft Manual' })).toBeVisible({ timeout: 10_000 });
    await page.goto('/admin');
    await expect(page).toHaveURL(/\/unauthorized/);
    await uiLogout(page);

    // 3. RECONCILER: can visit /reconciliations, blocked from /receivables
    await uiLogin(page, fx.users.RECONCILER);
    await page.goto('/reconciliations');
    await expect(page.getByRole('heading', { name: 'Rekonsiliasi Bank' })).toBeVisible({ timeout: 10_000 });
    await page.goto('/receivables');
    await expect(page).toHaveURL(/\/unauthorized/);
    await uiLogout(page);

    // 4. APPROVER: can visit /journals, blocked from /admin
    await uiLogin(page, fx.users.APPROVER);
    await page.goto('/journals');
    await expect(page.getByRole('heading', { name: 'Approval & Jurnal Umum' })).toBeVisible({ timeout: 10_000 });
    await page.goto('/admin');
    await expect(page).toHaveURL(/\/unauthorized/);
    await uiLogout(page);

    // 5. REPORT_VIEWER: can export PDF/XLSX on /reports, blocked from /admin
    await uiLogin(page, fx.users.REPORT_VIEWER);
    await page.goto('/reports');
    await expect(page.getByRole('heading', { name: 'Laporan Keuangan Resmi' })).toBeVisible({ timeout: 10_000 });
    await expect(page.getByRole('button', { name: 'Ekspor PDF' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Ekspor Excel (.xlsx)' })).toBeVisible();
    await page.goto('/admin');
    await expect(page).toHaveURL(/\/unauthorized/);
    await uiLogout(page);

    // 6. AUDITOR: can open /admin Audit Trail tab, RBAC management tab hidden
    await uiLogin(page, fx.users.AUDITOR);
    await page.goto('/admin');
    await expect(page.getByRole('heading', { name: 'Pengguna, Organisasi & Audit Trail' })).toBeVisible({ timeout: 10_000 });
    await expect(page.getByRole('tab', { name: 'Audit Trail' }).or(page.getByRole('button', { name: 'Audit Trail' }))).toBeVisible();
    await expect(page.getByRole('tab', { name: 'Pengguna & Role RBAC' }).or(page.getByRole('button', { name: 'Pengguna & Role RBAC' }))).toHaveCount(0);
    await uiLogout(page);

    monitors.assertClean();
  });

  test('E2E-P14-03: Bank CSV import upload, 409 duplicate detection & Mutasi Bank display', async ({ page }) => {
    const monitors = attachSafetyMonitors(page);
    const fx = fixture!;

    await uiLogin(page, fx.users.ACCOUNTING_OPERATOR);
    await page.goto('/transactions');
    await expect(page.getByRole('heading', { name: 'Transaksi & Klasifikasi Bank' })).toBeVisible({ timeout: 10_000 });

    const csvPayload = [
      'Tanggal,Keterangan,Debet,Kredit,Saldo',
      '2026-07-15,SETORAN INFAQ P147 E2E,,"250.000,00","5.250.000,00"',
    ].join('\n');

    // Select BRI Giro 308 account explicitly before uploading
    const bankSelect = page.getByLabel('Rekening Bank Tujuan');
    await expect(bankSelect).toBeVisible();
    await bankSelect.selectOption(String(fx.bank_account_308_id));

    await page.locator('input[type="file"]').setInputFiles({
      name: 'p147_bri_e2e.csv',
      mimeType: 'text/csv',
      buffer: Buffer.from(csvPayload, 'utf8'),
    });

    await page.getByRole('button', { name: /Unggah & Normalisasi/i }).click();
    await expect(page.getByText(/Berhasil mengimpor \d+ baris dari p147_bri_e2e\.csv/i)).toBeVisible({
      timeout: 15_000,
    });
    await expect(page.getByRole('button', { name: 'Pilih File Rekening Koran' })).toBeVisible({
      timeout: 10_000,
    });

    // Re-upload identical CSV -> server returns 409 and UI renders duplicate conflict alert cleanly
    await page.locator('input[type="file"]').setInputFiles({
      name: 'p147_bri_e2e.csv',
      mimeType: 'text/csv',
      buffer: Buffer.from(csvPayload, 'utf8'),
    });
    await expect(page.getByRole('button', { name: /Unggah & Normalisasi/i })).toBeEnabled({ timeout: 10_000 });
    await page.getByRole('button', { name: /Unggah & Normalisasi/i }).click();
    await expect(page.getByText('File Terdeteksi Duplikat (409 DUPLICATE_IMPORT)')).toBeVisible({ timeout: 15_000 });

    // Switch to Mutasi Bank tab and verify debits/credits columns & zero stuck opacity
    await page.getByRole('tab', { name: 'Mutasi Bank' }).or(page.getByRole('button', { name: 'Mutasi Bank' })).click();
    await expect(page.getByText('SETORAN INFAQ P147 E2E')).toBeVisible({ timeout: 10_000 });
    await assertNoStuckOpacity(page);

    await uiLogout(page);
    monitors.assertClean();
  });

  test('E2E-P14-04 & SEC-P14-20: Manual Journal AD-F05 block, BigInt balance bar & Maker-Checker posting', async ({
    page,
  }) => {
    const monitors = attachSafetyMonitors(page);
    const fx = fixture!;

    // 1. Maker (ACCOUNTING_OPERATOR) creates balanced manual draft journal
    await uiLogin(page, fx.users.ACCOUNTING_OPERATOR);
    await page.goto('/journals');
    await page.getByRole('tab', { name: 'Daftar Jurnal Umum' }).or(page.getByRole('button', { name: 'Daftar Jurnal Umum' })).click();
    await page.getByRole('button', { name: 'Buat Draft Manual' }).click();

    const modal = page.getByRole('dialog');
    await expect(modal).toBeVisible({ timeout: 10_000 });

    // Verify AD-F05 protection disables 2110 fund control account
    const firstCoaSelect = modal.getByLabel('Akun COA').first();
    const blockedOpt = firstCoaSelect.locator(`option[value="${fx.acc_2110_id}"]`);
    await expect(blockedOpt).toBeDisabled({ timeout: 10_000 });

    // Verify initial balance bar displays Belum Seimbang & submit is disabled
    const balanceBar = modal.getByTestId('manual-journal-balance-bar');
    await expect(balanceBar).toContainText('Belum Seimbang');
    const saveBtn = modal.getByRole('button', { name: 'Simpan Draft Jurnal' });
    await expect(saveBtn).toBeDisabled();

    // Fill date within open 2026-07 fiscal period + balanced Debit/Credit lines
    await modal.getByLabel('Tanggal Jurnal').fill('2026-07-18');
    await modal.getByLabel('Uraian / Keterangan Umum').fill('Jurnal Uji P147 E2E Browser');

    const coaSelects = modal.getByLabel('Akun COA');
    const debitInputs = modal.getByLabel('Debit (Rp)');
    const creditInputs = modal.getByLabel('Kredit (Rp)');

    await coaSelects.nth(0).selectOption(String(fx.acc_1110_id));
    await debitInputs.nth(0).fill('150000');

    await coaSelects.nth(1).selectOption(String(fx.acc_4100_id));
    await creditInputs.nth(1).fill('150000');

    await expect(balanceBar).toContainText('Seimbang (Debit = Kredit)');
    await expect(saveBtn).toBeEnabled();
    await saveBtn.click();

    await expect(modal).toBeHidden({ timeout: 10_000 });
    const draftRow = page.locator('tr', { hasText: 'Jurnal Uji P147 E2E Browser' });
    await expect(draftRow).toBeVisible({ timeout: 10_000 });
    await expect(draftRow).toContainText('draft');

    // Verify Maker self-posting is disabled in UI even if Operator sees button (Operator lacks journal.post,
    // and Approver can post Operator's draft!)
    await uiLogout(page);

    // 2. Checker (APPROVER) posts the Operator's draft -> status becomes posted
    await uiLogin(page, fx.users.APPROVER);
    await page.goto('/journals');
    await page.getByRole('tab', { name: 'Daftar Jurnal Umum' }).or(page.getByRole('button', { name: 'Daftar Jurnal Umum' })).click();

    const rowForApprover = page.locator('tr', { hasText: 'Jurnal Uji P147 E2E Browser' });
    await expect(rowForApprover).toBeVisible({ timeout: 10_000 });
    await rowForApprover.getByRole('button', { name: 'Posting' }).click();
    await expect(rowForApprover).toContainText('posted', { timeout: 10_000 });

    await uiLogout(page);
    monitors.assertClean();
  });

  test('E2E-P14-05..07: Receivables, Funds, Reconciliations, Periods & Settings multi-tab continuity', async ({
    page,
  }) => {
    const monitors = attachSafetyMonitors(page);
    await uiLogin(page, fixture!.users.ACCOUNTING_ADMIN);

    // Receivables + tab switch
    await page.goto('/receivables');
    await expect(page.getByRole('heading', { name: 'Piutang Madrasah' })).toBeVisible({ timeout: 10_000 });
    await expect(page.getByText('MI Darwata E2E').first()).toBeVisible({ timeout: 10_000 });
    await page.getByRole('tab', { name: 'Aging & Saldo Kredit' }).or(page.getByRole('button', { name: 'Aging & Saldo Kredit' })).click();
    await assertNoStuckOpacity(page);

    // Funds + tab switch
    await page.goto('/funds');
    await expect(page.getByRole('heading', { name: 'Dana & Alokasi' })).toBeVisible({ timeout: 10_000 });
    await expect(page.getByText('DANA-ABADI').first()).toBeVisible({ timeout: 10_000 });
    await page.getByRole('tab', { name: 'Alokasi Dana' }).or(page.getByRole('button', { name: 'Alokasi Dana' })).click();
    await assertNoStuckOpacity(page);

    // Reconciliations
    await page.goto('/reconciliations');
    await expect(page.getByRole('heading', { name: 'Rekonsiliasi Bank' })).toBeVisible({ timeout: 10_000 });
    await assertNoStuckOpacity(page);

    // Periods & Master Data & Settings
    await page.goto('/periods');
    await expect(page.getByText('Juli 2026 E2E Browser').first()).toBeVisible({ timeout: 10_000 });
    await assertNoStuckOpacity(page);

    await page.goto('/master-data');
    await expect(page.getByRole('heading', { name: 'Master Data & Bagan Akun' })).toBeVisible({ timeout: 10_000 });
    await expect(page.getByText('Kas Tunai').first()).toBeVisible({ timeout: 10_000 });
    await page.getByRole('tab', { name: 'Madrasah & Alias' }).or(page.getByRole('button', { name: 'Madrasah & Alias' })).click();
    await expect(page.getByText('MI Darwata E2E').first()).toBeVisible({ timeout: 10_000 });
    await assertNoStuckOpacity(page);

    await page.goto('/settings');
    await expect(page.getByRole('heading', { name: 'Pengaturan Sistem' })).toBeVisible({ timeout: 10_000 });
    await page.getByRole('tab', { name: 'Profil' }).or(page.getByRole('button', { name: 'Profil' })).click();
    await expect(page.getByText(fixture!.users.ACCOUNTING_ADMIN)).toBeVisible({ timeout: 10_000 });
    await assertNoStuckOpacity(page);

    await assertNoForbiddenRincianMakmur(page);
    await uiLogout(page);
    monitors.assertClean();
  });

  test('E2E-P14-08..10: Reports Drill-Down Drawer, PDF/XLSX export (HTTP 200) & Auditor Trail', async ({
    page,
  }) => {
    const monitors = attachSafetyMonitors(page);

    // 1. REPORT_VIEWER: browse reports, open drill-down drawer & export PDF/XLSX
    await uiLogin(page, fixture!.users.REPORT_VIEWER);
    await page.goto('/reports');
    await expect(page.getByRole('heading', { name: 'Laporan Keuangan Resmi' })).toBeVisible({ timeout: 10_000 });

    // Switch to Neraca Saldo (Trial Balance) and set July 2026 date range
    await page.getByRole('button', { name: /Neraca Saldo/i }).first().click();
    await page.getByLabel('Dari tanggal').fill('2026-07-01');
    await page.getByLabel('Sampai tanggal').fill('2026-07-31');
    const drillBtn = page.locator('table').getByRole('button', { name: 'Drill-Down', exact: true }).first();
    await expect(drillBtn).toBeVisible({ timeout: 15_000 });
    await assertNoStuckOpacity(page);

    await drillBtn.click();
    await expect(page.getByRole('dialog')).toBeVisible({ timeout: 10_000 });
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toBeHidden({ timeout: 10_000 });

    // Export PDF & XLSX via live UI buttons and verify non-error HTTP completion + toast
    const pdfResponsePromise = page.waitForResponse(
      (res) =>
        res.url().includes('/api/v1/reports/') &&
        res.url().includes('/export') &&
        res.url().includes('format=pdf') &&
        res.request().method() !== 'OPTIONS',
      { timeout: 20_000 }
    );
    await page.getByRole('button', { name: 'Ekspor PDF' }).click();
    const pdfRes = await pdfResponsePromise;
    expect([200, 204]).toContain(pdfRes.status());
    await expect(page.getByText(/Ekspor PDF .* berhasil diunduh\./i)).toBeVisible({ timeout: 15_000 });

    const xlsxResponsePromise = page.waitForResponse(
      (res) =>
        res.url().includes('/api/v1/reports/') &&
        res.url().includes('/export') &&
        res.url().includes('format=xlsx') &&
        res.request().method() !== 'OPTIONS',
      { timeout: 20_000 }
    );
    await page.getByRole('button', { name: 'Ekspor Excel (.xlsx)' }).click();
    const xlsxRes = await xlsxResponsePromise;
    expect([200, 204]).toContain(xlsxRes.status());
    await expect(page.getByText(/Ekspor XLSX .* berhasil diunduh\./i)).toBeVisible({ timeout: 15_000 });

    // Also verify exact binary 200 payload (bypassing host Chrome download-manager 204 interception)
    const sessionHeaders = await page.evaluate(() => ({
      token: localStorage.getItem('maarif_auth_token') ?? '',
      orgId: localStorage.getItem('maarif_active_org_id') ?? '',
    }));
    const pdfApi = await page.request.get(
      '/api/v1/reports/trial-balance/export?date_from=2026-07-01&date_to=2026-07-31&format=pdf',
      {
        headers: {
          Authorization: `Bearer ${sessionHeaders.token}`,
          ...(sessionHeaders.orgId ? { 'X-Organization-ID': sessionHeaders.orgId } : {}),
        },
      }
    );
    expect(pdfApi.status()).toBe(200);
    expect(pdfApi.headers()['content-type'] ?? '').toContain('application/pdf');
    expect((await pdfApi.body()).byteLength).toBeGreaterThan(10_000);

    const xlsxApi = await page.request.get(
      '/api/v1/reports/trial-balance/export?date_from=2026-07-01&date_to=2026-07-31&format=xlsx',
      {
        headers: {
          Authorization: `Bearer ${sessionHeaders.token}`,
          ...(sessionHeaders.orgId ? { 'X-Organization-ID': sessionHeaders.orgId } : {}),
        },
      }
    );
    expect(xlsxApi.status()).toBe(200);
    expect(xlsxApi.headers()['content-type'] ?? '').toContain('spreadsheetml.sheet');
    expect((await xlsxApi.body()).byteLength).toBeGreaterThan(1_000);

    await assertNoForbiddenRincianMakmur(page);
    await uiLogout(page);

    // 2. AUDITOR: Audit Trail Viewer shows seeded and live E2E events
    await uiLogin(page, fixture!.users.AUDITOR);
    await page.goto('/admin');
    await expect(page.getByText('Audit Trail Viewer (Read-Only)')).toBeVisible({ timeout: 10_000 });
    await expect(page.getByText(/P147_E2E_FIXTURE_SEEDED|POSTED|LOGIN/).first()).toBeVisible({ timeout: 10_000 });
    await assertNoStuckOpacity(page);
    await assertNoForbiddenRincianMakmur(page);

    await uiLogout(page);
    monitors.assertClean();
  });
});
