import { test } from '@playwright/test'
import { login } from '../e2e/helpers.js'

test('when are the repeated requests sent', async ({ browser }) => {
  const s = await login('manager')
  const ctx = await browser.newContext()
  await ctx.addInitScript(([session]) => (sessionStorage.setItem('ecocycle-session', JSON.stringify(session)), sessionStorage.setItem('ecocycle-splash-seen', '1')), [s])
  const page = await ctx.newPage()
  await page.goto('/manage/recycling-counter') // warm up Vite
  await page.waitForTimeout(3000)
  const t0 = Date.now()
  const log = []
  page.on('request', (r) => r.url().includes('/api/v1/') && log.push(`${String(Date.now() - t0).padStart(5)} ms  ${r.method()} ${new URL(r.url()).pathname.replace('/api/v1', '')}`))
  page.on('framenavigated', (f) => f === page.mainFrame() && log.push(`${String(Date.now() - t0).padStart(5)} ms  NAVIGATED ${f.url()}`))
  page.on('console', (m) => /vite|reload|hmr|diag/i.test(m.text()) && log.push(`${String(Date.now() - t0).padStart(5)} ms  console: ${m.text().slice(0, 100)}`))
  await page.reload()
  await page.waitForTimeout(6000)
  console.log(log.join('\n'))
})
