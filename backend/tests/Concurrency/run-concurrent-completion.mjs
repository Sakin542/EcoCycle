// Part 1C: two real, separate PHP processes complete recycling submissions at the same moment.
// Uses only the separate e2e stack (docker-compose.e2e.yml: API on :8090, database ecocycle_e2e).
//
//   node backend/tests/Concurrency/run-concurrent-completion.mjs [rounds=20]
//
// A) the SAME submission, completed by two processes at once: exactly one completes it, one record and one
//    ledger row per material, capacity grows once, one "completed" history row, one event.
// B) two DIFFERENT submissions for the same center at once: both complete, capacity grows by both.
// Every round's measurements go to frontend/e2e-output/concurrency.json. Exit code 1 if any check failed.
import { spawn, execFileSync } from 'node:child_process'
import { mkdirSync, writeFileSync } from 'node:fs'

const API = process.env.E2E_API || 'http://127.0.0.1:8090/api/v1'
const PASSWORD = process.env.E2E_PASSWORD || 'E2e-Only-Pass-2026!'
const CONTAINER = 'ecocycle-backend-e2e'
const ROUNDS = Number(process.argv[2] || 20)
const USERS = { resident2: 'resident2@ecocycle.test', resident3: 'resident3@ecocycle.test', manager: 'manager@ecocycle.test' }

