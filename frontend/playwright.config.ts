import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: './tests/e2e',
  timeout: 90_000,
  expect: {
    timeout: 10_000,
  },
  fullyParallel: false,
  workers: 1,
  reporter: [['list']],
  outputDir: 'C:/Users/user/.gemini/antigravity/brain/3400d302-593c-485b-a5bb-0aec9bd724c7/pw-test-output',
  use: {
    baseURL: process.env.E2E_BASE_URL || 'http://127.0.0.1:5173',
    headless: true,
    trace: 'off',
    launchOptions: {
      executablePath:
        process.env.PW_EXECUTABLE_PATH ||
        'C:\\Users\\user\\AppData\\Local\\ms-playwright\\chromium-1234\\chrome-win64\\chrome.exe',
      args: ['--no-sandbox', '--disable-dev-shm-usage'],
    },
  },
});
