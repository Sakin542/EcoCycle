import { useCallback, useEffect, useState } from 'react'
import {
  adminCollectorCandidates,
  adminCollectors,
  adminCollectorStats,
  adminDecideCollector,
  adminGetCollector,
  adminRegisterCollector,
  adminUpdateCollector,
  isDemoMode,
} from '../api'
import { useAuth } from '../auth'
import { Field, FormError, inputClass } from '../components/AuthLayout'
import { errorText, isoDate } from '../components/collection/collectionKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { formatDate } from '../components/reports/reportKit'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'
import { useLiveVersion } from '../live'

const AVAILABILITY = [
  ['available', 'Available'],
  ['on_duty', 'On duty'],
  ['off_duty', 'Off duty'],
  ['on_leave', 'On leave'],
]
const VERIFICATION = [
  ['pending', 'Pending'],
  ['verified', 'Verified'],
  ['rejected', 'Rejected'],
]
const tone = {
  pending: 'bg-[#FCEFD9] text-[#6E3B08]',
  verified: 'bg-forest text-white',
  rejected: 'bg-red-50 text-red-800 ring-1 ring-red-200',
  available: 'bg-[#E3EED8] text-[#2F6B2A]',
  on_duty: 'bg-[#DCEBF0] text-[#1E5B6E]',
  off_duty: 'bg-ink/[0.08] text-ink/70',
  on_leave: 'bg-[#F8E5CF] text-[#8A4B0F]',
}
const label = (list, v) => list.find(([k]) => k === v)?.[1] ?? v
const Pill = ({ value, list }) => <span className={`inline-flex whitespace-nowrap rounded-full px-2.5 py-1 text-[11px] font-semibold ${tone[value] ?? ''}`}>{label(list, value)}</span>
const pct = (r) => (r == null ? '—' : `${Math.round(r * 100)}%`)

