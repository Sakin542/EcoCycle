// STEP 20 (Part A): marketplace, organization checks and moderation in a real browser against the
// e2e API (database ecocycle_e2e only), at desktop, tablet and phone sizes. Console errors, 5xx
// answers and pages wider than the screen fail the test (helpers.js).
import { call, expect, snap, test } from './helpers.js'

const run = () => `${Date.now().toString(36)}`

// Several posts in a few minutes (three screen sizes in a row) send a post to a staff check by
// design ("many posts quickly"); staff release it with "Keep".
async function release(listing) {
  if (listing.status !== 'in_review') return
  const r = await call('admin', 'POST', `/admin/moderation/items/listing/${listing.id}/decide`, { action: 'keep', reason: 'e2e: checked' })
  if (r.status !== 200) throw new Error(`could not release: ${r.status} ${r.message}`)
}

test('resident posts a sell listing with a photo, finds it; a phone number sends it to a staff check', async ({ page, signIn }, testInfo) => {
  await signIn('resident')
  const title = `Sorted PET bottles ${testInfo.project.name} ${run()}`
  await page.goto('/dashboard/marketplace/new')
  await expect(page.getByRole('heading', { name: 'Post a listing' })).toBeVisible()
  await page.getByRole('combobox', { name: 'Material', exact: true }).selectOption({ label: 'Plastic' })
  await page.getByLabel('Grade (your estimate)').selectOption('B')
  await page.getByLabel('Title').fill(title)
  await page.getByLabel('Kg available').fill('42.5')
  await page.getByLabel('Price per kg (৳)').fill('30')
  await page.getByLabel('Division').selectOption('Dhaka')
  await page.getByLabel('District').selectOption('Dhaka')
  await page.locator('input[type=file]').setInputFiles('e2e/fixtures/plastic.jpg')
  await expect(page.getByRole('img', { name: 'New photo 1' })).toBeVisible()
  await snap(page, testInfo, 'mk-form')

  // A phone number sends the post to a staff check: it is saved but nobody else can see it.
  await page.getByLabel('Description (optional)').fill('Washed and pressed. Call me on 01712345678 for the best price')
  await page.getByRole('button', { name: 'Publish', exact: true }).click()
  await expect(page.getByRole('heading', { name: title })).toBeVisible()
  await expect(page.getByText('Being checked').first()).toBeVisible()
  await expect(page.getByText('Dhaka, Dhaka')).toBeVisible() // only the area: no exact point was given
  await snap(page, testInfo, 'mk-detail-own')
  const id = page.url().split('/').pop()
  expect((await call('resident2', 'GET', `/marketplace/listings/${id}`)).status).toBe(404)

  await page.goto('/dashboard/marketplace?tab=mine')
  await expect(page.getByRole('link', { name: title })).toBeVisible()
  await snap(page, testInfo, 'mk-mine')

  await page.goto('/dashboard/marketplace')
  await expect(page.getByRole('heading', { name: 'Recycling marketplace' })).toBeVisible()
  await page.getByRole('complementary', { name: 'Filters' }).getByLabel('Search').fill(title)
  await expect(page.getByRole('link', { name: new RegExp(title) }).or(page.getByText('No materials found'))).toBeVisible()
  await snap(page, testInfo, 'mk-browse')

  await call('resident', 'POST', `/marketplace/listings/${id}/remove`)
})

test('script text is blocked before anything is saved', async ({ page, signIn }, testInfo) => {
  await signIn('resident')
  await page.goto('/dashboard/marketplace/new')
  await page.getByRole('combobox', { name: 'Material', exact: true }).selectOption({ label: 'Paper' })
  await page.getByLabel('Title').fill('Old newspapers <script>alert(1)</script>')
  await page.getByLabel('Kg available').fill('10')
  await page.getByLabel('Division').selectOption('Dhaka')
  await page.getByLabel('District').selectOption('Dhaka')
  await page.locator('input[type=file]').setInputFiles('e2e/fixtures/paper.jpg')
  await page.getByRole('button', { name: 'Publish', exact: true }).click()
  await expect(page.getByText(/cannot be posted/).first()).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Post a listing' })).toBeVisible()
  await snap(page, testInfo, 'mk-form-blocked')
})

test('a verified center posts a buyer request; another resident sees it without the exact place', async ({ page, signIn }, testInfo) => {
  const mats = (await call('manager', 'GET', '/marketplace/materials')).data
  const paper = mats.find((m) => m.slug === 'paper')
  const title = `Buying clean cardboard ${testInfo.project.name} ${run()}`
  const r = await call('manager', 'POST', '/marketplace/listings', {
    kind: 'buy', recycling_center_id: 1, waste_category_id: paper.id, title, quantity_kg: '500', division: 'Dhaka', district: 'Dhaka', area: 'Tejgaon', publish: true,
  })
  expect(r.status, r.message).toBe(201)
  await release(r.data)
  await signIn('resident2')
  await page.goto(`/dashboard/marketplace/listings/${r.data.id}`)
  await expect(page.getByRole('heading', { name: title })).toBeVisible()
  await expect(page.getByText('Verified recycling center').first()).toBeVisible()
  await expect(page.getByText('Open to offers')).toBeVisible()
  await expect(page.getByRole('button', { name: /Report/ })).toBeVisible()
  await snap(page, testInfo, 'mk-buy-request')

  await page.getByRole('button', { name: /Report/ }).click()
  const dialog = page.getByRole('dialog', { name: 'Report this' })
  await dialog.getByLabel('Spam').check()
  await snap(page, testInfo, 'mk-report')
  await dialog.getByRole('button', { name: 'Send report' }).click()
  await expect(page.getByText(/Thank you|already reported/).first()).toBeVisible()
  await call('manager', 'POST', `/marketplace/listings/${r.data.id}/remove`)
})

