// Replays the earlier screenshot run (5 pages x 3 sizes, back to back, realtime on) and records
// every API request, every 429 (URL, method, page, role, limit headers) and repeated identical
// GETs within one page load. Writes e2e-output/diag-requests.json.
import { writeFileSync, mkdirSync } from 'node:fs'
import { test } from '@playwright/test'
import { login } from '../e2e/helpers.js'

const RUN = [
  ['resident', ['/dashboard/recycling', '/dashboard/recycling/new', '/dashboard/recycling']],
  ['manager', ['/manage/recycling-counter']],
  ['admin', ['/admin/recycling']],
]
const SIZES = [[1440, 900], [820, 1180], [390, 844]]

test('replay the fast page run and record requests', async ({ browser }) => {
  test.setTimeout(600_000)
  const loads = []
  const tooMany = []
  for (const [role, pages] of RUN) {
    const s = await login(role)
    const ctx = await browser.newContext()
    await ctx.addInitScript(([session]) => (sessionStorage.setItem('ecocycle-session', JSON.stringify(session)), sessionStorage.setItem('ecocycle-splash-seen', '1')), [s])
    const page = await ctx.newPage()
    for (const path of pages) {
      for (const [w, h] of SIZES) {
        await page.setViewportSize({ width: w, height: h })
        const reqs = []
        const onReq = (r) => r.url().includes('/api/v1/') && reqs.push(`${r.method()} ${new URL(r.url()).pathname.replace('/api/v1', '')}${new URL(r.url()).search}`)
        const onRes = (r) => r.status() === 429 && tooMany.push({ role, page: path, size: `${w}x${h}`, url: r.url(), method: r.request().method(), limit: r.headers()['x-ratelimit-limit'], retryAfter: r.headers()['retry-after'], at: new Date().toISOString() })
        page.on('request', onReq)
        page.on('response', onRes)
        await page.goto(path)
        await page.waitForLoadState('networkidle').catch(() => {})
        await page.waitForTimeout(2500) // the earlier run waited ~3 s per page
        page.off('request', onReq)
        page.off('response', onRes)
        const counts = reqs.reduce((m, r) => ((m[r] = (m[r] ?? 0) + 1), m), {})
        loads.push({ role, path, size: `${w}x${h}`, requests: reqs.length, repeated: Object.fromEntries(Object.entries(counts).filter(([, n]) => n > 1)) })
      }
    }
    await ctx.close()
  }
  mkdirSync('e2e-output', { recursive: true })
  writeFileSync('e2e-output/diag-requests.json', JSON.stringify({ loads, tooMany }, null, 2))
  console.log(JSON.stringify({ totalRequests: loads.reduce((a, l) => a + l.requests, 0), tooMany }, null, 1))
  for (const l of loads) console.log(`${l.role.padEnd(9)} ${l.path.padEnd(28)} ${l.size.padEnd(9)} ${String(l.requests).padStart(3)} req  repeated: ${JSON.stringify(l.repeated)}`)
})
