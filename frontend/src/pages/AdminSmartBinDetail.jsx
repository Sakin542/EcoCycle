import { useCallback, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import {
  adminAddSmartBinReading,
  adminArchiveSmartBin,
  adminBinMaintenanceAction,
  adminBinProblemStatus,
  adminBinProblemToMaintenance,
  adminResolveOverflow,
  adminRestoreSmartBin,
  adminScheduleBinMaintenance,
  adminSmartBin,
  adminSmartBinEmptied,
  adminSmartBinMaintenance,
  adminSmartBinOverflows,
  adminSmartBinProblems,
  adminSmartBinReadings,
  adminSmartBinStatus,
  downloadSmartBinHistory,
  isDemoMode,
  listWasteCategories,
  staffReportBinProblem,
} from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { BinsMap, BinStatusBadge, ConditionBadge, FillHistoryChart, LastUpdated, LevelBar, MAINTENANCE_TYPES, PROBLEM_TYPES, fmtWhen, useBinLive } from '../components/bins/binKit'
import DashboardShell, { fillColumn, panel } from '../components/dashboard/DashboardShell'
import { formatDate } from '../components/reports/reportKit'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { BinForm } from './AdminSmartBins'
import { BinOpenAlerts } from '../components/bins/alertKit'

const firstError = (err) => Object.values(err?.fields || {})[0] || err?.message || 'Something went wrong.'
const dhakaDate = (days = 0) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Dhaka' }).format(new Date(Date.now() + days * 86400000))

function Card({ title, aside, children, className = '' }) {
  return (
    <section className={`${panel} space-y-3 p-4 sm:p-5 ${className}`}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="font-serif text-xl text-forest">{title}</h2>
        {aside}
      </div>
      {children}
    </section>
  )
}

/** Staff add a level or mark the bin emptied (same rules as collectors). */
function LevelForm({ bin, onDone }) {
  const toast = useToast()
  const [level, setLevel] = useState('')
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const run = async (work, message) => {
    setBusy(true)
    setError('')
    try {
      const r = await work()
      toast(r.applied === false ? 'Saved in the history only: a newer level was already recorded' : message)
      setLevel('')
      setNote('')
      onDone()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  if (!bin.can.record_level) return <p className="text-xs text-ink/60">{bin.archived ? 'Restore the bin to record levels.' : 'An inactive bin cannot take readings. Activate it first.'}</p>
  return (
    <div className="space-y-2">
      <div className="flex flex-wrap items-end gap-2">
        <label className="text-xs font-semibold text-ink/70">
          Level %
          <input type="number" min={0} max={100} value={level} onChange={(e) => setLevel(e.target.value)} className={`${inputClass()} mt-1 w-24`} />
        </label>
        <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} placeholder="Note (e.g. correction)" aria-label="Note" className={`${inputClass()} min-w-[160px] flex-1`} />
        <button type="button" disabled={busy || level === ''} onClick={() => run(() => adminAddSmartBinReading(bin.id, { fill_percentage: Number(level), note: note || null }), 'Level saved')} className="btn-primary px-4 py-2 text-xs disabled:opacity-50">
          Save level
        </button>
        <button type="button" disabled={busy} onClick={() => run(() => adminSmartBinEmptied(bin.id, note), 'Marked as emptied')} className="btn-outline px-4 py-2 text-xs">
          Mark as emptied
        </button>
      </div>
      <p className="text-[11px] text-ink/55">History cannot be edited. To correct a wrong value, save a new level with a note.</p>
      <FormError message={error} />
    </div>
  )
}

function History({ bin, refresh }) {
  const [from, setFrom] = useState(dhakaDate(-13))
  const [to, setTo] = useState(dhakaDate())
  const [data, setData] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    let live = true
    adminSmartBinReadings(bin.id, { from, to, per_page: 200 })
      .then((r) => live && (setData(r.data), setError('')))
      .catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [bin.id, from, to, refresh])

  return (
    <Card title="Fill-level history">
      {
        <div className="flex flex-wrap items-center gap-2">
          <input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} aria-label="From" className={`${inputClass()} !w-40 py-1.5`} />
          <input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} aria-label="To" className={`${inputClass()} !w-40 py-1.5`} />
          <button
            type="button"
            disabled={busy}
            onClick={async () => {
              setBusy(true)
              try {
                await downloadSmartBinHistory(bin.id, { from, to })
              } catch (e) {
                setError(e.message)
              } finally {
                setBusy(false)
              }
            }}
            className="btn-outline px-3 py-1.5 text-xs"
          >
            CSV
          </button>
        </div>
      }
      {error ? (
        <FormError message={error} />
      ) : !data ? (
        <div className="h-[220px] animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
      ) : (
        <>
          <FillHistoryChart readings={data} />
          {data.length > 0 && (
            <div className="max-h-[260px] overflow-auto rounded-xl ring-1 ring-ink/[0.06]">
              <table className="w-full min-w-[480px] text-sm">
                <thead className="sticky top-0 bg-[#FBFAF5] text-left text-xs text-ink/55">
                  <tr>
                    {['When', 'Level', 'Source', 'By', 'Note'].map((h) => (
                      <th key={h} scope="col" className="px-3 py-2 font-semibold">
                        {h}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  {data.map((r) => (
                    <tr key={r.id} className="border-t border-ink/[0.06]">
                      <td className="px-3 py-1.5 text-xs">{fmtWhen(r.recorded_at)}</td>
                      <td className="px-3 py-1.5 tabular-nums font-semibold">{r.fill_percentage}%</td>
                      <td className="px-3 py-1.5 text-xs">{r.source === 'emptied' ? 'Emptied' : 'Entered'}</td>
                      <td className="px-3 py-1.5 text-xs">{r.recorded_by}</td>
                      <td className="px-3 py-1.5 text-xs text-ink/65">{r.note}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </>
      )}
    </Card>
  )
}

function Overflows({ bin, list, onChanged }) {
  const toast = useToast()
  const [error, setError] = useState('')
  if (!list) return null
  return (
    <Card title="Overflow events">
      {list.length === 0 ? (
        <p className="text-sm text-ink/60">No overflows recorded.</p>
      ) : (
        <ul className="space-y-2">
          {list.map((e) => (
            <li key={e.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white/70 p-3 text-sm ring-1 ring-ink/[0.06]">
              <span>
                <span className="font-semibold">{e.open ? '⚠ Overflowing now' : 'Resolved'}</span>
                <span className="text-ink/60">
                  {' '}
                  · {e.cause === 'reported' ? `reported${e.reported_by ? ` by ${e.reported_by}` : ''}` : `level reached ${e.highest_level}%`} · since {fmtWhen(e.started_at)}
                  {e.resolved_at && ` · resolved ${fmtWhen(e.resolved_at)}${e.resolved_by ? ` by ${e.resolved_by}` : ''}`}
                </span>
                {e.note && <span className="block text-xs text-ink/55">{e.note}</span>}
              </span>
              {e.open && (
                <button
                  type="button"
                  onClick={() =>
                    adminResolveOverflow(bin.id, e.id, 'Resolved by staff.')
                      .then(() => (toast('Overflow resolved'), onChanged()))
                      .catch((err) => setError(firstError(err)))
                  }
                  className="btn-outline px-3 py-1 text-xs"
                >
                  Resolve
                </button>
              )}
            </li>
          ))}
        </ul>
      )}
      <FormError message={error} />
    </Card>
  )
}

function Maintenance({ bin, list, onChanged }) {
  const toast = useToast()
  const [form, setForm] = useState(null)
  const [cost, setCost] = useState({})
  const [error, setError] = useState('')
  const act = (work, message) =>
    work()
      .then(() => (toast(message), setError(''), setForm(null), onChanged()))
      .catch((err) => setError(firstError(err)))
  if (!list) return null
  return (
    <Card
      title="Maintenance"
      aside={
        !bin.archived &&
        !form && (
          <button type="button" onClick={() => setForm({ type: 'cleaning', scheduled_for: dhakaDate(1), notes: '' })} className="btn-outline px-3 py-1.5 text-xs">
            Schedule a job
          </button>
        )
      }
    >
      {form && (
        <div className="grid grid-cols-1 gap-2 rounded-xl bg-white/70 p-3 ring-1 ring-ink/10 sm:grid-cols-[1fr_1fr_2fr_auto]">
          <select value={form.type} onChange={(e) => setForm((f) => ({ ...f, type: e.target.value }))} aria-label="Job type" className={inputClass()}>
            {MAINTENANCE_TYPES.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
          <input type="date" value={form.scheduled_for} onChange={(e) => setForm((f) => ({ ...f, scheduled_for: e.target.value }))} aria-label="Planned for" className={inputClass()} />
          <input value={form.notes} onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))} placeholder="What needs doing" aria-label="Notes" className={inputClass()} />
          <div className="flex gap-2">
            <button type="button" onClick={() => setForm(null)} className="btn-outline px-3 py-2 text-xs">
              Back
            </button>
            <button type="button" onClick={() => act(() => adminScheduleBinMaintenance(bin.id, { ...form, notes: form.notes || null }), 'Job scheduled')} className="btn-primary px-3 py-2 text-xs">
              Save
            </button>
          </div>
        </div>
      )}
      {list.length === 0 ? (
        <p className="text-sm text-ink/60">No maintenance yet.</p>
      ) : (
        <ul className="space-y-2">
          {list.map((m) => (
            <li key={m.id} className="space-y-2 rounded-xl bg-white/70 p-3 text-sm ring-1 ring-ink/[0.06]">
              <p className="flex flex-wrap items-center gap-2">
                <span className="font-semibold">{m.type_label}</span>
                <span className="rounded-full bg-ink/[0.06] px-2 py-0.5 text-[11px] font-semibold">{m.status.replace('_', ' ')}</span>
                {m.problem_report_id && <span className="text-[11px] text-ink/55">from problem report #{m.problem_report_id}</span>}
              </p>
              <p className="text-xs text-ink/60">
                {m.scheduled_for && `Planned ${formatDate(m.scheduled_for)}`}
                {m.started_at && ` · started ${fmtWhen(m.started_at)}`}
                {m.completed_at && ` · done ${fmtWhen(m.completed_at)}`}
                {m.cost != null && ` · ৳${m.cost.toLocaleString('en-IN')}`}
                {m.assigned_to && ` · ${m.assigned_to.name}`}
              </p>
              {m.notes && <p className="text-xs text-ink/70">{m.notes}</p>}
              {['scheduled', 'in_progress'].includes(m.status) && (
                <div className="flex flex-wrap items-center gap-2">
                  {m.status === 'scheduled' && (
                    <button type="button" onClick={() => act(() => adminBinMaintenanceAction(bin.id, m.id, 'start'), 'Job started; the bin is in maintenance')} className="btn-primary px-3 py-1 text-xs">
                      Start
                    </button>
                  )}
                  {m.status === 'in_progress' && (
                    <>
                      <input type="number" min={0} step="0.01" value={cost[m.id] ?? ''} onChange={(e) => setCost((c) => ({ ...c, [m.id]: e.target.value }))} placeholder="Cost (BDT)" aria-label="Cost in BDT" className={`${inputClass()} w-32 py-1`} />
                      <button type="button" onClick={() => act(() => adminBinMaintenanceAction(bin.id, m.id, 'complete', { cost: cost[m.id] ? Number(cost[m.id]) : null }), 'Job completed')} className="btn-primary px-3 py-1 text-xs">
                        Complete
                      </button>
                    </>
                  )}
                  <button type="button" onClick={() => act(() => adminBinMaintenanceAction(bin.id, m.id, 'cancel', { reason: 'Cancelled by staff' }), 'Job cancelled')} className="rounded-full px-3 py-1 text-xs font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50">
                    Cancel
                  </button>
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
      <FormError message={error} />
    </Card>
  )
}

function Problems({ bin, list, onChanged }) {
  const toast = useToast()
  const [error, setError] = useState('')
  const [adding, setAdding] = useState(false)
  const [type, setType] = useState('damaged')
  const [text, setText] = useState('')
  const act = (work, message) =>
    work()
      .then((r) => (toast(r?.created === false ? 'This problem is already reported and open' : message), setError(''), setAdding(false), onChanged()))
      .catch((err) => setError(firstError(err)))
  if (!list) return null
  return (
    <Card
      title="Problem reports"
      aside={
        !bin.archived &&
        !adding && (
          <button type="button" onClick={() => setAdding(true)} className="btn-outline px-3 py-1.5 text-xs">
            Report a problem
          </button>
        )
      }
    >
      {adding && (
        <div className="grid grid-cols-1 gap-2 rounded-xl bg-white/70 p-3 ring-1 ring-ink/10 sm:grid-cols-[1fr_2fr_auto]">
          <select value={type} onChange={(e) => setType(e.target.value)} aria-label="Problem" className={inputClass()}>
            {PROBLEM_TYPES.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
          <input value={text} onChange={(e) => setText(e.target.value)} maxLength={1000} placeholder="What is wrong?" aria-label="Description" className={inputClass()} />
          <div className="flex gap-2">
            <button type="button" onClick={() => setAdding(false)} className="btn-outline px-3 py-2 text-xs">
              Back
            </button>
            <button type="button" onClick={() => act(() => staffReportBinProblem(bin.id, { type, description: text || null }), 'Problem reported')} className="btn-primary px-3 py-2 text-xs">
              Save
            </button>
          </div>
        </div>
      )}
      {list.length === 0 ? (
        <p className="text-sm text-ink/60">No problems reported.</p>
      ) : (
        <ul className="space-y-2">
          {list.map((p) => {
            const open = ['open', 'in_progress'].includes(p.status)
            return (
              <li key={p.id} className="space-y-2 rounded-xl bg-white/70 p-3 text-sm ring-1 ring-ink/[0.06]">
                <p className="flex flex-wrap items-center gap-2">
                  <span className="font-semibold">⚑ {p.type_label}</span>
                  <span className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ${open ? 'bg-red-50 text-red-800' : 'bg-ink/[0.06] text-ink/65'}`}>{p.status_label}</span>
                  <span className="text-[11px] text-ink/55">
                    {p.reported_by} · {fmtWhen(p.created_at)}
                  </span>
                </p>
                {p.description && <p className="text-xs text-ink/75">{p.description}</p>}
                {p.photo_url && (
                  <a href={p.photo_url} target="_blank" rel="noreferrer">
                    <img src={p.photo_url} alt={`Photo of the ${p.type_label.toLowerCase()} problem`} className="h-28 rounded-lg object-cover ring-1 ring-ink/10" />
                  </a>
                )}
                {p.resolution_note && <p className="text-xs text-ink/60">Outcome: {p.resolution_note}</p>}
                {open && (
                  <div className="flex flex-wrap gap-2">
                    {!p.maintenance && (
                      <button type="button" onClick={() => act(() => adminBinProblemToMaintenance(p.id, { type: p.type === 'lid_broken' || p.type === 'damaged' ? 'repair' : 'cleaning' }), 'Maintenance job created')} className="btn-outline px-3 py-1 text-xs">
                        Make a maintenance job
                      </button>
                    )}
                    <button type="button" onClick={() => act(() => adminBinProblemStatus(p.id, 'resolved', 'Resolved by staff.'), 'Report resolved')} className="btn-primary px-3 py-1 text-xs">
                      Resolve
                    </button>
                    <button type="button" onClick={() => act(() => adminBinProblemStatus(p.id, 'rejected', 'Not a problem on inspection.'), 'Report rejected')} className="rounded-full px-3 py-1 text-xs font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50">
                      Reject
                    </button>
                  </div>
                )}
              </li>
            )
          })}
        </ul>
      )}
      <FormError message={error} />
    </Card>
  )
}

/** /admin/smart-bins/:id (STEP 14): details, level, history, overflow, maintenance and problems, live. */
export default function AdminSmartBinDetail() {
  const { id } = useParams()
  const { user } = useAuth()
  const toast = useToast()
  const canManage = hasPermission(user, 'smart-bins.manage')
  const [bin, setBin] = useState(null)
  const [error, setError] = useState(null)
  const [overflows, setOverflows] = useState(null)
  const [jobs, setJobs] = useState(null)
  const [problems, setProblems] = useState(null)
  const [refresh, setRefresh] = useState(0)
  const [editing, setEditing] = useState(false)
  const [categories, setCategories] = useState([])
  const [busy, setBusy] = useState(false)

  const load = useCallback(() => {
    adminSmartBin(id)
      .then((b) => (setBin(b), setError(null)))
      .catch(setError)
    adminSmartBinOverflows(id).then(setOverflows).catch(() => {})
    adminSmartBinMaintenance(id).then(setJobs).catch(() => {})
    adminSmartBinProblems(id).then(setProblems).catch(() => {})
    setRefresh((r) => r + 1)
  }, [id])
  useEffect(() => {
    if (!isDemoMode && canManage) load()
  }, [load, canManage])
  useEffect(() => {
    if (editing && !categories.length) listWasteCategories({ per_page: 100 }).then((r) => setCategories(r.data ?? [])).catch(() => {})
  }, [editing, categories.length])

  // Live: any change to this bin, by anyone, reloads what the page shows.
  useBinLive((e) => {
    if (String(e.bin_id) === String(id)) load()
  })

  const act = async (work, message) => {
    setBusy(true)
    try {
      await work()
      toast(message)
      load()
    } catch (err) {
      toast(firstError(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <DashboardShell active="Smart Bins">
      <Link to="/admin/smart-bins" className="mb-3 inline-block text-xs font-semibold text-forest underline">
        ← All bins
      </Link>
      {!canManage ? (
        <p className={`${panel} p-8 text-center text-sm text-ink/70`}>You need the smart bin management permission for this page.</p>
      ) : isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Smart bins need the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error.status === 404 ? 'This bin does not exist.' : error.message} />
      ) : !bin ? (
        <div className={`${panel} h-[480px] animate-pulse`} aria-busy="true" />
      ) : editing ? (
        <BinForm bin={bin} categories={categories} onCancel={() => setEditing(false)} onSaved={() => (setEditing(false), load())} />
      ) : (
        <div className="space-y-4">
          <header className={`${panel} space-y-3 p-4 sm:p-5`}>
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div>
                <p className="text-xs font-semibold text-ink/50">
                  {bin.bin_code} · {bin.bin_type_label}
                  {bin.category && ` · ${bin.category.name}`} · {bin.capacity_litres} L
                </p>
                <h1 className="font-serif text-3xl text-forest">{bin.name || bin.bin_code}</h1>
                <p className="text-sm text-ink/65">{bin.location_text || 'No location details'}</p>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <ConditionBadge condition={bin.condition} size="lg" />
                <BinStatusBadge status={bin.status} label={bin.status_label} />
                {bin.archived && <span className="rounded-full bg-ink/[0.08] px-2.5 py-1 text-[11px] font-semibold text-ink/60">Archived</span>}
              </div>
            </div>
            <LevelBar bin={bin} large />
            <div className="flex flex-wrap gap-x-6 gap-y-1 text-xs text-ink/60">
              <LastUpdated bin={bin} className="" />
              <span>{bin.last_emptied_at ? `Last emptied ${fmtWhen(bin.last_emptied_at)}` : 'Not emptied yet'}</span>
              {bin.installed_at && <span>Installed {formatDate(bin.installed_at)}</span>}
              {bin.serial_number && <span>Serial {bin.serial_number}</span>}
              {(bin.manufacturer || bin.model) && <span>{[bin.manufacturer, bin.model].filter(Boolean).join(' ')}</span>}
            </div>
            <div className="flex flex-wrap gap-2 border-t border-ink/10 pt-3">
              {!bin.archived && (
                <button type="button" onClick={() => setEditing(true)} className="btn-outline px-4 py-1.5 text-xs">
                  Edit details
                </button>
              )}
              {!bin.archived && bin.status !== 'maintenance' && (
                <button type="button" disabled={busy} onClick={() => act(() => adminSmartBinStatus(bin.id, bin.status === 'inactive' ? 'active' : 'inactive'), bin.status === 'inactive' ? 'Bin activated' : 'Bin set inactive')} className="btn-outline px-4 py-1.5 text-xs">
                  {bin.status === 'inactive' ? 'Activate' : 'Set inactive'}
                </button>
              )}
              {bin.archived ? (
                <button type="button" disabled={busy} onClick={() => act(() => adminRestoreSmartBin(bin.id), 'Bin restored')} className="btn-primary px-4 py-1.5 text-xs">
                  Restore
                </button>
              ) : (
                <button type="button" disabled={busy} onClick={() => act(() => adminArchiveSmartBin(bin.id), 'Bin archived')} className="rounded-full bg-red-700 px-4 py-1.5 text-xs font-semibold text-white hover:bg-red-800">
                  Archive
                </button>
              )}
            </div>
          </header>

          <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]">
            <div className={`space-y-4 ${fillColumn}`}>
              {/* STEP 16: unresolved alerts of this bin, live. */}
              <Card title="Open alerts" aside={<Link to={`/admin/smart-bin-alerts?bin=${bin.id}`} className="text-xs font-semibold text-forest underline">All alerts</Link>}>
                <BinOpenAlerts binId={bin.id} />
              </Card>
              <Card title="Record a level">
                <LevelForm bin={bin} onDone={load} />
              </Card>
              <History bin={bin} refresh={refresh} />
              <Overflows bin={bin} list={overflows} onChanged={load} />
            </div>
            <div className={`space-y-4 ${fillColumn}`}>
              <section className={`${panel} overflow-hidden`} aria-label="Location">
                <div className="h-[240px]">
                  <BinsMap bins={[bin]} focus={bin} />
                </div>
                {bin.photo_url && <img src={bin.photo_url} alt={`Photo of ${bin.bin_code}`} className="h-40 w-full object-cover" />}
              </section>
              <Maintenance bin={bin} list={jobs} onChanged={load} />
              <Problems bin={bin} list={problems} onChanged={load} />
              {bin.notes && (
                <Card title="Notes">
                  <p className="whitespace-pre-line text-sm text-ink/75">{bin.notes}</p>
                </Card>
              )}
            </div>
          </div>
        </div>
      )}
    </DashboardShell>
  )
}
