import { mkdirSync } from 'node:fs';
import { expect, test, type Page } from '@playwright/test';

const SCREENSHOT_DIR = process.env.PW_SCREENSHOT_DIR || 'test-results/qa-screenshots';
mkdirSync(SCREENSHOT_DIR, { recursive: true });

async function uiLogin(page: Page, email: string, password = 'password123') {
  await page.goto('/login');
  await page.waitForLoadState('networkidle');
  await page.getByLabel(/Email/i).fill(email);
  await page.getByRole('textbox', { name: /Kata Sandi|Password/i }).fill(password);
  await page.getByRole('button', { name: /Masuk/i }).click();
  await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 15_000 });
  await page.waitForLoadState('networkidle');
}

async function uiLogout(page: Page) {
  await page.evaluate(() => {
    localStorage.clear();
  });
}

async function assertNoStuckOpacity(page: Page, contextLabel: string) {
  await expect(async () => {
    const invisibleCount = await page.evaluate(() => {
      const els = Array.from(
        document.querySelectorAll<HTMLElement>(
          '#main-content .maarif-card, #main-content [data-animate="card"], #main-content [data-animate="tile"], #main-content .maarif-table tbody tr'
        )
      );
      return els.filter((el) => parseFloat(getComputedStyle(el).opacity) < 0.99).length;
    });
    expect(invisibleCount, `Elements stuck at opacity < 1 on ${contextLabel}`).toBe(0);
  }).toPass({ timeout: 6_000 });
}