function TeamStats() {
  const [date, setDate] = useState(isoDate(0))
  const [stats, setStats] = useState(null)
  const [error, setError] = useState('')
  useEffect(() => {
    setStats(null)
    adminCollectorStats(date)
      .then((s) => (setStats(s), setError('')))
      .catch((e) => setError(e.message))
  }, [date])
  const t = stats?.totals
  return (
    <section className={`${panel} space-y-4 p-5`} aria-labelledby="team-stats">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 id="team-stats" className="font-serif text-2xl text-forest">
          Collections on {formatDate(date)}
        </h2>
        <label className="flex items-center gap-2 text-xs text-ink/60">
          Day ({stats?.timezone ?? 'Asia/Dhaka'})
          <input type="date" value={date} onChange={(e) => setDate(e.target.value)} className={`${inputClass()} sm:w-auto`} />
        </label>
      </div>
      {error ? (
        <FormError message={error} />
      ) : !stats ? (
        <div className="h-24 animate-pulse rounded-xl bg-ink/[0.04]" />
      ) : (
        <>
          <dl className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-8">
            {[
              ['Due', t.due],
              ['Open', t.open],
              ['Completed', t.completed],
              ['Failed', t.failed],
              ['Weight', `${t.weight_kg} kg`],
              ['Verified', t.verified],
              ['Awaiting check', t.awaiting_check],
              ['Completion', pct(t.completion_rate)],
            ].map(([k, v]) => (
              <div key={k} className="rounded-xl bg-white/70 p-3 ring-1 ring-ink/[0.06]">
                <dd className="font-serif text-2xl tabular-nums text-forest">{v}</dd>
                <dt className="text-[11px] text-ink/60">{k}</dt>
              </div>
            ))}
          </dl>
          {stats.collectors.length > 0 && (
            <div className="overflow-x-auto">
              <table className="w-full min-w-[720px] text-left text-sm">
                <thead className="text-xs text-ink/55">
                  <tr>
                    {['Collector', 'Due', 'Open', 'Done', 'Failed', 'kg', 'Awaiting check', 'Rate'].map((h) => (
                      <th key={h} scope="col" className="px-3 py-2 font-semibold">
                        {h}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-ink/[0.07]">
                  {stats.collectors.map((c) => (
                    <tr key={c.collector_id}>
                      <td className="px-3 py-2">
                        <span className="font-semibold">{c.name}</span> <span className="text-xs text-ink/50">{c.employee_code}</span>
                      </td>
                      {[c.due, c.open, c.completed, c.failed, c.weight_kg, c.awaiting_check, pct(c.completion_rate)].map((v, i) => (
                        <td key={i} className="px-3 py-2 tabular-nums">
                          {v}
                        </td>
                      ))}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </>
      )}
    </section>
  )
}

function RegisterForm({ onDone, onCancel }) {
  const toast = useToast()
  const [search, setSearch] = useState('')
  const [candidates, setCandidates] = useState(null)
  const [form, setForm] = useState({ user_id: '', employee_code: '', joining_date: isoDate(0), service_area: '', emergency_contact_name: '', emergency_contact_phone: '', staff_notes: '' })
  const [errors, setErrors] = useState({})
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }))

  useEffect(() => {
    const t = setTimeout(() => adminCollectorCandidates(search.trim()).then(setCandidates).catch(() => setCandidates([])), 250)
    return () => clearTimeout(t)
  }, [search])

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    setError('')
    try {
      const body = Object.fromEntries(Object.entries(form).map(([k, v]) => [k, v === '' ? null : v]))
      const created = await adminRegisterCollector({ ...body, user_id: Number(form.user_id) })
      toast(`${created.user.name} registered as ${created.employee_code}. Verify to give them the collector role.`)
      onDone(created)
    } catch (err) {
      setErrors(err.fields || {})
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className={`${panel} space-y-4 p-5`} aria-label="Register a collector">
      <h2 className="font-serif text-2xl text-forest">Register a collector</h2>
      <p className="text-sm text-ink/65">Pick an existing active user with a verified email. They become a collector once you verify them.</p>
      <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
        <Field label="Find the user" id="c-search">
          <input id="c-search" type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name or email" className={inputClass()} />
        </Field>
        <Field label="User" id="c-user" error={errors.user_id}>
          <select id="c-user" value={form.user_id} onChange={set('user_id')} className={inputClass(errors.user_id)} required>
            <option value="">{candidates === null ? 'Loading…' : candidates.length ? 'Choose…' : 'No eligible users'}</option>
            {(candidates ?? []).map((u) => (
              <option key={u.id} value={u.id}>
                {u.name} · {u.email} ({u.roles.join(', ')})
              </option>
            ))}
          </select>
        </Field>
        <Field label="Employee code" id="c-code" error={errors.employee_code} hint="Leave empty to generate the next EMP-0000 code.">
          <input id="c-code" value={form.employee_code} onChange={set('employee_code')} placeholder="EMP-0007" className={inputClass(errors.employee_code)} />
        </Field>
        <Field label="Joining date" id="c-join" error={errors.joining_date}>
          <input id="c-join" type="date" max={isoDate(0)} value={form.joining_date} onChange={set('joining_date')} className={inputClass(errors.joining_date)} />
        </Field>
        <Field label="Service area" id="c-area" error={errors.service_area}>
          <input id="c-area" value={form.service_area} onChange={set('service_area')} placeholder="e.g. Dhanmondi" className={inputClass(errors.service_area)} />
        </Field>
        <Field label="Emergency contact" id="c-ec" error={errors.emergency_contact_name || errors.emergency_contact_phone}>
          <div className="grid grid-cols-2 gap-2">
            <input id="c-ec" value={form.emergency_contact_name} onChange={set('emergency_contact_name')} placeholder="Name" className={inputClass()} />
            <input value={form.emergency_contact_phone} onChange={set('emergency_contact_phone')} placeholder="Phone" aria-label="Emergency contact phone" className={inputClass()} />
          </div>
        </Field>
      </div>
      <Field label="Staff notes (not shown to the collector)" id="c-notes" error={errors.staff_notes}>
        <textarea id="c-notes" value={form.staff_notes} onChange={set('staff_notes')} maxLength={2000} className={`${inputClass()} min-h-[60px]`} />
      </Field>
      <FormError message={error} />
      <div className="flex justify-end gap-2">
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
          Cancel
        </button>
        <button type="submit" disabled={busy || !form.user_id} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
          {busy ? 'Registering…' : 'Register collector'}
        </button>
      </div>
    </form>
  )
}

function CollectorPanel({ id, onClose, onChanged }) {
  const toast = useToast()
  const [c, setC] = useState(null)
  const [form, setForm] = useState(null)
  const [note, setNote] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    setC(null)
    adminGetCollector(id)
      .then((d) => {
        setC(d)
        setForm({
          employee_code: d.employee_code,
          joining_date: d.joining_date ?? '',
          service_area: d.service_area ?? '',
          emergency_contact_name: d.emergency_contact_name ?? '',
          emergency_contact_phone: d.emergency_contact_phone ?? '',
          staff_notes: d.staff_notes ?? '',
          availability_status: d.availability_status,
        })
      })
      .catch((e) => setError(e.message))
  }, [id])

  const run = async (fn, message) => {
    setBusy(true)
    setError('')
    try {
      const next = await fn()
      setC(next)
      setNote('')
      toast(message)
      onChanged()
    } catch (err) {
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }
  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }))

  return (
    <div className="fixed inset-0 z-50 flex justify-end" role="dialog" aria-modal="true" aria-label="Collector">
      <button type="button" className="absolute inset-0 bg-ink/40 backdrop-blur-sm" onClick={onClose} aria-label="Close" tabIndex={-1} />
      <div className="relative h-full w-full max-w-xl overflow-y-auto bg-[#FBFAF5] p-5 shadow-2xl sm:p-6">
        <button type="button" onClick={onClose} className="absolute right-4 top-4 rounded-lg px-2 py-1 text-xl text-ink/60 hover:bg-ink/5" aria-label="Close panel">
          ×
        </button>
        {!c || !form ? (
          error ? <FormError message={error} /> : <div className="h-80 animate-pulse rounded-2xl bg-ink/[0.04]" />
        ) : (
          <div className="space-y-5">
            <header className="pr-8">
              <p className="text-xs font-semibold text-ink/50">{c.employee_code}</p>
              <h2 className="font-serif text-3xl text-forest">{c.user.name}</h2>
              <p className="text-sm text-ink/60">
                {c.user.email}
                {c.user.phone ? ` · ${c.user.phone}` : ''}
              </p>
              <div className="mt-2 flex flex-wrap gap-2">
                <Pill value={c.verification_status} list={VERIFICATION} />
                <Pill value={c.availability_status} list={AVAILABILITY} />
                <span className="rounded-full bg-ink/[0.06] px-2.5 py-1 text-[11px] font-semibold text-ink/70">{c.open_pickups} open pickups</span>
                {c.current_vehicle && <span className="rounded-full bg-ink/[0.06] px-2.5 py-1 text-[11px] font-semibold text-ink/70">Vehicle {c.current_vehicle.vehicle_code}</span>}
              </div>
              {c.verified_by && (
                <p className="mt-2 text-xs text-ink/55">
                  {c.verification_status === 'verified' ? 'Verified' : 'Decided'} by {c.verified_by.name}, {formatDate(c.verified_at, true)}
                  {c.verification_note ? `: ${c.verification_note}` : ''}
                </p>
              )}
            </header>

            <section className="space-y-3 rounded-xl bg-white/70 p-4 ring-1 ring-ink/10" aria-label="Verification">
              <h3 className="font-semibold text-forest">Verification</h3>
              <p className="text-xs text-ink/60">Verifying gives the collector role. Rejecting removes it and is blocked while they have open pickups or cleanup jobs.</p>
              <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={1000} placeholder="Note (required to reject)" aria-label="Verification note" className={inputClass()} />
              <div className="flex flex-wrap gap-2">
                {c.verification_status !== 'verified' && (
                  <button type="button" disabled={busy} onClick={() => run(() => adminDecideCollector(c.id, 'verified', note), 'Collector verified')} className="btn-primary px-4 py-2 text-xs">
                    Verify
                  </button>
                )}
                {c.verification_status !== 'rejected' && (
                  <button
                    type="button"
                    disabled={busy || !note.trim()}
                    onClick={() => run(() => adminDecideCollector(c.id, 'rejected', note), 'Collector rejected')}
                    className="rounded-full px-4 py-2 text-xs font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50 disabled:opacity-50"
                  >
                    Reject
                  </button>
                )}
              </div>
            </section>

            <form
              onSubmit={(e) => {
                e.preventDefault()
                run(() => adminUpdateCollector(c.id, Object.fromEntries(Object.entries(form).map(([k, v]) => [k, v === '' ? null : v]))), 'Profile saved')
              }}
              className="space-y-3"
              aria-label="Edit profile"
            >
              <h3 className="font-semibold text-forest">Profile</h3>
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <Field label="Employee code" id="p-code">
                  <input id="p-code" value={form.employee_code} onChange={set('employee_code')} className={inputClass()} />
                </Field>
                <Field label="Joining date" id="p-join">
                  <input id="p-join" type="date" value={form.joining_date} onChange={set('joining_date')} className={inputClass()} />
                </Field>
                <Field label="Service area" id="p-area">
                  <input id="p-area" value={form.service_area} onChange={set('service_area')} className={inputClass()} />
                </Field>
                <Field label="Availability" id="p-av">
                  <select id="p-av" value={form.availability_status} onChange={set('availability_status')} className={inputClass()}>
                    {AVAILABILITY.map(([v, l]) => (
                      <option key={v} value={v}>
                        {l}
                      </option>
                    ))}
                  </select>
                </Field>
                <Field label="Emergency contact name" id="p-ecn">
                  <input id="p-ecn" value={form.emergency_contact_name} onChange={set('emergency_contact_name')} className={inputClass()} />
                </Field>
                <Field label="Emergency contact phone" id="p-ecp">
                  <input id="p-ecp" value={form.emergency_contact_phone} onChange={set('emergency_contact_phone')} className={inputClass()} />
                </Field>
              </div>
              <Field label="Staff notes (staff only)" id="p-notes">
                <textarea id="p-notes" value={form.staff_notes} onChange={set('staff_notes')} maxLength={2000} className={`${inputClass()} min-h-[60px]`} />
              </Field>
              <FormError message={error} />
              <button type="submit" disabled={busy} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
                {busy ? 'Saving…' : 'Save profile'}
              </button>
            </form>
          </div>
        )}
      </div>
    </div>
  )
}

/** /admin/collectors (STEP 11). */
export default function AdminCollectors() {
  const { user } = useAuth()
  const canManage = hasPermission(user, 'pickups.manage')
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [filters, setFilters] = useState({ verification_status: '', availability_status: '', service_area: '' })
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const [registering, setRegistering] = useState(false)
  const [openId, setOpenId] = useState(null)
  const [tick, setTick] = useState(0)

  useEffect(() => {
    const t = setTimeout(() => setTerm(search.trim()), 300)
    return () => clearTimeout(t)
  }, [search])
  useEffect(() => setPage(1), [term, filters])
  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['collectors', 'pickups'], { staff: true })
  const load = useCallback(() => {
    adminCollectors({ search: term, ...filters, page, per_page: 15 })
      .then((r) => (setResult(r), setError('')))
      .catch((e) => setError(e.message))
  }, [term, filters, page])
  useEffect(() => {
    if (!isDemoMode && canManage) load()
  }, [load, canManage, tick, liveV])

  if (!canManage) {
    return (
      <DashboardShell active="Collectors">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>Managing collectors needs the pickup management permission.</p>
      </DashboardShell>
    )
  }

  const set = (k) => (e) => setFilters((f) => ({ ...f, [k]: e.target.value }))
  const rows = result?.data
  return (
    <DashboardShell active="Collectors">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Collectors</h1>
          <p className="mt-1 text-sm text-ink/70">Register and verify collection agents, keep their profiles up to date, and follow each day's collections.</p>
        </div>
        {!registering && (
          <button type="button" onClick={() => setRegistering(true)} className="btn-primary px-5 py-2.5 text-sm">
            Register a collector
          </button>
        )}
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Collector management needs the EcoCycle API.</p>
      ) : (
        <div className="space-y-5">
          {registering && (
            <RegisterForm
              onCancel={() => setRegistering(false)}
              onDone={(c) => {
                setRegistering(false)
                setTick((t) => t + 1)
                setOpenId(c.id)
              }}
            />
          )}
          <TeamStats key={tick} />

          <div className={`${panel} flex flex-col gap-3 p-4 lg:flex-row lg:items-center`} role="search">
            <div className="relative flex-1">
              <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
              <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name, email, phone, code or area" aria-label="Search collectors" className={`${inputClass()} pl-9`} />
            </div>
            <select value={filters.verification_status} onChange={set('verification_status')} aria-label="Verification" className={`${inputClass()} lg:w-auto`}>
              <option value="">Any verification</option>
              {VERIFICATION.map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </select>
            <select value={filters.availability_status} onChange={set('availability_status')} aria-label="Availability" className={`${inputClass()} lg:w-auto`}>
              <option value="">Any availability</option>
              {AVAILABILITY.map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </select>
            <input value={filters.service_area} onChange={set('service_area')} placeholder="Service area" aria-label="Service area" className={`${inputClass()} lg:w-40`} />
          </div>

          {error ? (
            <FormError message={error} />
          ) : !rows ? (
            <div className={`${panel} h-[300px] animate-pulse`} />
          ) : rows.length === 0 ? (
            <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No collectors match. Register one to get started.</p>
          ) : (
            <>
              <div className={`${panel} overflow-x-auto`}>
                <table className="w-full min-w-[760px] text-left text-sm">
                  <thead className="border-b border-ink/10 text-xs text-ink/55">
                    <tr>
                      {['Collector', 'Code', 'Area', 'Joined', 'Open pickups', 'Availability', 'Verification'].map((h, i) => (
                        <th key={h} scope="col" className={`${i === 0 ? 'px-5' : 'px-3'} py-3 font-semibold`}>
                          {h}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-ink/[0.07]">
                    {rows.map((c) => (
                      <tr key={c.id} className="cursor-pointer hover:bg-sage-100/40" onClick={() => setOpenId(c.id)}>
                        <td className="px-5 py-3">
                          <button type="button" className="font-semibold text-ink hover:text-forest hover:underline">
                            {c.user?.name}
                          </button>
                          <p className="text-xs text-ink/50">{c.user?.email}</p>
                        </td>
                        <td className="px-3 py-3 text-xs">{c.employee_code}</td>
                        <td className="px-3 py-3 text-xs">{c.service_area ?? '—'}</td>
                        <td className="px-3 py-3 text-xs">{formatDate(c.joining_date)}</td>
                        <td className="px-3 py-3 text-xs tabular-nums">{c.open_pickups}</td>
                        <td className="px-3 py-3">
                          <Pill value={c.availability_status} list={AVAILABILITY} />
                        </td>
                        <td className="px-3 py-3">
                          <Pill value={c.verification_status} list={VERIFICATION} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
            </>
          )}
        </div>
      )}
      {openId && <CollectorPanel id={openId} onClose={() => setOpenId(null)} onChanged={() => setTick((t) => t + 1)} />}
    </DashboardShell>
  )
}
