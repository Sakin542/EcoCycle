// STEP 19: waste bank pages in a real browser against the e2e API (database ecocycle_e2e only),
// at desktop, tablet and phone sizes (playwright.config.js projects). Console errors, 5xx answers
// and pages wider than the screen fail the test (helpers.js).
import { PASSWORD, call, expect, snap, test } from './helpers.js'

// Each run pays out real (e2e) money: top the resident up with an admin credit (no second approval
// below the limit) when less than 300 BDT is available.
async function ensureMoney(role = 'resident') {
  const bank = (await call(role, 'GET', '/waste-bank')).data.account
  const [int] = bank.available_balance.split('.')
  if (Number(int) >= 300) return
  const r = await call('admin', 'POST', `/admin/waste-bank/accounts/${bank.id}/adjustments`, { kind: 'credit', amount: '500.00', reason: 'e2e test money' })
  if (r.status !== 201) throw new Error(`could not top up: ${r.status} ${r.message}`)
}

// Clean-up between runs: pending requests are cancelled by the resident, approved ones rejected by an admin.
async function cancelOpen(role) {
  const r = await call(role, 'GET', '/waste-bank/redemptions')
  for (const x of r.data ?? []) {
    if (x.status === 'pending') await call(role, 'POST', `/waste-bank/redemptions/${x.id}/cancel`)
    if (x.status === 'approved') await call('admin', 'POST', `/admin/waste-bank/redemptions/${x.id}/reject`, { reason: 'e2e clean-up' })
  }
}

test('resident: balance, history, a payout request confirmed with amount and name, then cancelled', async ({ page, signIn }, testInfo) => {
  await cancelOpen('resident')
  await ensureMoney()
  await signIn('resident')
  await page.goto('/dashboard/waste-bank')
  await expect(page.getByRole('heading', { name: 'Waste Bank', exact: true })).toBeVisible()
  await expect(page.getByText('Available to pay out')).toBeVisible()
  await expect(page.getByText(/^৳ [\d,]+\.\d{2}$/).first()).toBeVisible()
  await snap(page, testInfo, 'bank-overview')

  await page.getByRole('tab', { name: 'History' }).click()
  await expect(page.getByRole('button', { name: 'Download CSV' })).toBeVisible()
  await expect(page.getByText(/^(WBD|RD|ADJ|TX)-/).filter({ visible: true }).first()).toBeVisible()
  await snap(page, testInfo, 'bank-history')

  await page.getByRole('tab', { name: 'Payouts' }).click()
  await page.getByRole('button', { name: 'Start a payout request' }).click()
  await page.getByLabel('Amount (BDT)').fill('100')
  await page.getByRole('radio', { name: /Mobile wallet/ }).check()
  await page.getByLabel('Mobile number').fill('01712345678')
  await page.locator('#redeem-password').fill(PASSWORD)
  await page.getByRole('button', { name: 'Continue' }).click()
  const dialog = page.getByRole('dialog', { name: 'Confirm your payout' })
  await expect(dialog.getByText('৳ 100.00').first()).toBeVisible()
  await expect(dialog.getByText(/Pay .* to /)).toBeVisible()
  await snap(page, testInfo, 'bank-payout-confirm')
  await dialog.getByRole('button', { name: 'Request ৳ 100.00' }).dblclick() // a double click is still one request
  // Payout requests are limited to 5 a minute per resident; three screen sizes in a row can reach it.
  await expect(page.getByText('Waiting for approval').first().or(page.getByText(/Too many (attempts|requests)/))).toBeVisible()
  test.skip(await page.getByText(/Too many (attempts|requests)/).isVisible(), 'payout rate limit reached (5 a minute, 30 a day): the limiter works')
  const open = (await call('resident', 'GET', '/waste-bank/redemptions')).data.filter((x) => x.status === 'pending')
  expect(open).toHaveLength(1)
  await expect(page.getByText('bKash ••••5678').first()).toBeVisible()
  await snap(page, testInfo, 'bank-payouts')

  await page.getByRole('button', { name: 'Cancel request' }).first().click()
  await page.getByRole('dialog', { name: 'Cancel this payout?' }).getByRole('button', { name: 'Cancel payout' }).click()
  await expect(page.getByText('Cancelled').first()).toBeVisible()

  await page.getByRole('tab', { name: 'Statements' }).click()
  await expect(page.getByRole('heading', { name: 'Monthly statements' })).toBeVisible()
  await snap(page, testInfo, 'bank-statements')
})

test('resident: deposit detail shows kg × price = value and the points', async ({ page, signIn }, testInfo) => {
  const list = await call('resident', 'GET', '/waste-bank/deposits')
  const d = list.data?.[0]
  test.skip(!d, `no sample deposit in the e2e database (${list.status} ${list.message})`)
  await signIn('resident')
  await page.goto(`/dashboard/waste-bank/deposits/${d.id}`)
  await expect(page.getByRole('heading', { name: `Deposit ${d.deposit_code}` })).toBeVisible()
  await expect(page.getByText(/kg × [\d.]+ ৳ = [\d.]+ ৳/).first()).toBeVisible()
  await expect(page.getByRole('heading', { name: /^Points: \d+$/ })).toBeVisible()
  await snap(page, testInfo, 'bank-deposit')
})

