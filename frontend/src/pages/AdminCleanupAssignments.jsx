import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { adminCleanupAssignments, adminCleanupOptions, adminCreateCleanup, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import CleanupDrawer from '../components/cleanup/CleanupDrawer'
import { CLEANUP_STATUSES, CleanupBadge, errorText, fromLocalInput, ReviewBadge, toLocalInput } from '../components/cleanup/cleanupKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { formatDate, PRIORITIES, PriorityBadge } from '../components/reports/reportKit'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'
import { useLiveVersion } from '../live'

function AssignForm({ report, options, onCancel, onCreated }) {
  const toast = useToast()
  const [form, setForm] = useState({ collector_id: '', vehicle_id: '', scheduled_at: '', priority: report.priority, instructions: '' })
  const [error, setError] = useState('')
  // STEP 12: vehicles answer for the chosen time (busy, in maintenance, expired papers...).
  const [vehicles, setVehicles] = useState(options.vehicles)
  useEffect(() => {
    const at = fromLocalInput(form.scheduled_at)
    let live = true
    adminCleanupOptions(at ? { scheduled_at: at } : {})
      .then((o) => live && setVehicles(o.vehicles))
      .catch(() => {})
    return () => {
      live = false
    }
  }, [form.scheduled_at])
  const [busy, setBusy] = useState(false)
  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }))

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const created = await adminCreateCleanup({
        waste_report_id: report.id,
        collector_id: form.collector_id ? Number(form.collector_id) : null,
        vehicle_id: form.vehicle_id ? Number(form.vehicle_id) : null,
        scheduled_at: fromLocalInput(form.scheduled_at),
        priority: form.priority,
        instructions: form.instructions || null,
      })
      toast(created.collector ? `Cleanup assigned to ${created.collector.name}` : 'Cleanup created; assign a collector when ready')
      onCreated(created)
    } catch (err) {
      setError(errorText(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className="space-y-3 rounded-2xl bg-white p-4 ring-2 ring-forest/30" aria-label={`Assign cleanup for ${report.reference_number}`}>
      <p className="text-sm font-semibold text-forest">
        Assign {report.reference_number} · {report.title}
      </p>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <label className="space-y-1 text-xs font-semibold text-ink/70">
          Collector
          <select value={form.collector_id} onChange={set('collector_id')} className={inputClass()}>
            <option value="">Decide later (pending assignment)</option>
            {options.collectors.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name} · {c.open_cleanups} open job{c.open_cleanups === 1 ? '' : 's'}
              </option>
            ))}
          </select>
        </label>
        <label className="space-y-1 text-xs font-semibold text-ink/70">
          Vehicle <span className="font-normal">(if needed)</span>
          <select value={form.vehicle_id} onChange={set('vehicle_id')} className={inputClass()}>
            <option value="">No vehicle</option>
            {vehicles.map((v) => (
              <option key={v.id} value={v.id} disabled={v.available === false && String(v.id) !== form.vehicle_id}>
                {v.vehicle_code} · {v.vehicle_type} · {Number(v.capacity)} kg{v.available === false ? ` — ${v.unavailable_reason}` : v.warnings?.length ? ` (! ${v.warnings[0]})` : ''}
              </option>
            ))}
          </select>
        </label>
        <label className="space-y-1 text-xs font-semibold text-ink/70">
          Cleanup date and time <span className="font-normal">(optional)</span>
          <input
            type="datetime-local"
            value={form.scheduled_at}
            min={toLocalInput(new Date().toISOString())}
            onChange={set('scheduled_at')}
            disabled={!form.collector_id}
            className={inputClass()}
          />
        </label>
        <label className="space-y-1 text-xs font-semibold text-ink/70">
          Priority
          <select value={form.priority} onChange={set('priority')} className={inputClass()}>
            {PRIORITIES.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
        </label>
      </div>
      <label className="block space-y-1 text-xs font-semibold text-ink/70">
        Instructions for the collector
        <textarea value={form.instructions} onChange={set('instructions')} maxLength={2000} className={`${inputClass()} min-h-[70px]`} placeholder="Safety notes, equipment, access…" />
      </label>
      <FormError message={error} />
      <div className="flex justify-end gap-2">
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
          Cancel
        </button>
        <button type="submit" disabled={busy} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
          {busy ? 'Saving…' : form.collector_id ? 'Assign cleanup' : 'Create without collector'}
        </button>
      </div>
    </form>
  )
}

