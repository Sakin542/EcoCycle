// Shared helpers for the STEP 18 browser tests. Everything talks to the SEPARATE e2e API and its
// database ecocycle_e2e (see docker-compose.e2e.yml); nothing here touches the normal "ecocycle" data.
import { test as base, expect } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { appendFileSync, existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { E2E_API, E2E_API_NOVISION } from '../playwright.config.js'

export const PASSWORD = process.env.E2E_PASSWORD || 'E2e-Only-Pass-2026!'
export const USERS = { resident: 'resident@ecocycle.test', resident2: 'resident2@ecocycle.test', resident3: 'resident3@ecocycle.test', manager: 'manager@ecocycle.test', admin: 'admin@ecocycle.test' }
export { E2E_API, E2E_API_NOVISION }

// One real login per role and API, kept in e2e-output/.sessions.json (e2e database only, outside git):
// Playwright starts a fresh worker after a failed test, and the login limit (5 a minute) must never be
// the reason a test fails. A stored token is reused only while the e2e API still accepts it.
const SESSIONS_FILE = 'e2e-output/.sessions.json'
const sessions = new Map(existsSync(SESSIONS_FILE) ? Object.entries(JSON.parse(readFileSync(SESSIONS_FILE, 'utf8'))) : [])
const checked = new Set()
export async function login(role, api = E2E_API) {
  const key = `${api}|${role}`
  if (sessions.has(key) && !checked.has(key)) {
    const ok = await fetch(`${api}/auth/user`, { headers: { Accept: 'application/json', Authorization: `Bearer ${sessions.get(key).token}` } }).then((r) => r.ok, () => false)
    if (ok) checked.add(key)
    else sessions.delete(key)
  }
  if (!sessions.has(key)) {
    const r = await fetch(`${api}/auth/login`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ email: USERS[role], password: PASSWORD }) })
    const body = await r.json()
    if (!r.ok) throw new Error(`login ${role} failed (${r.status}): ${body.message}`)
    sessions.set(key, { token: body.data.token, user: body.data.user })
    checked.add(key)
    mkdirSync('e2e-output', { recursive: true })
    writeFileSync(SESSIONS_FILE, JSON.stringify(Object.fromEntries(sessions)))
  }
  return sessions.get(key)
}

export async function call(role, method, path, body, api = E2E_API) {
  const { token } = await login(role, api)
  const r = await fetch(`${api}${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}` }, body: body ? JSON.stringify(body) : undefined })
  const json = await r.json().catch(() => ({}))
  return { status: r.status, ...json }
}

/** A day the sample center (Tejgaon, closed on Fridays) is open, from tomorrow on, in Dhaka time. */
export function nextOpenDay(offset = 1) {
  const now = new Date(Date.now() + 6 * 3600_000) // UTC+6
  for (let i = offset; i < offset + 8; i++) {
    const d = new Date(now.getTime() + i * 86_400_000)
    if (d.getUTCDay() !== 5) return d.toISOString().slice(0, 10)
  }
  throw new Error('no open day')
}

/** Read-only SQL on the e2e database (ecocycle_e2e only). */
export function sql(query) {
  const out = execFileSync('docker', ['exec', 'ecocycle-mysql', 'mysql', '-N', '-B', '-uroot', `-p${process.env.MYSQL_ROOT_PASSWORD || 'root123'}`, 'ecocycle_e2e', '-e', query], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] })
  return out.trim().split('\n').filter(Boolean).map((line) => line.split('\t'))
}

/** Cancels a resident's open submissions so the "5 open" limit never blocks a test. */
export async function clearOpen(role) {
  const r = await call(role, 'GET', '/recycling/submissions?per_page=50')
  for (const s of r.data ?? []) {
    if (s.cancellable) await call(role, 'POST', `/recycling/submissions/${s.id}/cancel`, { reason: 'e2e clean-up' })
    // Received ones can no longer be cancelled: the center completes them (grade A, weights as estimated).
    if (s.status === 'received') {
      await call('manager', 'POST', `/recycling-center/submissions/${s.id}/complete`, {
        confirm: true,
        items: s.items.map((i) => ({ id: i.id, waste_category_id: i.category.id, received_weight_kg: i.estimated_quantity ?? 1, accepted_weight_kg: i.estimated_quantity ?? 1, rejected_weight_kg: 0, grade: 'A' })),
      })
    }
  }
}

