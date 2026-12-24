import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import {
  adminBinEstimates,
  adminBinInspections,
  adminBinReports,
  adminCollectors,
  adminEstimateAccuracy,
  adminReviewBinReport,
  adminScheduleInspectionCleaning,
  adminSetInspectionSchedules,
  adminSkipInspection,
  binMonitoring,
  isDemoMode,
  listWasteCategories,
} from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { BIN_TYPES, BinsMap, CONDITIONS, ConditionBadge, fmtWhen, useBinLive } from '../components/bins/binKit'
import { ATTENTION, AttentionBadge, EstimateNote, FreshnessBadge, fmtClock, firstError, useVisibleInterval } from '../components/bins/monitorKit'
import { SeverityBadge } from '../components/bins/alertKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'

const CARDS = [
  ['total', 'Bins', '▦', ''],
  ['overflowing', 'Overflowing', '⚠', 'text-red-800'],
  ['full', 'Full', '◕', 'text-[#8A4B0F]'],
  ['almost_full', 'Almost full', '◔', 'text-[#6E3B08]'],
  ['no_recent_update', 'No recent update', '◌', 'text-[#6E3B08]'],
  ['never_updated', 'Never updated', '○', 'text-ink/70'],
  ['waiting_reports', 'Resident reports waiting', '!', 'text-[#7A4A05]'],
  ['inspections_due', 'Inspections due', '☑', 'text-[#1E5B6E]'],
  ['inspections_overdue', 'Inspections overdue', '⏰', 'text-red-800'],
  ['expected_full_24h', 'Expected full in 24 h', '⏱', 'text-[#1E5B6E]'],
  ['open_alerts', 'Open alerts', '🔔', 'text-red-800'],
]
const th = 'px-3 py-2 text-left text-[11px] font-semibold uppercase tracking-wide text-ink/55'
const td = 'px-3 py-2 align-top text-xs text-ink/80'