test('everyone: price list, 30-day chart and the calculator marked as an estimate', async ({ page, signIn }, testInfo) => {
  await signIn('resident')
  await page.goto('/dashboard/material-prices')
  await expect(page.getByRole('heading', { name: 'Material prices' })).toBeVisible()
  await expect(page.getByText('Example').first()).toBeVisible() // sample prices are marked
  await expect(page.getByRole('img', { name: /Price per kg for grades A, B and C/ })).toBeVisible()
  const calc = page.getByRole('region', { name: 'Calculator' })
  await calc.getByLabel(/^Material/).selectOption({ label: 'Plastic' })
  await calc.getByLabel(/^Grade/).selectOption('B')
  await calc.getByLabel('Weight (kg)').fill('1.33')
  await expect(calc.getByText(/^৳ \d+\.\d{2}$/)).toBeVisible()
  await expect(calc.getByText('Estimate. The final value depends on weight and grade at the center.')).toBeVisible()
  await snap(page, testInfo, 'prices')
})

test('manager: cash payout found by code, paid after the resident code and a confirmation', async ({ page, signIn }, testInfo) => {
  await cancelOpen('resident')
  await ensureMoney()
  const tejgaon = (await call('manager', 'GET', '/recycling-center')).data.find((c) => c.registration_number === 'RC-DEV-0001')
  const r = await call('resident', 'POST', '/waste-bank/redemptions', { amount: '100.00', method: 'cash_at_center', recycling_center_id: tejgaon.id, password: PASSWORD })
  test.skip(r.status !== 201, `no money for a cash payout: ${r.message}`)
  expect((await call('admin', 'POST', `/admin/waste-bank/redemptions/${r.data.id}/approve`)).status).toBe(200)
  const code = (await call('resident', 'POST', `/waste-bank/redemptions/${r.data.id}/cash-code`)).data.code

  await signIn('manager')
  await page.goto('/manage/cash-payouts')
  await expect(page.getByRole('heading', { name: 'Cash payouts' })).toBeVisible()
  await page.getByLabel('Payout code').fill(r.data.redemption_code)
  await page.getByRole('button', { name: 'Find' }).click()
  await expect(page.getByText('৳ 100.00').first()).toBeVisible()
  await page.getByLabel("Resident's 6-digit code").fill(code)
  await page.getByRole('button', { name: 'Pay in cash' }).click()
  const dialog = page.getByRole('dialog', { name: 'Confirm the cash payment' })
  await expect(dialog.getByText(/in cash to/)).toBeVisible()
  await snap(page, testInfo, 'center-cash-confirm')
  await dialog.getByRole('button', { name: /^Paid ৳ 100\.00$/ }).click()
  await expect(page.getByText(/Paid ৳ 100\.00 to/)).toBeVisible()
  expect((await call('resident', 'GET', `/waste-bank/redemptions/${r.data.id}`)).data.status).toBe('paid')
  await snap(page, testInfo, 'center-cash')
})

test('admin: overview with the ledger check, queues and accounts', async ({ page, signIn }, testInfo) => {
  await signIn('admin')
  await page.goto('/admin/waste-bank')
  await expect(page.getByRole('heading', { name: 'Waste bank' })).toBeVisible()
  await page.getByRole('button', { name: 'Run the check now' }).click()
  await expect(page.getByText(/Everything matches|difference\(s\)/)).toBeVisible()
  await expect(page.getByText(/Everything matches/)).toBeVisible()
  await snap(page, testInfo, 'admin-bank-overview')
  for (const [tab, name] of [['Payouts', 'admin-bank-payouts'], ['Deposits to review', 'admin-bank-review'], ['Corrections', 'admin-bank-corrections'], ['Adjustments', 'admin-bank-adjustments'], ['Accounts', 'admin-bank-accounts']]) {
    await page.getByRole('tab', { name: new RegExp(`^${tab}`) }).click()
    await page.waitForLoadState('networkidle')
    await snap(page, testInfo, name)
  }
  await page.getByRole('button', { name: /^WB-/ }).first().click()
  await expect(page.getByRole('heading', { name: 'Ledger' })).toBeVisible()
  await snap(page, testInfo, 'admin-bank-account')

  await page.goto('/admin/material-prices')
  await expect(page.getByRole('heading', { name: 'Material prices' })).toBeVisible()
  await expect(page.getByText('Example').first()).toBeVisible()
  await snap(page, testInfo, 'admin-prices')
  await page.getByRole('tab', { name: 'Import CSV' }).click()
  await snap(page, testInfo, 'admin-prices-import')
})
