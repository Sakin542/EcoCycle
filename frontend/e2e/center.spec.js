// STEP 18, center side (the counter), in a real browser against the e2e API.
import { randomBytes } from 'node:crypto'
import { mkdirSync, writeFileSync } from 'node:fs'
import { E2E_API_NOVISION, call, expect, snap, sql, submitted, test } from './helpers.js'

const photo = (name) => `e2e/fixtures/${name}`

async function openByCode(page, code) {
  await page.goto('/manage/recycling-counter')
  await page.getByLabel('Submission code').fill(code)
  await page.getByRole('button', { name: 'Find', exact: true }).click()
  await expect(page.getByRole('heading', { name: code }).or(page.getByText(code, { exact: true }).last())).toBeVisible()
}

/** Weigh row n of the counter: received and rejected kg, then a grade (and reason). */
async function weigh(page, n, received, rejected, grade, reason) {
  await page.getByLabel('Received kg').nth(n).fill(String(received))
  await page.getByLabel('Rejected kg').nth(n).fill(String(rejected))
  await page.getByRole('radiogroup').nth(n).getByRole('radio', { name: new RegExp(`^${grade === 'rejected' ? 'Rejected' : `Grade ${grade}`} `) }).click()
  if (reason) await page.getByLabel('Reason').nth(0).selectOption(reason)
}

test('find by code, accept, receive, weigh, photo, grade, complete once (double click)', async ({ page, signIn }, testInfo) => {
  const s = await submitted('resident2')
  await signIn('manager')
  await openByCode(page, s.submission_code)
  await page.getByRole('button', { name: '✓ Accept' }).click()
  await expect(page.getByText(/^✓\s?Accepted by the center$/).first()).toBeVisible()
  await page.getByRole('button', { name: '↓ Receive now' }).click()
  await expect(page.getByText(/^↓\s?Received at the center$/).first()).toBeVisible()

  // A center photo: the real vision service checks it (queue is sync in e2e); grading is off.
  await page.locator('input[type=file][capture=environment]').first().setInputFiles(photo('plastic.jpg'))
  await expect(page.getByText(/Photo added/)).toBeVisible()
  await expect(page.getByText('No AI grade yet. Please grade by hand.').first()).toBeVisible()
  await snap(page, testInfo, 'counter-received')

  // Rejected more than received: shown at once, and the server refuses it.
  await weigh(page, 0, 4, 5, 'A')
  await expect(page.getByText('Rejected is more than received.')).toBeVisible()
  await page.getByRole('button', { name: '★ Complete' }).click()
  await expect(page.getByRole('alert').or(page.getByText(/cannot be negative|must equal received/)).first()).toBeVisible()

  // Grade C without a reason: refused with a clear message.
  await weigh(page, 0, 4, 0, 'A')
  await weigh(page, 1, 2.2, 0.4, 'C')
  await page.getByRole('button', { name: '★ Complete' }).click()
  await expect(page.getByText(/needs a reason/)).toBeVisible()

  // Fix it, then double-click Complete: exactly one record and one ledger row per material.
  await page.getByLabel('Reason').first().selectOption('dirty')
  await page.getByRole('button', { name: '★ Complete' }).dblclick()
  await expect(page.getByText(/^★\s?Completed$/).first()).toBeVisible()
  await snap(page, testInfo, 'counter-completed')
  const id = s.id
  const [[records]] = sql(`SELECT COUNT(*) FROM recycling_transactions t JOIN recycling_submission_items i ON i.id = t.recycling_submission_item_id WHERE i.recycling_submission_id = ${id}`)
  const [[ledger]] = sql(`SELECT COUNT(*) FROM waste_transactions w JOIN recycling_submission_items i ON i.id = w.recycling_submission_item_id WHERE i.recycling_submission_id = ${id}`)
  const [[done]] = sql(`SELECT COUNT(*) FROM recycling_submission_histories WHERE recycling_submission_id = ${id} AND new_status = 'completed'`)
  expect([records, ledger, done]).toEqual(['2', '2', '1'])
})

test('reject a submission with a reason', async ({ page, signIn }, testInfo) => {
  const s = await submitted('resident3')
  await signIn('manager')
  await openByCode(page, s.submission_code)
  await page.getByRole('button', { name: '✕ Reject' }).click()
  await page.getByLabel('Reason (the resident sees it)').fill('Too wet to accept today')
  await page.getByRole('dialog').getByRole('button', { name: 'Reject' }).click()
  await expect(page.getByText(/^✕\s?Rejected$/).first()).toBeVisible()
  await snap(page, testInfo, 'counter-rejected')
  expect((await call('resident3', 'GET', `/recycling/submissions/${s.id}`)).data.reason).toBe('Too wet to accept today')
})

test('a wrong code says so', async ({ page, signIn }) => {
  await signIn('manager')
  await page.goto('/manage/recycling-counter')
  await page.getByLabel('Submission code').fill('RS-000000-NOPE1')
  await page.getByRole('button', { name: 'Find', exact: true }).click()
  await expect(page.getByRole('alert')).toHaveText('No submission with this code for your center.')
})

test('a photo that is too large is refused clearly', async ({ page, signIn }, testInfo) => {
  const s = await submitted('resident2')
  await signIn('manager')
  await openByCode(page, s.submission_code)
  await page.getByRole('button', { name: '↓ Receive now' }).click()
  await expect(page.getByText(/^↓\s?Received at the center$/).first()).toBeVisible()
  mkdirSync('e2e-output', { recursive: true })
  const big = `e2e-output/too-large-${testInfo.project.name}.jpg`
  writeFileSync(big, Buffer.concat([Buffer.from([0xff, 0xd8, 0xff, 0xe0]), randomBytes(6 * 1024 * 1024)]))
  await page.locator('input[type=file][capture=environment]').first().setInputFiles(big)
  await expect(page.getByText(/must not be greater than 5120 kilobytes|5120 KB or smaller|use a file of 5 MB or less/)).toBeVisible()
})

test('vision service switched off: photo and grading still work', async ({ page, signIn }, testInfo) => {
  // The second e2e API has VISION_URL empty; its own frontend runs on :5175.
  const s = await submitted('resident3', {})
  await signIn('manager', E2E_API_NOVISION)
  await page.goto('http://localhost:5175/manage/recycling-counter')
  await page.getByLabel('Submission code').fill(s.submission_code)
  await page.getByRole('button', { name: 'Find', exact: true }).click()
  await page.getByRole('button', { name: '↓ Receive now' }).click()
  await page.locator('input[type=file][capture=environment]').first().setInputFiles(photo('plastic.jpg'))
  await expect(page.getByText(/Photo added/)).toBeVisible()
  await expect(page.getByText('AI check is not available.').first()).toBeVisible()
  await weigh(page, 0, 4, 0, 'A')
  await weigh(page, 1, 2, 0, 'B')
  await page.getByRole('button', { name: '★ Complete' }).click()
  await expect(page.getByText(/^★\s?Completed$/).first()).toBeVisible()
  await snap(page, testInfo, 'counter-vision-off')
})
