// Part 1B: the 429 found in the STEP 18 page check. Its cause (measured with e2e-diag/rate-limit.spec.js):
// GET /admin/recycling/statistics, the page's own numbers, shared the 5-a-minute CSV export limit, so a
// few quick loads of /admin/recycling (each one sends it twice in development) were refused.
import { E2E_API, login, test, expect } from './helpers.js'

test('quick page loads never hit a rate limit', async ({ page, signIn }) => {
  await signIn('admin')
  const tooMany = []
  page.on('response', (r) => r.status() === 429 && tooMany.push(`${r.request().method()} ${r.url()}`))
  for (let i = 0; i < 4; i++) {
    await page.goto('/admin/recycling')
    await expect(page.getByText('Rejected rate')).toBeVisible()
  }
  expect(tooMany).toEqual([])
})

test('a real 429 on the CSV download shows a "please wait" message', async ({ page, signIn }) => {
  await signIn('admin')
  // Use up the real export limit (5 a minute) for this admin, straight against the e2e API.
  const { token } = await login('admin')
  for (let i = 0; i < 6; i++) await fetch(`${E2E_API}/admin/recycling/statistics?format=csv`, { headers: { Accept: 'text/csv', Authorization: `Bearer ${token}` } })
  await page.goto('/admin/recycling')
  await page.getByRole('button', { name: /CSV/ }).click()
  await expect(page.getByText('Too many downloads. Please wait a minute.')).toBeVisible()
})

test('a 429 on a page read shows a "please wait" message, not a broken page', async ({ page, signIn }) => {
  await signIn('admin')
  // The API no longer refuses this read, so its 429 is simulated here to check what the page shows.
  await page.route('**/admin/recycling/statistics*', (route) =>
    route.fulfill({ status: 429, contentType: 'application/json', headers: { 'Access-Control-Allow-Origin': '*' }, body: JSON.stringify({ message: 'Too Many Attempts.' }) }),
  )
  await page.goto('/admin/recycling')
  await expect(page.getByText('Too many attempts. Please wait a minute and try again.')).toBeVisible()
})
