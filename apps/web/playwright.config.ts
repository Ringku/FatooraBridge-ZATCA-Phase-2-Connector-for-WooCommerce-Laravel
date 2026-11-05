import { defineConfig, devices } from '@playwright/test'

/**
 * Browser tests against the real API and a production build of the dashboard.
 *
 * Locally, start the API (and a queue worker) yourself and point E2E_BASE_URL at the dashboard.
 * With E2E_START_SERVERS=1 (CI) Playwright starts `php artisan serve` and `vite preview` itself;
 * the API must then run with QUEUE_CONNECTION=sync so validation finishes within the request.
 */
const baseURL = process.env.E2E_BASE_URL ?? 'http://localhost:4173'
const apiURL = process.env.FATOORA_API_URL ?? 'http://127.0.0.1:8000'
const php = process.env.PHP_BINARY ?? 'php'

export default defineConfig({
  testDir: './e2e',
  timeout: 60_000,
  expect: { timeout: 15_000 },
  fullyParallel: false,
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['github'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL,
    locale: 'ar-SA',
    timezoneId: 'Asia/Riyadh',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [
    {
      name: 'chromium',
      // E2E_CHROME_CHANNEL=chrome uses the installed Google Chrome instead of Playwright's build.
      use: { ...devices['Desktop Chrome'], channel: process.env.E2E_CHROME_CHANNEL },
    },
  ],
  webServer: process.env.E2E_START_SERVERS
    ? [
        {
          command: `${php} artisan serve --host=127.0.0.1 --port=8000 --no-reload`,
          cwd: '../api',
          url: `${apiURL}/up`,
          timeout: 120_000,
          reuseExistingServer: false,
        },
        {
          command: 'npx vite preview --port 4173 --strictPort',
          url: baseURL,
          timeout: 120_000,
          reuseExistingServer: false,
          env: { FATOORA_API_URL: apiURL },
        },
      ]
    : undefined,
})
