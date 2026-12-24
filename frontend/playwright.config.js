// Browser tests for STEP 18 (recycling). They run against a SEPARATE API (docker-compose.e2e.yml:
// database ecocycle_e2e, its own storage) and a separate Vite server on :5174, never your normal data.
//
//   docker compose -p ecocycle-e2e -f ../docker-compose.e2e.yml up -d --build
//   npm run e2e
import { defineConfig, devices } from '@playwright/test'
import { existsSync, readdirSync } from 'node:fs'
import { join } from 'node:path'

// Use the Chromium already installed by Playwright (no browser download).
const cache = join(process.env.LOCALAPPDATA || join(process.env.HOME || '', '.cache'), 'ms-playwright')
const chromium = existsSync(cache) ? readdirSync(cache).find((d) => /^chromium-\d+$/.test(d)) : null
const executablePath = chromium ? join(cache, chromium, 'chrome-win64', 'chrome.exe') : undefined

export const E2E_API = process.env.E2E_API || 'http://127.0.0.1:8090/api/v1'
export const E2E_API_NOVISION = process.env.E2E_API_NOVISION || 'http://127.0.0.1:8091/api/v1'

const launch = executablePath && existsSync(executablePath) ? { executablePath } : {}

export default defineConfig({
  testDir: './e2e',
  outputDir: './e2e-output/results',
  // One worker: the tests share one database and follow one submission at a time.
  workers: 1,
  fullyParallel: false,
  timeout: 90_000,
  expect: { timeout: 15_000 },
  retries: 0,
  reporter: [['list'], ['html', { outputFolder: 'e2e-output/report', open: 'never' }], ['json', { outputFile: 'e2e-output/results.json' }]],
  use: {
    baseURL: 'http://localhost:5174',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    launchOptions: launch,
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 } } },
    { name: 'tablet', use: { ...devices['Desktop Chrome'], viewport: { width: 820, height: 1180 }, isMobile: false, hasTouch: true } },
    { name: 'phone', use: { ...devices['Desktop Chrome'], viewport: { width: 390, height: 844 }, hasTouch: true } },
  ],
  webServer: [
    {
      // VITE_REVERB_APP_KEY empty: no WebSocket (the e2e API logs broadcasts instead).
      command: 'npx vite --port 5174 --strictPort',
      url: 'http://localhost:5174',
      reuseExistingServer: false,
      env: { VITE_API_URL: E2E_API, VITE_REVERB_APP_KEY: '' },
      timeout: 120_000,
    },
    {
      command: 'npx vite --port 5175 --strictPort',
      url: 'http://localhost:5175',
      reuseExistingServer: false,
      env: { VITE_API_URL: E2E_API_NOVISION, VITE_REVERB_APP_KEY: '' },
      timeout: 120_000,
    },
  ],
})
