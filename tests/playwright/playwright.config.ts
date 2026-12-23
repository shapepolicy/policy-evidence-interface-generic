import { defineConfig, devices } from '@playwright/test';

const baseURL = process.env.PEI_BASE_URL || 'https://drupal-mcp-dev.ddev.site';
const basicUser = process.env.PEI_BASIC_AUTH_USER;
const basicPass = process.env.PEI_BASIC_AUTH_PASS;

export default defineConfig({
  testDir: './specs',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 45_000,
  expect: {
    timeout: 10_000,
  },
  reporter: [
    ['list'],
    ['html', { open: 'never' }],
  ],
  use: {
    baseURL,
    ignoreHTTPSErrors: true,
    ...(basicUser && basicPass
      ? { httpCredentials: { username: basicUser, password: basicPass } }
      : {}),
    screenshot: 'only-on-failure',
    trace: 'retain-on-failure',
    viewport: { width: 1280, height: 800 },
  },
  projects: [
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'] },
    },
  ],
});