test('apply as a recycler, then an admin approves it and the badge appears', async ({ page, signIn }, testInfo) => {
  const name = `Green Loop ${testInfo.project.name} ${run()}`
  await signIn('resident3')
  await page.goto('/dashboard/marketplace/organization')
  await expect(page.getByRole('heading', { name: 'My organization' })).toBeVisible()
  await page.getByRole('button', { name: /Apply (now|with a new organization)/ }).first().click()
  await page.getByLabel('Organization name').fill(name)
  await page.getByLabel('Licence or registration number').fill(`TL-${run()}`)
  await page.getByLabel('Paper').check()
  await page.locator('input[type=file]').setInputFiles('e2e/fixtures/paper.jpg')
  await snap(page, testInfo, 'org-apply')
  await page.getByRole('button', { name: 'Send application' }).click()
  await expect(page.getByText('An admin is checking your application.').first()).toBeVisible()
  await snap(page, testInfo, 'org-pending')

  await signIn('admin')
  await page.goto('/admin/marketplace')
  await expect(page.getByRole('heading', { name: 'Organization checks' })).toBeVisible()
  await page.getByRole('button', { name: new RegExp(name) }).click()
  await expect(page.getByRole('heading', { name })).toBeVisible()
  await expect(page.getByRole('link', { name: /\.(jpg|png|pdf)$/ }).first()).toBeVisible()
  await snap(page, testInfo, 'admin-verification')
  await page.getByRole('button', { name: 'Approve' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Approve' }).click()
  await expect(page.getByRole('button', { name: 'Withdraw verification' })).toBeVisible()

  const org = (await call('resident3', 'GET', '/organizations/verification')).data.find((o) => o.name === name)
  expect(org.verified).toBe(true)
  expect(org.badge).toBe('Verified recycler')
})

test('moderation: queue item with the reporter, a decision, the word test box and rule results', async ({ page, signIn }, testInfo) => {
  const mats = (await call('resident', 'GET', '/marketplace/materials')).data
  const glass = mats.find((m) => m.slug === 'glass')
  const listing = await call('manager', 'POST', '/marketplace/listings', {
    kind: 'buy', recycling_center_id: 1, waste_category_id: glass.id, title: `Glass bottles wanted ${testInfo.project.name} ${run()}`, quantity_kg: '80', division: 'Dhaka', district: 'Dhaka', publish: true,
  })
  expect(listing.status, listing.message).toBe(201)
  await release(listing.data)
  const rep = await call('resident', 'POST', '/marketplace/reports', { type: 'listing', id: listing.data.id, reason: 'fake', detail: 'e2e report' })
  expect([201, 200]).toContain(rep.status)

  await signIn('admin')
  await page.goto('/admin/moderation')
  await expect(page.getByRole('heading', { name: 'Moderation' })).toBeVisible()
  await page.getByRole('button', { name: new RegExp(listing.data.title) }).click()
  await expect(page.getByText(/Reported by/).first()).toBeVisible()
  await snap(page, testInfo, 'mod-item')
  await page.getByRole('button', { name: 'Keep (no problem)' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByRole('textbox').fill('Checked, the request is real.')
  await dialog.getByRole('button', { name: 'Save decision' }).click()
  await expect(page.getByText('Decision saved. The owner was told.')).toBeVisible()

  await page.getByRole('tab', { name: 'Automatic text check' }).click()
  await expect(page.getByRole('heading', { name: 'Word lists' })).toBeVisible()
  const box = page.getByRole('textbox', { name: 'Text', exact: true })
  await box.fill('Send the bkash payment to 01712345678')
  await page.getByRole('button', { name: 'Check', exact: true }).click()
  await expect(page.getByText('Sent to review').first()).toBeVisible()
  await box.fill('Nice paper <script>alert(1)</script>')
  await page.getByRole('button', { name: 'Check', exact: true }).click()
  await expect(page.getByLabel('Try a text').getByText('Blocked').first()).toBeVisible()
  await snap(page, testInfo, 'mod-words')

  await page.getByRole('tab', { name: 'Rule results' }).click()
  await expect(page.getByText('Automatic text check (rules and word lists)')).toBeVisible()
  await snap(page, testInfo, 'mod-rules')
  await call('manager', 'POST', `/marketplace/listings/${listing.data.id}/remove`)
})
