// STEP 18, resident side, in a real browser against the e2e API.
import { call, clearOpen, expect, nextOpenDay, snap, submitted, test } from './helpers.js'

const photo = (name) => `e2e/fixtures/${name}`

test('wizard: two materials with photos, center and day, send, then edit', async ({ page, signIn }, testInfo) => {
  await clearOpen('resident')
  await signIn('resident')
  await page.goto('/dashboard/recycling/new')
  await expect(page.getByRole('heading', { name: 'Submit recyclables' })).toBeVisible()

  // Step 1: materials and photos.
  await page.getByLabel('Material 1').selectOption({ label: 'Plastic' })
  await page.getByLabel('Quantity').first().fill('4')
  await page.locator('input[type=file]').first().setInputFiles(photo('plastic.jpg'))
  await page.getByRole('button', { name: '+ Add another material' }).click()
  await page.getByLabel('Material 2').selectOption({ label: 'Paper' })
  await page.getByLabel('Quantity').nth(1).fill('2')
  await page.locator('input[type=file]').nth(1).setInputFiles(photo('paper.jpg'))
  await expect(page.getByText('plastic.jpg')).toBeVisible()
  await snap(page, testInfo, 'wizard-1-materials')
  await page.getByRole('button', { name: 'Next: center and day' }).click()

  // Step 2: center and day (suggestions from the saved address).
  await page.getByLabel('Day', { exact: true }).fill(nextOpenDay())
  const tejgaon = page.getByRole('radio', { name: /Tejgaon Green Recycling Centre/ })
  await expect(tejgaon).toBeVisible()
  await expect(page.getByText(/accepts all 2 materials/).first()).toBeVisible()
  await tejgaon.check()
  await snap(page, testInfo, 'wizard-2-center')
  await page.getByRole('button', { name: 'Next: check and send' }).click()

  // Step 3: check and send.
  await expect(page.getByText('1 photo(s)').first()).toBeVisible()
  await snap(page, testInfo, 'wizard-3-check')
  await page.getByRole('button', { name: 'Send to the center' }).click()
  await expect(page).toHaveURL(/\/dashboard\/recycling\/\d+$/)
  await expect(page.getByText(/^RS-\d{6}-[A-Z0-9]{5}$/)).toBeVisible()
  await expect(page.getByText(/^↗\s?Submitted$/).first()).toBeVisible()
  await expect(page.getByAltText('Photo of Plastic')).toBeVisible()
  await expect(page.getByAltText('Photo of Paper')).toBeVisible()
  await snap(page, testInfo, 'detail-submitted')

  // Edit before the center accepts.
  await page.getByRole('button', { name: 'Change', exact: true }).click()
  await page.getByLabel('Plastic (kg)').fill('5')
  await page.getByRole('button', { name: 'Save changes' }).click()
  await expect(page.getByText('You estimated 5 kg')).toBeVisible()
})

test('cancel a submission', async ({ page, signIn }, testInfo) => {
  const s = await submitted('resident3')
  await signIn('resident3')
  await page.goto(`/dashboard/recycling/${s.id}`)
  await page.getByRole('button', { name: 'Cancel submission' }).click()
  await page.getByLabel('Reason (optional)').fill('Plans changed')
  await page.getByRole('dialog').getByRole('button', { name: 'Cancel submission' }).click()
  await expect(page.getByText(/^⊘\s?Cancelled$/).first()).toBeVisible()
  await expect(page.getByText('Reason: Plans changed')).toBeVisible()
  await snap(page, testInfo, 'detail-cancelled')
  expect((await call('resident3', 'GET', `/recycling/submissions/${s.id}`)).data.status).toBe('cancelled')
})

test('history list, filters and the resident never sees AI grades', async ({ page, signIn }, testInfo) => {
  await signIn('resident')
  await page.goto('/dashboard/recycling')
  await expect(page.getByRole('heading', { name: 'My recycling' })).toBeVisible()
  await expect(page.getByText(/RS-/).first()).toBeVisible()
  await snap(page, testInfo, 'my-recycling')
  const body = await page.content()
  for (const secret of ['AI suggests', 'grade_probabilities', 'Not sure. Please grade']) expect(body).not.toContain(secret)
})