export async function centers() {
  const r = await call('manager', 'GET', '/recycling-center')
  return r.data
}

/** A submitted drop-off for Tejgaon with plastic + paper, made through the API. */
export async function submitted(role = 'resident2', extra = {}) {
  await clearOpen(role)
  const mats = (await call(role, 'GET', '/recycling/materials')).data.materials
  const id = (slug) => mats.find((m) => m.slug === slug).id
  const tejgaon = (await centers()).find((c) => c.registration_number === 'RC-DEV-0001')
  const r = await call(role, 'POST', '/recycling/submissions', {
    recycling_center_id: tejgaon.id, method: 'drop_off', planned_date: nextOpenDay(), submit: true,
    items: [{ waste_category_id: id('plastic'), estimated_quantity: 4, estimated_unit: 'kg' }, { waste_category_id: id('paper'), estimated_quantity: 2, estimated_unit: 'kg' }],
    ...extra,
  })
  if (r.status !== 201) throw new Error(`could not create a submission: ${r.status} ${r.message} ${JSON.stringify(r.errors ?? {})}`)
  return r.data
}

/**
 * Test fixture: signs in through the session the app reads, and records browser console errors,
 * failed requests (network errors and 5xx) and every 429 (URL, method, page, role).
 */
export const test = base.extend({
  signIn: async ({ page }, use, testInfo) => {
    const state = { role: null }
    const issues = { console: [], failed: [], tooMany: [] }
    page.on('console', (m) => m.type() === 'error' && !/Download the React DevTools/.test(m.text()) && issues.console.push(m.text()))
    page.on('pageerror', (e) => issues.console.push(`pageerror: ${e.message}`))
    // ERR_ABORTED is the browser cancelling a page's open requests when it navigates away: not a failure.
    page.on('requestfailed', (r) => r.failure()?.errorText !== 'net::ERR_ABORTED' && issues.failed.push(`${r.method()} ${r.url()} ${r.failure()?.errorText}`))
    page.on('response', (r) => {
      if (r.status() >= 500) issues.failed.push(`${r.status()} ${r.request().method()} ${r.url()}`)
      if (r.status() === 429) issues.tooMany.push({ url: r.url(), method: r.request().method(), page: page.url(), role: state.role, test: testInfo.title, project: testInfo.project.name, retryAfter: r.headers()['retry-after'] ?? null, limit: r.headers()['x-ratelimit-limit'] ?? null })
    })
    await use(async (role, api = E2E_API) => {
      state.role = role
      const s = await login(role, api)
      await page.addInitScript(([session]) => {
        sessionStorage.setItem('ecocycle-session', JSON.stringify(session))
        sessionStorage.setItem('ecocycle-splash-seen', '1')
      }, [s])
    })
    mkdirSync('e2e-output', { recursive: true })
    for (const t of issues.tooMany) appendFileSync('e2e-output/429.jsonl', JSON.stringify(t) + '\n')
    await testInfo.attach('browser-issues.json', { body: JSON.stringify(issues, null, 2), contentType: 'application/json' })
    // Expected 4xx (validation, wrong code) are fine; console errors from them are logged by the browser
    // as "Failed to load resource", so only real script errors and 5xx / network failures fail a test.
    const scriptErrors = issues.console.filter((t) => !/Failed to load resource: the server responded with a status of (4\d\d)/.test(t))
    expect.soft(scriptErrors, 'browser console errors').toEqual([])
    expect.soft(issues.failed, 'failed requests (network or 5xx)').toEqual([])
  },
})

export { expect }

/** Screenshot (outside git) and a check that nothing is wider than the screen. */
export async function snap(page, testInfo, name) {
  await page.waitForTimeout(400)
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
  await page.screenshot({ path: `e2e-output/screens/${testInfo.project.name}-${name}.png`, fullPage: true })
  expect.soft(overflow, `${name}: page wider than the ${testInfo.project.name} screen`).toBeLessThanOrEqual(1)
}