const sessions = {}
async function login(role) {
  if (!sessions[role]) {
    const r = await fetch(`${API}/auth/login`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ email: USERS[role], password: PASSWORD }) })
    const b = await r.json()
    if (!r.ok) throw new Error(`login ${role}: ${r.status} ${b.message}`)
    sessions[role] = b.data
  }
  return sessions[role]
}
async function call(role, method, path, body) {
  const { token } = await login(role)
  const r = await fetch(`${API}${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}` }, body: body ? JSON.stringify(body) : undefined })
  const json = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error(`${method} ${path}: ${r.status} ${json.message} ${JSON.stringify(json.errors ?? {})}`)
  return json.data
}
const sql = (q) => execFileSync('docker', ['exec', 'ecocycle-mysql', 'mysql', '-uroot', `-p${process.env.MYSQL_ROOT_PASSWORD || 'root123'}`, '-N', '-B', '-e', q, 'ecocycle_e2e'], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim()
const php = (...args) => JSON.parse(execFileSync('docker', ['exec', CONTAINER, 'php', 'tests/Concurrency/complete_worker.php', ...args], { encoding: 'utf8' }).trim().split('\n').pop())

function nextOpenDay() {
  const d = new Date(Date.now() + 6 * 3600e3 + 86400e3) // Dhaka time, from tomorrow
  if (d.getUTCDay() === 5) d.setUTCDate(d.getUTCDate() + 1) // the sample center is closed on Fridays
  return d.toISOString().slice(0, 10)
}

let materials, center
async function setup() {
  const m = (await call('resident2', 'GET', '/recycling/materials')).materials
  materials = { plastic: m.find((x) => x.slug === 'plastic').id, paper: m.find((x) => x.slug === 'paper').id }
  const list = await call('manager', 'GET', '/recycling-center')
  center = list.find((c) => c.registration_number === 'RC-DEV-0001')
  for (const role of ['resident2', 'resident3']) {
    for (const s of await call(role, 'GET', '/recycling/submissions?per_page=50')) {
      if (s.cancellable) await call(role, 'POST', `/recycling/submissions/${s.id}/cancel`, { reason: 'concurrency test clean-up' })
      else if (s.status === 'received') await complete(s.id, rowsFor(s))
    }
  }
}
const complete = (id, items) => call('manager', 'POST', `/recycling-center/submissions/${id}/complete`, { confirm: true, items })

// A received submission, ready to complete, with its final weights and grades (made up by the test as
// counter entries for test data; nothing here is a training grade).
async function received(role, round) {
  const kg = 2 + (round % 5)
  const s = await call(role, 'POST', '/recycling/submissions', {
    recycling_center_id: center.id, method: 'drop_off', planned_date: nextOpenDay(), submit: true,
    items: [{ waste_category_id: materials.plastic, estimated_quantity: kg, estimated_unit: 'kg' }, { waste_category_id: materials.paper, estimated_quantity: 1.5, estimated_unit: 'kg' }],
  })
  await call('manager', 'POST', `/recycling-center/submissions/${s.id}/accept`)
  const r = await call('manager', 'POST', `/recycling-center/submissions/${s.id}/receive`)
  return { id: r.id, code: r.submission_code, rows: rowsFor(r) }
}
function rowsFor(s) {
  return s.items.map((i, n) => {
    const got = Number(i.estimated_quantity ?? 1)
    const rejected = n === 0 ? 0.5 : 0
    return { id: i.id, waste_category_id: i.category.id, received_weight_kg: got, accepted_weight_kg: +(got - rejected).toFixed(2), rejected_weight_kg: rejected, grade: n === 0 ? 'B' : 'A' }
  })
}

function worker(submission, user, go) {
  return new Promise((resolve, reject) => {
    const rows = Buffer.from(JSON.stringify(submission.rows)).toString('base64')
    const p = spawn('docker', ['exec', CONTAINER, 'php', 'tests/Concurrency/complete_worker.php', 'complete', String(submission.id), String(user), go, rows])
    let out = ''
    let err = ''
    const ready = new Promise((res) => p.stdout.on('data', (d) => ((out += d), out.includes('"ready"') && res())))
    p.stderr.on('data', (d) => (err += d))
    p.on('close', (code) => (code === 0 ? resolve(JSON.parse(out.trim().split('\n').pop())) : reject(new Error(`worker exit ${code}: ${err}`))))
    p.ready = ready
    worker.last = p
  })
}

async function race(pairs) {
  const go = `/tmp/concurrency-go-${process.pid}-${Date.now()}`
  const runs = pairs.map(([s, u]) => {
    const done = worker(s, u, go)
    return { done, ready: worker.last.ready }
  })
  await Promise.all(runs.map((r) => r.ready)) // both booted and connected to the database
  execFileSync('docker', ['exec', CONTAINER, 'touch', go]) // the start signal
  const results = await Promise.all(runs.map((r) => r.done))
  execFileSync('docker', ['exec', CONTAINER, 'rm', '-f', go])
  return results
}

const storageKg = () => php('usage', String(center.id)).storage.used_kg
const todayKg = () => php('usage', String(center.id)).today.used_kg
function rowsInDb(s) {
  const ids = s.rows.map((r) => r.id).join(',')
  return {
    status: sql(`select status from recycling_submissions where id=${s.id}`),
    records: Number(sql(`select count(*) from recycling_transactions where recycling_submission_item_id in (${ids})`)),
    ledger: Number(sql(`select count(*) from waste_transactions where recycling_submission_item_id in (${ids})`)),
    completedHistory: Number(sql(`select count(*) from recycling_submission_histories where recycling_submission_id=${s.id} and new_status='completed'`)),
  }
}
const receivedKg = (s) => +s.rows.reduce((a, r) => a + r.received_weight_kg, 0).toFixed(2)
const overlap = (a, b) => a.started < b.finished && b.started < a.finished

const log = []
let failures = 0
function check(round, scenario, name, ok, detail) {
  if (!ok) failures++
  log.push({ round, scenario, check: name, ok, detail })
  if (!ok) console.log(`  FAIL ${scenario} #${round} ${name}: ${JSON.stringify(detail)}`)
}

await setup()
const manager = (await login('manager')).user.id
const summary = { A: { rounds: 0, overlapped: 0, maxStartGapMs: 0 }, B: { rounds: 0, overlapped: 0, maxStartGapMs: 0 } }

for (let round = 1; round <= ROUNDS; round++) {
  // A) the same submission, twice at once
  const s = await received(round % 2 ? 'resident2' : 'resident3', round)
  const [store0, today0] = [storageKg(), todayKg()]
  const [a, b] = await race([[s, manager], [s, manager]])
  const db = rowsInDb(s)
  log.push({ round, scenario: 'A', processes: [a, b].map((x) => ({ pid: x.pid, started: x.started, ms: +((x.finished - x.started) * 1000).toFixed(1), events: x.events })) })
  const gap = Math.abs(a.started - b.started) * 1000
  summary.A.rounds++
  summary.A.maxStartGapMs = Math.max(summary.A.maxStartGapMs, +gap.toFixed(2))
  if (overlap(a, b)) summary.A.overlapped++
  check(round, 'A', 'both processes finished without an error', a.outcome === 'ok' && b.outcome === 'ok', [a.error, b.error])
  check(round, 'A', 'exactly one process completed it (one event)', a.events + b.events === 1, [a.events, b.events])
  check(round, 'A', 'status completed', db.status === 'completed', db.status)
  check(round, 'A', 'one processing record per material', db.records === s.rows.length, db.records)
  check(round, 'A', 'one ledger row per material', db.ledger === s.rows.length, db.ledger)
  check(round, 'A', 'one completed history row', db.completedHistory === 1, db.completedHistory)
  const [store1, today1] = [storageKg(), todayKg()]
  check(round, 'A', 'storage grew once by the received weight', Math.abs(store1 - store0 - receivedKg(s)) < 0.005, { before: store0, after: store1, received: receivedKg(s) })
  check(round, 'A', "today's load grew once by the received weight", Math.abs(today1 - today0 - receivedKg(s)) < 0.005, { before: today0, after: today1 })

  // B) two different submissions for the same center, at once
  const s2 = await received('resident2', round)
  const s3 = await received('resident3', round)
  const store2 = storageKg()
  const [c, d] = await race([[s2, manager], [s3, manager]])
  const db2 = rowsInDb(s2)
  log.push({ round, scenario: 'B', processes: [c, d].map((x) => ({ pid: x.pid, submission: x.submission, started: x.started, ms: +((x.finished - x.started) * 1000).toFixed(1) })) })
  const db3 = rowsInDb(s3)
  summary.B.rounds++
  summary.B.maxStartGapMs = Math.max(summary.B.maxStartGapMs, +(Math.abs(c.started - d.started) * 1000).toFixed(2))
  if (overlap(c, d)) summary.B.overlapped++
  check(round, 'B', 'both processes finished without an error', c.outcome === 'ok' && d.outcome === 'ok', [c.error, d.error])
  check(round, 'B', 'each completed its own (one event each)', c.events === 1 && d.events === 1, [c.events, d.events])
  check(round, 'B', 'both completed, one record and ledger row per material, one history row each',
    [db2, db3].every((x, i) => x.status === 'completed' && x.records === 2 && x.ledger === 2 && x.completedHistory === 1), [db2, db3])
  const store3 = storageKg()
  check(round, 'B', 'storage grew by both submissions', Math.abs(store3 - store2 - receivedKg(s2) - receivedKg(s3)) < 0.005, { before: store2, after: store3, received: receivedKg(s2) + receivedKg(s3) })
  console.log(`round ${round}: A start gap ${gap.toFixed(1)} ms, overlapped ${overlap(a, b)}; B overlapped ${overlap(c, d)}`)
}

mkdirSync('frontend/e2e-output', { recursive: true })
writeFileSync('frontend/e2e-output/concurrency.json', JSON.stringify({ at: new Date().toISOString(), rounds: ROUNDS, summary, failures, log }, null, 2))
console.log(JSON.stringify({ summary, checks: log.filter((l) => l.check).length, failures }, null, 1))
process.exit(failures ? 1 : 0)
