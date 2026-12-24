// Diagnostics (not part of `npm run e2e`): replays a fast page run with realtime ON, against the
// e2e API, and records every API request and every 429. `npm run e2e:diag`
import base, { E2E_API } from './playwright.config.js'

export default {
  ...base,
  testDir: './e2e-diag',
  projects: [{ name: 'diag', use: { ...base.projects[0].use } }],
  webServer: [{ command: 'npx vite --port 5176 --strictPort', url: 'http://localhost:5176', reuseExistingServer: false, env: { VITE_API_URL: E2E_API, ...(process.env.DIAG_NO_REALTIME ? { VITE_REVERB_APP_KEY: '' } : {}) }, timeout: 120_000 }],
  use: { ...base.use, baseURL: 'http://localhost:5176' },
  reporter: [['list']],
}