function Table({ head, children, empty }) {
  return (
    <div className="overflow-x-auto">
      <table className="w-full min-w-[640px]">
        <thead className="border-b border-ink/10">
          <tr>
            {head.map((h) => (
              <th key={h} scope="col" className={th}>
                {h}
              </th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y divide-ink/[0.06]">{children}</tbody>
      </table>
      {empty && <p className="p-6 text-center text-sm text-ink/60">{empty}</p>}
    </div>
  )
}

// ------------------------------------------------------------------ resident reports

function ReviewPanel({ report, onDone, onClose }) {
  const toast = useToast()
  const [level, setLevel] = useState('')
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState('')
  const [error, setError] = useState('')
  const fill = report.type === 'full' || report.type === 'overflowing'
  const act = async (action) => {
    setBusy(action)
    setError('')
    try {
      await adminReviewBinReport(report.id, action, { fill_percentage: level === '' ? null : Number(level), note: note.trim() || null })
      toast(action === 'confirm' ? 'Report confirmed' : 'Marked as not confirmed')
      onDone()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy('')
    }
  }
  return (
    <div className="space-y-3 bg-ink/[0.02] p-4">
      <div className="flex items-center justify-between">
        <p className="text-sm font-semibold text-forest">
          {report.bin?.bin_code} · {report.review_label}
        </p>
        <button type="button" onClick={onClose} className="text-xs font-semibold text-ink/60 underline">
          Close
        </button>
      </div>
      {report.far_warning && <p className="rounded-lg bg-[#FDF3E1] px-2 py-1 text-xs text-[#7A4A05]">⚑ {report.far_warning} This is a warning only.</p>}
      <ul className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
        {report.reporters?.map((r) => (
          <li key={r.id} className="flex gap-2 rounded-xl bg-white p-2 ring-1 ring-ink/10">
            {r.photo_url ? (
              <a href={r.photo_url} target="_blank" rel="noopener noreferrer">
                <img src={r.photo_url} alt={`Photo by ${r.name}`} className="h-16 w-20 rounded-lg object-cover" />
              </a>
            ) : (
              <div className="grid h-16 w-20 place-items-center rounded-lg bg-ink/[0.04] text-[10px] text-ink/45">No photo</div>
            )}
            <div className="min-w-0 text-[11px] text-ink/70">
              <p className="font-semibold text-ink">{r.name}</p>
              <p>{fmtWhen(r.created_at)}</p>
              {r.distance_m != null && <p className={r.far_from_bin ? 'font-semibold text-[#7A4A05]' : ''}>{r.distance_m} m from the bin</p>}
              {r.note && <p className="truncate">“{r.note}”</p>}
            </div>
          </li>
        ))}
      </ul>
      {report.awaiting_review ? (
        <div className="grid gap-2 sm:grid-cols-[120px_1fr_auto_auto]">
          <input type="number" min={0} max={100} value={level} onChange={(e) => setLevel(e.target.value)} placeholder={fill ? 'Real level % *' : 'Level % (opt.)'} aria-label="Real fill level" className={inputClass()} />
          <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} placeholder="Note (needed for not confirmed; the resident sees it)" aria-label="Note" className={inputClass()} />
          <button type="button" disabled={!!busy || (fill && level === '')} onClick={() => act('confirm')} className="btn-primary px-4 py-2 text-xs disabled:opacity-50">
            {busy === 'confirm' ? 'Saving…' : 'Confirm'}
          </button>
          <button type="button" disabled={!!busy || !note.trim()} onClick={() => act('reject')} className="btn-outline px-4 py-2 text-xs disabled:opacity-50">
            {busy === 'reject' ? 'Saving…' : 'Not confirmed'}
          </button>
        </div>
      ) : (
        <p className="text-xs text-ink/65">
          Checked {fmtWhen(report.reviewed_at)}
          {report.reviewed_by ? ` by ${report.reviewed_by}` : ''}
          {report.confirmed_level != null ? ` · level ${report.confirmed_level}%` : ''}
          {report.review_note ? ` · “${report.review_note}”` : ''}
        </p>
      )}
      <FormError message={error} />
    </div>
  )
}

function ReportsTab({ filters, version, onChanged }) {
  const [status, setStatus] = useState('waiting')
  const [page, setPage] = useState(1)
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [open, setOpen] = useState(null)
  const load = useCallback(() => {
    adminBinReports({ ...filters, status, page, per_page: 15 })
      .then((r) => (setRes(r), setError('')))
      .catch((e) => setError(e.message))
  }, [filters, status, page])
  useEffect(() => {
    load()
  }, [load, version])
  useEffect(() => setPage(1), [status, filters])

  return (
    <div className="space-y-3">
      <select value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Which reports" className={`${inputClass()} w-auto`}>
        <option value="waiting">Waiting for a check</option>
        <option value="confirmed">Confirmed</option>
        <option value="rejected">Not confirmed</option>
        <option value="resolved">Resolved</option>
        <option value="all">All</option>
      </select>
      {error ? (
        <FormError message={error} />
      ) : !res ? (
        <div className="h-40 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
      ) : (
        <>
          <Table head={['Bin', 'Problem', 'People', 'State', 'Reported', '']} empty={res.data.length === 0 && 'No reports here.'}>
            {res.data.map((r) => [
              <tr key={r.id}>
                <td className={td}>
                  <p className="font-semibold text-forest">{r.bin?.bin_code}</p>
                  <p className="text-ink/60">{r.bin?.location_text}</p>
                </td>
                <td className={td}>{r.type_label}</td>
                <td className={td}>
                  {r.reporter_count}
                  {r.far_reporter_count > 0 && <span className="ml-1 text-[#7A4A05]" title={r.far_warning}>⚑ {r.far_reporter_count} far</span>}
                </td>
                <td className={td}>{r.review_label}</td>
                <td className={td}>{fmtWhen(r.created_at)}</td>
                <td className={td}>
                  <button type="button" onClick={() => setOpen(open === r.id ? null : r.id)} className="font-semibold text-forest underline">
                    {r.awaiting_review ? 'Review' : 'Details'}
                  </button>
                </td>
              </tr>,
              open === r.id && (
                <tr key={`${r.id}-panel`}>
                  <td colSpan={6} className="p-0">
                    <ReviewPanel report={r} onClose={() => setOpen(null)} onDone={() => (setOpen(null), load(), onChanged())} />
                  </td>
                </tr>
              ),
            ])}
          </Table>
          {res.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
        </>
      )}
    </div>
  )
}

// ------------------------------------------------------------------ inspections

function ScheduleForm({ onSaved }) {
  const toast = useToast()
  const [collectors, setCollectors] = useState([])
  const [f, setF] = useState({ codes: '', area: '', bin_type: '', every_days: 14, next_due_on: new Date().toISOString().slice(0, 10), collector_id: '' })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  useEffect(() => {
    adminCollectors({ per_page: 100 })
      .then((r) => setCollectors(r.data ?? []))
      .catch(() => setCollectors([]))
  }, [])
  const set = (k, v) => setF((x) => ({ ...x, [k]: v }))
  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      const ids = f.codes.split(/[\s,]+/).map((x) => Number(x)).filter(Boolean)
      const r = await adminSetInspectionSchedules({
        ...(ids.length ? { smart_bin_ids: ids } : { area: f.area || null, bin_type: f.bin_type || null }),
        every_days: Number(f.every_days),
        next_due_on: f.next_due_on,
        collector_id: f.collector_id ? Number(f.collector_id) : null,
      })
      toast(`Inspection schedule set for ${r.bins} ${r.bins === 1 ? 'bin' : 'bins'}`)
      onSaved()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <form onSubmit={submit} className="grid gap-2 rounded-xl bg-ink/[0.03] p-3 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_90px_150px_1fr_auto]" aria-label="Set an inspection schedule">
      <input value={f.codes} onChange={(e) => set('codes', e.target.value)} placeholder="Bin ids (e.g. 3, 7) or…" aria-label="Bin ids" className={inputClass()} />
      <input value={f.area} onChange={(e) => set('area', e.target.value)} disabled={!!f.codes.trim()} placeholder="…an area" aria-label="Area" className={inputClass()} />
      <select value={f.bin_type} onChange={(e) => set('bin_type', e.target.value)} disabled={!!f.codes.trim()} aria-label="Bin type" className={inputClass()}>
        <option value="">…and / or a type</option>
        {BIN_TYPES.map(([v, l]) => (
          <option key={v} value={v}>
            {l}
          </option>
        ))}
      </select>
      <label className="flex items-center gap-1 text-xs text-ink/70">
        Every
        <input type="number" min={1} max={365} required value={f.every_days} onChange={(e) => set('every_days', e.target.value)} aria-label="Every N days" className={`${inputClass()} !w-16`} />
        days
      </label>
      <input type="date" required value={f.next_due_on} onChange={(e) => set('next_due_on', e.target.value)} aria-label="First due date" className={inputClass()} />
      <select value={f.collector_id} onChange={(e) => set('collector_id', e.target.value)} aria-label="Collector" className={inputClass()}>
        <option value="">Any collector</option>
        {collectors.map((c) => (
          <option key={c.id} value={c.id}>
            {c.user?.name ?? c.employee_code}
          </option>
        ))}
      </select>
      <button type="submit" disabled={busy} className="btn-primary px-4 py-2 text-xs disabled:opacity-50">
        {busy ? 'Saving…' : 'Set schedule'}
      </button>
      <div className="sm:col-span-2 lg:col-span-7">
        <FormError message={error} />
      </div>
    </form>
  )
}

function InspectionsTab({ filters, version, onChanged }) {
  const toast = useToast()
  const [status, setStatus] = useState('due')
  const [page, setPage] = useState(1)
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [showForm, setShowForm] = useState(false)
  const load = useCallback(() => {
    adminBinInspections({ ...filters, status, page, per_page: 15 })
      .then((r) => (setRes(r), setError('')))
      .catch((e) => setError(e.message))
  }, [filters, status, page])
  useEffect(() => {
    load()
  }, [load, version])
  useEffect(() => setPage(1), [status, filters])

  const act = async (work, message) => {
    try {
      await work()
      toast(message)
      load()
      onChanged()
    } catch (err) {
      toast(firstError(err))
    }
  }

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-2">
        <select value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Which inspections" className={`${inputClass()} w-auto`}>
          <option value="due">Due (overdue first)</option>
          <option value="overdue">Overdue</option>
          <option value="completed">Completed</option>
          <option value="skipped">Skipped</option>
          <option value="all">All</option>
        </select>
        <button type="button" onClick={() => setShowForm((s) => !s)} className="btn-outline px-4 py-2 text-xs">
          {showForm ? 'Close' : 'Set an inspection schedule'}
        </button>
      </div>
      {showForm && <ScheduleForm onSaved={() => (setShowForm(false), load(), onChanged())} />}
      {error ? (
        <FormError message={error} />
      ) : !res ? (
        <div className="h-40 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
      ) : (
        <>
          <Table head={['Bin', 'Due', 'State', 'Collector', 'Result', '']} empty={res.data.length === 0 && 'No inspections here.'}>
            {res.data.map((i) => (
              <tr key={i.id}>
                <td className={td}>
                  <Link to={`/admin/smart-bins/${i.bin?.id}`} className="font-semibold text-forest underline">
                    {i.bin?.bin_code}
                  </Link>
                  <p className="text-ink/60">{i.bin?.location_text}</p>
                </td>
                <td className={td}>{i.due_on}</td>
                <td className={td}>
                  <span className={i.overdue ? 'font-semibold text-red-800' : ''}>
                    {i.overdue ? '⚠ ' : ''}
                    {i.status_label}
                  </span>
                  {i.inspected_at && <p className="text-ink/55">{fmtWhen(i.inspected_at)}</p>}
                </td>
                <td className={td}>{i.collector?.name ?? 'Any'}</td>
                <td className={td}>
                  {i.result_label ?? '–'}
                  {i.fill_percentage != null && <p className="text-ink/55">level {i.fill_percentage}%</p>}
                  {i.notes && <p className="text-ink/55">“{i.notes}”</p>}
                </td>
                <td className={`${td} space-y-1`}>
                  {i.status === 'due' && (
                    <button type="button" onClick={() => { const reason = window.prompt('Why skip this inspection?'); if (reason?.trim()) act(() => adminSkipInspection(i.id, reason.trim()), 'Inspection skipped') }} className="block font-semibold text-forest underline">
                      Skip
                    </button>
                  )}
                  {i.cleaning_suggested && !i.maintenance_record_id && (
                    <button type="button" onClick={() => act(() => adminScheduleInspectionCleaning(i.id, {}), 'Cleaning job scheduled')} className="block font-semibold text-forest underline">
                      Schedule cleaning
                    </button>
                  )}
                  {i.maintenance_record_id && <span className="text-ink/55">Cleaning scheduled</span>}
                  {i.problem_report_id && <span className="block text-ink/55">Problem report #{i.problem_report_id}</span>}
                </td>
              </tr>
            ))}
          </Table>
          {res.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
        </>
      )}
    </div>
  )
}

// ------------------------------------------------------------------ estimates

function EstimatesTab({ filters, version }) {
  const [page, setPage] = useState(1)
  const [acc, setAcc] = useState(null)
  const [current, setCurrent] = useState(null)
  const [error, setError] = useState('')
  useEffect(() => {
    Promise.all([adminEstimateAccuracy({ ...filters, page, per_page: 15 }), adminBinEstimates({ ...filters, status: 'estimated', per_page: 15 })])
      .then(([a, c]) => (setAcc(a), setCurrent(c), setError('')))
      .catch((e) => setError(e.message))
  }, [filters, page, version])
  if (error) return <FormError message={error} />
  if (!acc || !current) return <div className="h-40 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
  const s = acc.meta?.summary ?? {}
  return (
    <div className="space-y-4">
      <p className="text-xs text-ink/65">
        Estimates come from past readings only (median fill rate). They are never saved as readings and never change a bin&apos;s status. Below: what the estimate said for the moment of the next real reading, against that reading.
      </p>
      <dl className="grid grid-cols-2 gap-2 sm:grid-cols-4">
        {[
          ['Checks', s.checks ?? 0],
          ['Average miss', s.mean_absolute_error == null ? '–' : `${s.mean_absolute_error} pts`],
          ['Within 10 points', s.within_10_points_percent == null ? '–' : `${s.within_10_points_percent}%`],
          ['Bias', s.bias == null ? '–' : `${s.bias > 0 ? '+' : ''}${s.bias} pts`],
        ].map(([k, v]) => (
          <div key={k} className="rounded-xl bg-ink/[0.03] p-3">
            <dt className="text-[11px] text-ink/60">{k}</dt>
            <dd className="text-lg font-semibold tabular-nums text-forest">{v}</dd>
          </div>
        ))}
      </dl>
      <Table head={['Bin', 'Estimated', 'Real reading', 'Miss', 'Hours ahead', 'Confidence', 'When']} empty={acc.data.length === 0 && 'No comparisons yet: they appear as real readings arrive after an estimate.'}>
        {acc.data.map((c) => (
          <tr key={c.id}>
            <td className={td}>{c.bin?.bin_code}</td>
            <td className={td}>
              <span className="rounded border border-dashed border-[#1E5B6E]/45 px-1 text-[#1E5B6E]">Estimated {c.estimated_level}%</span>
            </td>
            <td className={`${td} font-semibold`}>{c.actual_level}%</td>
            <td className={`${td} tabular-nums`}>
              {c.error > 0 ? '+' : ''}
              {c.error}
            </td>
            <td className={td}>{c.hours_ahead}</td>
            <td className={td}>{c.confidence ?? '–'}</td>
            <td className={td}>{fmtWhen(c.reading_at ?? c.created_at)}</td>
          </tr>
        ))}
      </Table>
      {acc.meta?.pagination?.last_page > 1 && <Pager pagination={acc.meta.pagination} onPage={setPage} />}
      <h3 className="pt-2 text-sm font-semibold text-forest">Current estimates</h3>
      <Table head={['Bin', 'Real level', 'Estimate', 'Full around', 'Confidence']} empty={current.data.length === 0 && 'No bin has enough readings for an estimate yet.'}>
        {current.data.map((r) => (
          <tr key={r.bin.id}>
            <td className={td}>{r.bin.bin_code}</td>
            <td className={td}>
              {r.fill_percentage == null ? '–' : `${r.fill_percentage}%`}
              <p className="text-ink/55">{fmtWhen(r.last_reading_at)}</p>
            </td>
            <td className={td}>
              <EstimateNote estimate={r.estimate} compact />
            </td>
            <td className={td}>{r.estimate.full_reached ? 'already full' : fmtClock(r.estimate.full_at)}</td>
            <td className={td} title={r.estimate.confidence_reason}>
              {r.estimate.confidence}
            </td>
          </tr>
        ))}
      </Table>
    </div>
  )
}

// ------------------------------------------------------------------ page

/** /admin/bin-monitoring (STEP 15): cards, needs attention, map and tables, refreshed while visible. */
export default function AdminBinMonitoring() {
  const { user } = useAuth()
  const can = hasPermission(user, 'smart-bins.manage')
  const [area, setArea] = useState('')
  const [filters, setFilters] = useState({ area: '', bin_type: '', waste_category_id: '' })
  const [categories, setCategories] = useState([])
  const [data, setData] = useState(null)
  const [error, setError] = useState('')
  const [tab, setTab] = useState('reports')
  const [selected, setSelected] = useState(null)
  const [version, setVersion] = useState(0)
  const liveTimer = useRef(null)

  useEffect(() => {
    const t = setTimeout(() => setFilters((f) => ({ ...f, area: area.trim() })), 350)
    return () => clearTimeout(t)
  }, [area])
  useEffect(() => {
    if (!can || isDemoMode) return
    listWasteCategories({ per_page: 100 })
      .then((r) => setCategories(r.data ?? []))
      .catch(() => setCategories([]))
  }, [can])

  const key = JSON.stringify(Object.fromEntries(Object.entries(filters).filter(([, v]) => v)))
  // One object per filter change (the tables re-fetch only when it changes).
  const params = useMemo(() => JSON.parse(key), [key])
  const load = useCallback(() => {
    if (!can || isDemoMode) return
    binMonitoring(params)
      .then((d) => (setData(d), setError('')))
      .catch((e) => setError(e.message))
  }, [can, params])
  const refreshAll = useCallback(() => {
    load()
    setVersion((v) => v + 1)
  }, [load])
  useEffect(() => {
    load()
  }, [load])
  // Every 60 s while the tab is visible (never in the background), plus live bin changes.
  useVisibleInterval(refreshAll, (data?.refresh_seconds ?? 60) * 1000)
  useBinLive(() => {
    clearTimeout(liveTimer.current)
    liveTimer.current = setTimeout(refreshAll, 1200)
  })
  useEffect(() => () => clearTimeout(liveTimer.current), [])

  if (!can) {
    return (
      <DashboardShell active="Bin Monitoring">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>You need the smart bin management permission for this page.</p>
      </DashboardShell>
    )
  }

  const attention = data?.attention ?? []
  const focusBin = data?.bins.find((b) => b.id === selected)

  return (
    <DashboardShell active="Bin Monitoring">
      <div className="space-y-4">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">Bin monitoring</h1>
            <p className="text-sm text-ink/70">Real readings, residents&apos; reports, inspections and estimates from past readings. No sensors.</p>
          </div>
          <div className="flex items-center gap-2 text-xs text-ink/60" aria-live="polite">
            <span>Last refreshed {data ? new Date(data.refreshed_at).toLocaleTimeString('en-GB', { timeZone: 'Asia/Dhaka' }) : '…'}</span>
            <button type="button" onClick={refreshAll} className="btn-outline px-3 py-1.5 text-xs">
              Refresh
            </button>
          </div>
        </div>

        {isDemoMode ? (
          <p className={`${panel} p-6 text-sm text-ink/75`}>Bin monitoring needs the EcoCycle API.</p>
        ) : (
          <>
            <div className={`${panel} grid grid-cols-1 gap-2 p-3 sm:grid-cols-3`}>
              <input value={area} onChange={(e) => setArea(e.target.value)} placeholder="Area, upazila or district" aria-label="Area" className={inputClass()} />
              <select value={filters.bin_type} onChange={(e) => setFilters((f) => ({ ...f, bin_type: e.target.value }))} aria-label="Bin type" className={inputClass()}>
                <option value="">Any type</option>
                {BIN_TYPES.map(([v, l]) => (
                  <option key={v} value={v}>
                    {l}
                  </option>
                ))}
              </select>
              <select value={filters.waste_category_id} onChange={(e) => setFilters((f) => ({ ...f, waste_category_id: e.target.value }))} aria-label="Waste category" className={inputClass()}>
                <option value="">Any category</option>
                {categories.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.name}
                  </option>
                ))}
              </select>
            </div>

            {error && <FormError message={error} />}
            <dl className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
              {CARDS.map(([k, label, icon, tone]) => (
                <div key={k} className={`${panel} p-3`}>
                  <dt className="flex items-center gap-1 text-[11px] font-semibold text-ink/60">
                    <span aria-hidden="true" className={tone}>
                      {icon}
                    </span>
                    {label}
                  </dt>
                  <dd className={`text-2xl font-semibold tabular-nums ${tone || 'text-forest'}`}>{data ? data.summary[k] : '…'}</dd>
                </div>
              ))}
            </dl>

            <div className="grid gap-4 lg:grid-cols-[minmax(0,420px)_1fr]">
              <section className={`${panel} flex max-h-[560px] flex-col p-0`} aria-label="Needs attention">
                <h2 className="border-b border-ink/10 px-4 py-3 text-sm font-semibold text-forest">
                  Needs attention {data && <span className="font-normal text-ink/55">({attention.length})</span>}
                </h2>
                {!data ? (
                  <div className="m-4 h-64 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
                ) : attention.length === 0 ? (
                  <p className="p-6 text-center text-sm text-ink/60">Nothing needs attention right now. ✓</p>
                ) : (
                  <ol className="divide-y divide-ink/[0.06] overflow-y-auto">
                    {attention.map((a) => (
                      <li key={a.id}>
                        <button type="button" onClick={() => setSelected(a.id)} aria-pressed={selected === a.id} className={`w-full space-y-1 px-4 py-3 text-left transition hover:bg-ink/[0.03] ${selected === a.id ? 'bg-sage-50' : ''}`}>
                          <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0">
                              <p className="truncate text-sm font-semibold text-forest">
                                {a.bin_code} {a.name ? `· ${a.name}` : ''}
                              </p>
                              <p className="truncate text-[11px] text-ink/60">{a.location_text}</p>
                            </div>
                            <AttentionBadge reason={a.reason} />
                          </div>
                          <ul className="space-y-0.5">
                            {a.reasons.map((r) => (
                              <li key={r.key} className="text-[11px] text-ink/75">
                                <span aria-hidden="true">{ATTENTION[r.key]?.icon} </span>
                                {r.text}
                              </li>
                            ))}
                          </ul>
                          <div className="flex flex-wrap items-center gap-2 text-[11px] text-ink/60">
                            <span>Real level: {a.fill_percentage == null ? 'none yet' : `${a.fill_percentage}%`}</span>
                            <FreshnessBadge freshness={a.freshness} />
                          </div>
                          {a.estimate?.state === 'estimated' && <EstimateNote estimate={a.estimate} compact />}
                          {a.alerts?.length > 0 && (
                            <p className="flex flex-wrap items-center gap-1 text-[11px] text-ink/70">
                              {a.alerts.map((al) => (
                                <SeverityBadge key={al.id} severity={al.severity} />
                              ))}
                              <span>{a.alerts.length === 1 ? '1 open alert' : `${a.alerts.length} open alerts`}</span>
                            </p>
                          )}
                        </button>
                      </li>
                    ))}
                  </ol>
                )}
              </section>
              <section className={`${panel} flex flex-col overflow-hidden p-0`} aria-label="Map">
                <div className="h-[460px] min-h-[320px] flex-1">{data ? <BinsMap bins={data.bins} selectedId={selected} onSelect={setSelected} focus={focusBin} /> : <div className="h-full animate-pulse bg-ink/[0.04]" />}</div>
                <ul className="flex flex-wrap gap-x-4 gap-y-1 border-t border-ink/10 px-4 py-2 text-[11px] text-ink/70" aria-label="Map key">
                  {Object.entries(CONDITIONS).map(([k, c]) => (
                    <li key={k} className="flex items-center gap-1">
                      <span aria-hidden="true" className="inline-grid h-4 w-4 place-items-center rounded-full text-[9px] text-white" style={{ background: c.fill }}>
                        {c.icon}
                      </span>
                      {c.label}
                    </li>
                  ))}
                  <li className="flex items-center gap-1">
                    <span aria-hidden="true" className="inline-grid h-4 w-4 place-items-center rounded bg-[#C98A1F] text-[9px] font-bold text-white">
                      !
                    </span>
                    Square: report or problem waiting
                  </li>
                  <li className="flex items-center gap-1">
                    <span aria-hidden="true" className="inline-block h-4 w-4 rounded-full border-2 border-dashed border-ink" />
                    Dashed ring: no recent update
                  </li>
                </ul>
                {focusBin && (
                  <div className="flex flex-wrap items-center gap-2 border-t border-ink/10 px-4 py-2 text-xs">
                    <ConditionBadge condition={focusBin.condition} />
                    <span className="font-semibold text-forest">{focusBin.bin_code}</span>
                    <span className="text-ink/60">{focusBin.fill_percentage == null ? 'no reading yet' : `${focusBin.fill_percentage}% (real)`}</span>
                    <EstimateNote estimate={focusBin.estimate} compact />
                    <Link to={`/admin/smart-bins/${focusBin.id}`} className="ml-auto font-semibold text-forest underline">
                      Open bin
                    </Link>
                  </div>
                )}
              </section>
            </div>

            <section className={`${panel} p-4`}>
              <div className="mb-3 flex gap-1 overflow-x-auto rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Tables">
                {[
                  ['reports', `Resident reports${data?.summary.waiting_reports ? ` (${data.summary.waiting_reports})` : ''}`],
                  ['inspections', 'Inspections'],
                  ['estimates', 'Estimates vs. real readings'],
                ].map(([v, l]) => (
                  <button key={v} type="button" role="tab" aria-selected={tab === v} onClick={() => setTab(v)} className={`whitespace-nowrap rounded-full px-4 py-1.5 text-sm font-semibold ${tab === v ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
                    {l}
                  </button>
                ))}
              </div>
              {tab === 'reports' && <ReportsTab filters={params} version={version} onChanged={load} />}
              {tab === 'inspections' && <InspectionsTab filters={params} version={version} onChanged={load} />}
              {tab === 'estimates' && <EstimatesTab filters={params} version={version} />}
            </section>
          </>
        )}
      </div>
    </DashboardShell>
  )
}