test.describe('Phase 12 Live End-to-End Integration, RBAC 7 Role & Visual QA', () => {
  test('Full 10-module navigation, Theme/CommandFinder, AD-F05 & BigInt balance, Responsive 1280/768/390/320 & reduced motion', async ({
    page,
  }) => {
    test.setTimeout(240_000);
    const consoleErrors: string[] = [];
    const pageErrors: string[] = [];
    const serverErrors: string[] = [];

    page.on('console', (msg) => {
      if (msg.type() === 'error') {
        consoleErrors.push(msg.text());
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

    // 0. Capture Login screen (Embrix .signin Dark Default) before login
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.goto('/login');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await page.screenshot({ path: `${SCREENSHOT_DIR}/login-dark-1280.png`, fullPage: false });

    await uiLogin(page, 'admin@maarif-cilacap.org');

    // 1. Dashboard render & screenshot (wait for live KPI data + heading reveal)
    await expect(page).toHaveURL(/\/dashboard/);
    await expect(page.getByRole('heading', { name: /Dashboard/i })).toBeVisible();
    await expect(page.getByText('Total Kas & Bank (GL 11xx)')).toBeVisible({ timeout: 15_000 });
    await page.waitForTimeout(1450);
    await page.screenshot({ path: `${SCREENSHOT_DIR}/dashboard-desktop-1280.png`, fullPage: false });

    // Scroll to Wallet 2x2 Grid & CashFlowChart (.fb) + test bar interaction
    const walletHeading = page.getByRole('heading', { name: /Posisi Rekening Kas/i });
    await walletHeading.scrollIntoViewIfNeeded();
    const chartBar = page.locator('.fb-col').nth(1);
    if ((await chartBar.count()) > 0) {
      await chartBar.hover();
      await chartBar.click();
      await expect(page.locator('.fb-col').nth(1)).toBeVisible();
    }
    await page.waitForTimeout(500);
    await page.screenshot({ path: `${SCREENSHOT_DIR}/dashboard-wallets-chart-1280.png`, fullPage: false });
    await page.evaluate(() => window.scrollTo({ top: 0 }));

    // Check theme toggle (Embrix Dark Default -> Light -> Dark), wait >1200ms ripple
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    const themeBtn = page.getByRole('button', { name: /Tampilan/i });
    await themeBtn.click();
    await page.getByRole('button', { name: /^Light$/i }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
    await page.keyboard.press('Escape');
    await page.waitForTimeout(1350);
    await page.screenshot({ path: `${SCREENSHOT_DIR}/dashboard-light-1280.png`, fullPage: false });

    await themeBtn.click();
    await page.getByRole('button', { name: /^Dark/i }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await page.keyboard.press('Escape');
    await page.waitForTimeout(1350);

    // CommandFinder (Ctrl+K) + Pengaturan shortcut check
    const finderBtn = page.getByRole('button', { name: /Cari|Command/i }).first();
    await finderBtn.click();
    await page.waitForTimeout(350);
    await expect(page.locator('dialog[open]')).toContainText('Pengaturan');
    await page.screenshot({ path: `${SCREENSHOT_DIR}/finder-dark-1280.png`, fullPage: false });
    await page.keyboard.press('Escape');

    // Full /settings interactive verification (Appearance + Preview + Reset + Profile + System Prefs)
    await page.goto('/settings');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(450);
    await page.screenshot({ path: `${SCREENSHOT_DIR}/settings-appearance-dark-1280.png`, fullPage: false });

    // Exercise Palette presets, Background tint, Glow, Roundness, Focus ring, Style, Density, Text size, Motion
    await page.getByRole('button', { name: /Lagoon/i }).click();
    await page.getByRole('radio', { name: /Sand/i }).click();
    await page.getByRole('radio', { name: /Glass/i }).click();
    await page.getByRole('radio', { name: /Compact/i }).click();
    await page.getByRole('radio', { name: /^XL$/i }).click();
    await page.getByRole('radio', { name: /Calm/i }).click();

    await page.locator('#ap-glow').fill('20');
    await page.locator('#ap-glow').dispatchEvent('input');
    await page.locator('#ap-glow').dispatchEvent('change');
    await page.locator('#ap-roundness').fill('8');
    await page.locator('#ap-roundness').dispatchEvent('input');
    await page.locator('#ap-roundness').dispatchEvent('change');
    await page.locator('#ap-ring').fill('4');
    await page.locator('#ap-ring').dispatchEvent('input');
    await page.locator('#ap-ring').dispatchEvent('change');

    await expect(page.locator('html')).toHaveAttribute('data-surface', 'glass');
    await expect(page.locator('html')).toHaveAttribute('data-density', 'compact');
    await expect(page.locator('html')).toHaveAttribute('data-motion', 'calm');

    // Trigger live WCAG low-contrast warning
    await page.locator('#ap-primary').fill('#1f1e1d');
    await expect(page.locator('#ap-primary-warn')).toBeVisible();

    // Reset back to Embrix defaults via ConfirmDialog
    await page.evaluate(() => window.scrollTo(0, 620));
    await page.waitForTimeout(250);
    await page.getByRole('button', { name: /Reset/i }).click();
    await page.locator('dialog[open]').getByRole('button', { name: /^Reset$/i }).click();
    await expect(page.locator('html')).toHaveAttribute('data-surface', 'solid');
    await expect(page.locator('html')).toHaveAttribute('data-density', 'comfortable');
    await expect(page.locator('html')).toHaveAttribute('data-motion', 'full');
    await page.screenshot({ path: `${SCREENSHOT_DIR}/settings-appearance-bottom-dark-1280.png`, fullPage: false });

    await page.evaluate(() => window.scrollTo(0, 0));
    await page.getByRole('tab', { name: /^Profil$/i }).click();
    await expect(page.getByText('Ringkasan Hak Akses RBAC')).toBeVisible();
    await page.waitForTimeout(300);
    await page.screenshot({ path: `${SCREENSHOT_DIR}/settings-profile-dark-1280.png`, fullPage: false });

    await page.getByRole('tab', { name: /Preferensi Sistem/i }).click();
    await expect(page.getByText('Halaman Awal Setelah Login')).toBeVisible();
    await page.getByRole('tab', { name: /^Tampilan$/i }).click();
    await page.getByRole('radio', { name: /Light/i }).click();
    await page.waitForTimeout(450);
    await page.screenshot({ path: `${SCREENSHOT_DIR}/settings-appearance-light-1280.png`, fullPage: false });
    await page.getByRole('radio', { name: /Dark/i }).click();

    // Transactions, Journals, Receivables, Funds, Reconciliations, Reports, Settings sub-tab motion & opacity:1 check
    await page.goto('/transactions');
    await page.waitForLoadState('networkidle');
    await assertNoStuckOpacity(page, '/transactions#import');
    const mutasiTab = page.getByRole('button', { name: /Mutasi Bank/i });
    if ((await mutasiTab.count()) > 0) {
      await mutasiTab.click();
      await page.waitForLoadState('networkidle');
      await assertNoStuckOpacity(page, '/transactions#mutations');
      await page.screenshot({ path: `${SCREENSHOT_DIR}/transactions-dark-1280.png`, fullPage: false });
      const firstRow = page.locator('tbody tr.is-interactive').first();
      if ((await firstRow.count()) > 0) {
        await firstRow.click();
        await page.waitForTimeout(450);
        await page.screenshot({ path: `${SCREENSHOT_DIR}/transactions-drawer-dark-1280.png`, fullPage: false });
        await page.keyboard.press('Escape');
      }
    }

    await page.goto('/receivables');
    await page.waitForLoadState('networkidle');
    await page.getByRole('button', { name: /Aging & Saldo Kredit/i }).click();
    await page.waitForLoadState('networkidle');
    await assertNoStuckOpacity(page, '/receivables#aging');
    await page.screenshot({ path: `${SCREENSHOT_DIR}/receivables-aging-dark-1280.png`, fullPage: false });

    await page.goto('/funds');
    await page.waitForLoadState('networkidle');
    await assertNoStuckOpacity(page, '/funds#master');
    await page.getByRole('button', { name: /Alokasi Dana/i }).click();
    await page.waitForLoadState('networkidle');
    await assertNoStuckOpacity(page, '/funds#allocations');

    await page.goto('/reconciliations');
    await page.waitForLoadState('networkidle');
    await assertNoStuckOpacity(page, '/reconciliations');

    // 2. Navigate all 10 routes cleanly & verify zero RINCIAN MAKMUR text and zero stuck opacity:0
    const routesToCheck = [
      '/dashboard',
      '/transactions',
      '/journals',
      '/receivables',
      '/funds',
      '/reconciliations',
      '/reports',
      '/master-data',
      '/periods',
      '/admin',
      '/settings',
    ];

    for (const routePath of routesToCheck) {
      await page.goto(routePath);
      await page.waitForLoadState('networkidle');
      await expect(page).not.toHaveURL(/\/(unauthorized|login|not-found)/);
      const bodyText = await page.locator('body').innerText();
      expect(bodyText.toUpperCase()).not.toContain('RINCIAN MAKMUR');

      const hasHorizontalOverflow = await page.evaluate(
        () => document.documentElement.scrollWidth > window.innerWidth + 1
      );
      expect(hasHorizontalOverflow, `Overflow at 1280px on ${routePath}`).toBe(false);
    }

    // 3. Verify /journals sub-tab swap + AD-F05 & BigInt Balance Bar
    await page.goto('/journals');
    await page.waitForLoadState('networkidle');
    await page.getByRole('button', { name: /Daftar Jurnal Umum/i }).click();
    await assertNoStuckOpacity(page, '/journals#ledger');
    await page.getByRole('button', { name: /Buat Draft Manual/i }).click();
    const balanceBar = page.getByTestId('manual-journal-balance-bar');
    await expect(balanceBar).toContainText('Belum Seimbang');
    const moneyInputs = page.locator('dialog[open] input[inputmode="decimal"]');
    await moneyInputs.nth(0).fill('1250000.50');
    await moneyInputs.nth(3).fill('1250000.50');
    await expect(balanceBar).toContainText('Seimbang (Debit = Kredit)');
    await expect(page.locator('dialog[open]')).toContainText('AD-F05');
    await page.screenshot({ path: `${SCREENSHOT_DIR}/journals-modal-1280.png`, fullPage: false });
    await page.keyboard.press('Escape');

    // 4. Verify /reports 12 official report catalog + export button visibility
    await page.goto('/reports');
    await page.waitForLoadState('networkidle');
    await expect(page.getByRole('button', { name: /Ekspor PDF/i })).toBeVisible();
    await expect(page.getByRole('button', { name: /Neraca Saldo/i })).toBeVisible();
    await expect(page.getByRole('button', { name: /Rincian Kas Riil/i })).toBeVisible();

    // 5. Verify /admin Pengguna & Audit Trail tabs
    await page.goto('/admin');
    await page.waitForLoadState('networkidle');
    await expect(page.getByRole('button', { name: /Audit Trail/i })).toBeVisible();
    await page.getByRole('button', { name: /Audit Trail/i }).click();
    await page.waitForLoadState('networkidle');

    // 6. Responsive checks at Tablet 768px, Mobile 390px, Small Mobile 320px + reduced motion
    await page.setViewportSize({ width: 768, height: 900 });
    await page.goto('/reports');
    await page.waitForLoadState('networkidle');
    expect(
      await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)
    ).toBe(false);
    await page.screenshot({ path: `${SCREENSHOT_DIR}/reports-tablet-768.png`, fullPage: false });

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    expect(
      await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)
    ).toBe(false);
    await page.screenshot({ path: `${SCREENSHOT_DIR}/dashboard-mobile-390.png`, fullPage: false });

    await page.setViewportSize({ width: 320, height: 700 });
    await page.waitForTimeout(350);
    expect(
      await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)
    ).toBe(false);
    await page.screenshot({ path: `${SCREENSHOT_DIR}/dashboard-mobile-320.png`, fullPage: false });

    // Also verify mobile drawer + Dashboard 768px screenshot
    await page.setViewportSize({ width: 768, height: 900 });
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(450);
    await page.screenshot({ path: `${SCREENSHOT_DIR}/dashboard-tablet-768.png`, fullPage: false });

    // 7. Reduced motion check
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    await page.getByRole('button', { name: /Cari|Command/i }).first().click();
    await page.keyboard.press('Escape');

    expect(consoleErrors, 'Zero console errors expected').toEqual([]);
    expect(pageErrors, 'Zero uncaught page errors expected').toEqual([]);
    expect(serverErrors, 'Zero HTTP 5xx expected').toEqual([]);

    await uiLogout(page);
  });

  const rbacCases: Array<{
    role: string;
    email: string;
    allowedUrl: RegExp;
    allowedPath: string;
    blockedPath?: string;
    assertFn?: (page: Page) => Promise<void>;
  }> = [
    {
      role: 'SUPER_ADMIN',
      email: 'superadmin@maarif.org',
      allowedPath: '/admin',
      allowedUrl: /\/admin/,
    },
    {
      role: 'ACCOUNTING_ADMIN',
      email: 'admin@maarif-cilacap.org',
      allowedPath: '/periods',
      allowedUrl: /\/periods/,
    },
    {
      role: 'ACCOUNTING_OPERATOR',
      email: 'operator@maarif-cilacap.org',
      allowedPath: '/reports',
      allowedUrl: /\/reports/,
      blockedPath: '/admin',
      assertFn: async (p) => {
        await expect(p.getByRole('button', { name: /Ekspor PDF/i })).toHaveCount(0);
      },
    },
    {
      role: 'RECONCILER',
      email: 'reconciler@maarif-cilacap.org',
      allowedPath: '/reconciliations',
      allowedUrl: /\/reconciliations/,
      blockedPath: '/receivables',
    },
    {
      role: 'APPROVER',
      email: 'approver@maarif-cilacap.org',
      allowedPath: '/journals',
      allowedUrl: /\/journals/,
      blockedPath: '/admin',
    },
    {
      role: 'AUDITOR',
      email: 'auditor@maarif-cilacap.org',
      allowedPath: '/admin',
      allowedUrl: /\/admin/,
      assertFn: async (p) => {
        await expect(p.getByRole('button', { name: /Audit Trail/i })).toBeVisible();
        await expect(p.getByRole('button', { name: /Pengguna & Role RBAC/i })).toHaveCount(0);
      },
    },
    {
      role: 'REPORT_VIEWER',
      email: 'viewer-e2e@maarif-cilacap.org',
      allowedPath: '/reports',
      allowedUrl: /\/reports/,
      blockedPath: '/admin',
      assertFn: async (p) => {
        await expect(p.getByRole('button', { name: /Ekspor PDF/i })).toBeVisible();
      },
    },
  ];

  for (const tc of rbacCases) {
    test(`RBAC Live Browser Verification: ${tc.role}`, async ({ page }) => {
      await page.setViewportSize({ width: 1280, height: 800 });
      await uiLogin(page, tc.email);
      await page.goto(tc.allowedPath);
      await page.waitForLoadState('networkidle');
      await expect(page).toHaveURL(tc.allowedUrl);
      if (tc.assertFn) {
        await tc.assertFn(page);
      }
      if (tc.blockedPath) {
        await page.goto(tc.blockedPath);
        await page.waitForURL(/\/unauthorized/, { timeout: 15_000 });
      }
      await uiLogout(page);
    });
  }
});