export default function AdminCleanupAssignments() {
  const { user } = useAuth()
  const canManage = hasPermission(user, 'cleanups.manage')
  const [params, setParams] = useSearchParams()
  const [options, setOptions] = useState(null)
  const [assigning, setAssigning] = useState(null)
  const [status, setStatus] = useState('')
  const [awaitingReview, setAwaitingReview] = useState(false)
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const openId = params.get('review')

  const loadOptions = useCallback(() => {
    adminCleanupOptions()
      .then(setOptions)
      .catch((e) => setError(e.message))
  }, [])

  // Live: other people's changes show up without a reload.
  const liveV = useLiveVersion(['cleanups'], { staff: true })
  const load = useCallback(async () => {
    try {
      setResult(await adminCleanupAssignments({ search: term, status, awaiting_review: awaitingReview ? 1 : '', page, per_page: 15 }))
      setError('')
    } catch (err) {
      setError(err.message)
    }
  }, [term, status, awaitingReview, page])

  useEffect(() => {
    const t = setTimeout(() => setTerm(search.trim()), 300)
    return () => clearTimeout(t)
  }, [search])
  useEffect(() => setPage(1), [term, status, awaitingReview])

  useEffect(() => {
    if (!isDemoMode && canManage) loadOptions()
  }, [canManage, loadOptions])
  useEffect(() => {
    if (!isDemoMode && canManage) load()
  }, [canManage, load, liveV])

  // ?report=ID (from the verification page) opens the form for that report.
  const preselect = params.get('report')
  useEffect(() => {
    if (!preselect || !options) return
    const report = options.reports.find((r) => String(r.id) === preselect)
    if (report) setAssigning(report)
  }, [preselect, options])

  const changed = useCallback(() => {
    load()
    loadOptions()
  }, [load, loadOptions])

  const openJob = (id) => {
    const next = new URLSearchParams(params)
    if (id) next.set('review', id)
    else next.delete('review')
    setParams(next, { replace: true })
  }

  const waiting = useMemo(() => options?.reports ?? [], [options])

  if (!canManage) {
    return (
      <DashboardShell active="Cleanup Assignments">
        <section className={`${panel} mx-auto max-w-lg p-8 text-center`}>
          <h1 className="font-serif text-3xl text-forest">Administrators only</h1>
          <p className="mt-2 text-sm text-ink/70">Assigning cleanups needs the cleanup management permission.</p>
        </section>
      </DashboardShell>
    )
  }

  const jobs = result?.data
  return (
    <DashboardShell active="Cleanup Assignments">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Cleanup assignments</h1>
          <p className="mt-1 max-w-2xl text-sm text-ink/70">Send approved reports to a collector, track the work, and check the before and after photos.</p>
        </div>
        <Link to="/admin/waste-report-verification" className="btn-outline px-4 py-2 text-xs">
          ← Verification queue
        </Link>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Cleanup assignment needs the EcoCycle API.</p>
      ) : (
        <div className="grid grid-cols-1 gap-5 xl:grid-cols-[400px_minmax(0,1fr)]">
          <section className={`${panel} space-y-3 p-5`} aria-labelledby="waiting-title">
            <div className="flex items-center justify-between">
              <h2 id="waiting-title" className="font-serif text-xl text-forest">
                Approved, awaiting cleanup
              </h2>
              <span className="rounded-full bg-[#FCEFD9] px-2.5 py-1 text-xs font-semibold text-[#6E3B08]">{waiting.length}</span>
            </div>
            {!options ? (
              <div className="h-40 animate-pulse rounded-xl bg-ink/[0.04]" />
            ) : waiting.length === 0 ? (
              <p className="text-sm text-ink/60">Every approved report has a cleanup job.</p>
            ) : (
              <ul className="max-h-[640px] space-y-2 overflow-y-auto pr-1">
                {waiting.map((r) =>
                  assigning?.id === r.id ? (
                    <li key={r.id}>
                      <AssignForm
                        report={r}
                        options={options}
                        onCancel={() => setAssigning(null)}
                        onCreated={(created) => {
                          setAssigning(null)
                          changed()
                          openJob(created.id)
                        }}
                      />
                    </li>
                  ) : (
                    <li key={r.id} className="flex items-center gap-3 rounded-xl bg-white/70 p-3 ring-1 ring-ink/10">
                      {r.thumbnail_url ? (
                        <img src={r.thumbnail_url} alt="" className="h-12 w-12 rounded-lg object-cover" />
                      ) : (
                        <span className="grid h-12 w-12 place-items-center rounded-lg bg-sage-100 text-forest">
                          <DIcon name="trash" className="h-5 w-5" />
                        </span>
                      )}
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-semibold text-ink">{r.title}</p>
                        <p className="truncate text-xs text-ink/55">
                          {r.reference_number} · {r.category ?? r.report_type_label}
                        </p>
                        <PriorityBadge priority={r.priority} />
                      </div>
                      <button type="button" onClick={() => setAssigning(r)} className="btn-primary shrink-0 px-4 py-1.5 text-xs">
                        Assign
                      </button>
                    </li>
                  ),
                )}
              </ul>
            )}
            {options && (
              <p className="text-xs text-ink/55">
                {options.collectors.length} active collector{options.collectors.length === 1 ? '' : 's'} · {options.vehicles.filter((v) => v.available !== false).length} usable vehicle{options.vehicles.filter((v) => v.available !== false).length === 1 ? '' : 's'}
              </p>
            )}
          </section>

          <section className="min-w-0 space-y-4" aria-labelledby="jobs-title">
            <div className={`${panel} flex flex-col gap-3 p-4 lg:flex-row lg:items-center`} role="search">
              <h2 id="jobs-title" className="sr-only">
                Cleanup jobs
              </h2>
              <div className="relative flex-1">
                <DIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink/40" />
                <input
                  type="search"
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  placeholder="Report reference or title"
                  aria-label="Search cleanup jobs"
                  className={`${inputClass()} pl-9`}
                />
              </div>
              <select value={status} onChange={(e) => setStatus(e.target.value)} className={`${inputClass()} lg:w-auto`} aria-label="Assignment status">
                <option value="">Any status</option>
                {CLEANUP_STATUSES.map(([v, l]) => (
                  <option key={v} value={v}>
                    {l}
                  </option>
                ))}
              </select>
              <label className="flex items-center gap-2 text-xs font-semibold text-ink/70">
                <input type="checkbox" checked={awaitingReview} onChange={(e) => setAwaitingReview(e.target.checked)} className="accent-[#1F4A2E]" />
                Awaiting completion review
              </label>
            </div>

            {error ? (
              <FormError message={error} />
            ) : !jobs ? (
              <div className={`${panel} h-[360px] animate-pulse`} aria-busy="true" />
            ) : jobs.length === 0 ? (
              <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No cleanup jobs match.</p>
            ) : (
              <>
                <div className={`${panel} overflow-x-auto`}>
                  <table className="w-full min-w-[760px] text-left text-sm">
                    <thead className="border-b border-ink/10 text-xs text-ink/55">
                      <tr>
                        {['Report', 'Collector', 'Scheduled', 'Priority', 'Photos', 'Status'].map((h, i) => (
                          <th key={h} scope="col" className={`${i === 0 ? 'px-5' : 'px-3'} py-3 font-semibold`}>
                            {h}
                          </th>
                        ))}
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-ink/[0.07]">
                      {jobs.map((j) => (
                        <tr key={j.id} className="cursor-pointer transition hover:bg-sage-100/40" onClick={() => openJob(j.id)}>
                          <td className="px-5 py-3">
                            <button type="button" className="block max-w-[260px] truncate text-left font-semibold text-ink hover:text-forest hover:underline">
                              {j.report.title}
                            </button>
                            <p className="text-xs text-ink/50">
                              #{j.id} · {j.report.reference_number}
                            </p>
                          </td>
                          <td className="px-3 py-3 text-xs text-ink/75">
                            {j.collector?.name ?? <span className="text-[#8A4B0F]">Not assigned</span>}
                            {j.vehicle && <span className="block text-ink/50">{j.vehicle.vehicle_code}</span>}
                          </td>
                          <td className="px-3 py-3 text-xs text-ink/75">{j.scheduled_at ? formatDate(j.scheduled_at, true) : '—'}</td>
                          <td className="px-3 py-3">
                            <PriorityBadge priority={j.priority} />
                          </td>
                          <td className="px-3 py-3 text-xs tabular-nums text-ink/75">
                            {j.before_count} before · {j.after_count} after
                          </td>
                          <td className="px-3 py-3">
                            <div className="flex flex-col items-start gap-1">
                              <CleanupBadge status={j.status} label={j.status_label} />
                              <ReviewBadge review={j.completion_review} />
                            </div>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                {result.meta?.pagination?.last_page > 1 && <Pager pagination={result.meta.pagination} onPage={setPage} />}
              </>
            )}
          </section>
        </div>
      )}

      <CleanupDrawer assignmentId={openId} collectors={options?.collectors ?? []} onClose={() => openJob(null)} onChanged={changed} />
    </DashboardShell>
  )
}
