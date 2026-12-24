import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { adminApproveBinTask, adminAssignBinTask, adminBinTaskOptions, adminBinTaskToRoute, adminBinTasks, adminCancelBinTask, adminCreateBinTask, adminSmartBins, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { PriorityBadge, TASK_STATUS, TaskStatusBadge, useAlertLive } from '../components/bins/alertKit'
import { fmtWhen } from '../components/bins/binKit'
import { firstError } from '../components/bins/monitorKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { dhakaToday } from '../components/routes/routeKit'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'

/** A task made by hand: choose a bin in use, a reason, a priority and when it is due. */
function NewTask({ onDone, onCancel }) {
  const toast = useToast()
  const [search, setSearch] = useState('')
  const [bins, setBins] = useState([])
  const [f, setF] = useState({ smart_bin_id: '', reason: '', priority: 'normal', due_at: '' })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  useEffect(() => {
    const t = setTimeout(() => {
      adminSmartBins({ search: search.trim() || undefined, per_page: 20 })
        .then((r) => setBins(r.data.filter((b) => b.status === 'active' || b.status === 'full')))
        .catch(() => setBins([]))
    }, 300)
    return () => clearTimeout(t)
  }, [search])
  const set = (k, v) => setF((x) => ({ ...x, [k]: v }))
  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await adminCreateBinTask({ ...f, smart_bin_id: Number(f.smart_bin_id), due_at: f.due_at || null })
      toast('Collection task created')
      onDone()
    } catch (err) {
      setError(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <form onSubmit={submit} className={`${panel} grid gap-2 p-4 sm:grid-cols-2`} aria-label="New collection task">
      <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Find a bin (code, name, place)" aria-label="Find a bin" className={inputClass()} />
      <select required value={f.smart_bin_id} onChange={(e) => set('smart_bin_id', e.target.value)} aria-label="Bin" className={inputClass()}>
        <option value="">Choose a bin in use *</option>
        {bins.map((b) => (
          <option key={b.id} value={b.id}>
            {b.bin_code} · {b.name || b.location_text} · {b.fill_percentage == null ? 'no reading' : `${b.fill_percentage}%`}
          </option>
        ))}
      </select>
      <input required value={f.reason} onChange={(e) => set('reason', e.target.value)} maxLength={255} placeholder="Reason *" aria-label="Reason" className={`${inputClass()} sm:col-span-2`} />
      <select value={f.priority} onChange={(e) => set('priority', e.target.value)} aria-label="Priority" className={inputClass()}>
        <option value="normal">Normal priority</option>
        <option value="high">! High priority</option>
        <option value="urgent">⚠ Urgent</option>
      </select>
      <label className="flex items-center gap-2 text-xs text-ink/70">
        Due
        <input type="datetime-local" value={f.due_at} onChange={(e) => set('due_at', e.target.value)} aria-label="Due" className={`${inputClass()} flex-1`} />
      </label>
      <FormError message={error} />
      <div className="flex gap-2 sm:col-span-2">
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
          Close
        </button>
        <button type="submit" disabled={busy} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
          {busy ? 'Creating…' : 'Create task'}
        </button>
      </div>
    </form>
  )
}

/** Assign to a collector (and vehicle), or add to a route, on a date. Loads, limits and capacity are checked by the API. */
function PlanPanel({ task, onDone }) {
  const toast = useToast()
  const [date, setDate] = useState(task.planned_date || dhakaToday())
  const [slot, setSlot] = useState(task.time_slot?.id ? String(task.time_slot.id) : '')
  const [opts, setOpts] = useState(null)
  const [f, setF] = useState({ collector_id: task.collector?.id ?? '', vehicle_id: task.vehicle?.id ?? '', route_id: '' })
  const [busy, setBusy] = useState('')
  const [error, setError] = useState('')
  useEffect(() => {
    adminBinTaskOptions({ date, pickup_time_slot_id: slot || undefined })
      .then(setOpts)
      .catch((e) => setError(e.message))
  }, [date, slot])
  const run = async (label, work, message) => {
    setBusy(label)
    setError('')
    try {
      await work()
      toast(message)
      onDone()
    } catch (err) {
      setError(Object.values(err?.fields || {}).join(' ') || err.message)
    } finally {
      setBusy('')
    }
  }
  return (
    <div className="space-y-3 rounded-xl bg-ink/[0.03] p-3">
      <div className="grid gap-2 sm:grid-cols-2">
        <input type="date" value={date} min={dhakaToday()} onChange={(e) => setDate(e.target.value)} aria-label="Date" className={inputClass()} />
        <select value={slot} onChange={(e) => setSlot(e.target.value)} aria-label="Time slot" className={inputClass()}>
          <option value="">Any time that day</option>
          {opts?.slots.map((s) => (
            <option key={s.id} value={s.id}>
              {s.name} {s.window}
            </option>
          ))}
        </select>
      </div>
      {!opts ? (
        <div className="h-16 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
      ) : (
        <>
          <fieldset className="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
            <legend className="mb-1 text-xs font-semibold text-forest">Give it to a collector</legend>
            <select value={f.collector_id} onChange={(e) => setF((x) => ({ ...x, collector_id: e.target.value }))} aria-label="Collector" className={inputClass()}>
              <option value="">Choose a collector</option>
              {opts.collectors.map((c) => (
                <option key={c.id} value={c.id} disabled={!c.available}>
                  {c.name} · {c.day_load} jobs that day{c.available ? '' : ' (full)'}
                </option>
              ))}
            </select>
            <select value={f.vehicle_id} onChange={(e) => setF((x) => ({ ...x, vehicle_id: e.target.value }))} aria-label="Vehicle" className={inputClass()}>
              <option value="">No vehicle (on foot / hand cart)</option>
              {opts.vehicles.map((v) => (
                <option key={v.id} value={v.id} disabled={!v.available}>
                  {v.vehicle_code} · {v.load_kg}/{v.capacity_kg} kg (estimate){v.available ? '' : ` · ${v.unavailable_reason}`}
                </option>
              ))}
            </select>
            <button
              type="button"
              disabled={!f.collector_id || !!busy}
              onClick={() =>
                run('assign', () => adminAssignBinTask(task.id, { collector_id: Number(f.collector_id), vehicle_id: f.vehicle_id ? Number(f.vehicle_id) : null, planned_date: date, pickup_time_slot_id: slot ? Number(slot) : null }), 'Task assigned')
              }
              className="btn-primary px-4 py-2 text-xs disabled:opacity-50"
            >
              {busy === 'assign' ? 'Checking…' : 'Assign'}
            </button>
          </fieldset>
          <fieldset className="grid gap-2 sm:grid-cols-[1fr_auto]">
            <legend className="mb-1 text-xs font-semibold text-forest">Or add it to a route that day</legend>
            <select value={f.route_id} onChange={(e) => setF((x) => ({ ...x, route_id: e.target.value }))} aria-label="Route" className={inputClass()}>
              <option value="">{opts.routes.length ? 'Choose a route' : 'No draft or assigned routes that day'}</option>
              {opts.routes.map((r) => (
                <option key={r.id} value={r.id}>
                  {r.route_code} · {r.name} · {r.stops} stops · {r.status}
                  {r.collector ? ` · ${r.collector}` : ''}
                </option>
              ))}
            </select>
            <button type="button" disabled={!f.route_id || !!busy} onClick={() => run('route', () => adminBinTaskToRoute(task.id, Number(f.route_id)), 'Added to the route as a bin stop')} className="btn-outline px-4 py-2 text-xs disabled:opacity-50">
              {busy === 'route' ? 'Adding…' : 'Add to route'}
            </button>
          </fieldset>
          <p className="text-[11px] text-ink/55">Loads are estimates: bin capacity × last real level × kg per litre of its waste. The collector's limits and the vehicle's load with its pickups are checked.</p>
        </>
      )}
      <FormError message={error} />
    </div>
  )
}

function TaskRow({ task, onChanged }) {
  const toast = useToast()
  const [panelOpen, setPanelOpen] = useState(null) // plan | cancel
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const act = async (work, message) => {
    setBusy(true)
    try {
      await work()
      toast(message)
      setPanelOpen(null)
      onChanged()
    } catch (err) {
      toast(firstError(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <li className={`${panel} space-y-2 p-3 ${task.priority === 'urgent' ? 'border-l-4 border-l-red-600' : task.priority === 'high' ? 'border-l-4 border-l-[#C98A1F]' : ''}`}>
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0 space-y-1">
          <p className="flex flex-wrap items-center gap-2 text-xs">
            <span className="font-semibold text-ink/60">{task.task_code}</span>
            <PriorityBadge priority={task.priority} />
            <TaskStatusBadge status={task.status} label={task.status_label} />
            {task.overdue && <span className="font-semibold text-red-800">⏰ Overdue</span>}
            {task.created_automatically && <span className="text-ink/50">Automatic</span>}
          </p>
          <p className="font-semibold text-forest">
            <Link to={`/admin/smart-bins/${task.bin?.id}`} className="underline">
              {task.bin?.bin_code}
            </Link>{' '}
            {task.bin?.name ? `· ${task.bin.name}` : ''}
          </p>
          <p className="text-xs text-ink/65">{task.bin?.location_text}</p>
          <p className="text-xs text-ink/65">
            {task.reason} · due {fmtWhen(task.due_at)}
            {task.estimated_load_kg != null && ` · about ${Math.round(task.estimated_load_kg)} kg (estimate)`}
          </p>
          {(task.collector || task.route) && (
            <p className="text-xs text-ink/65">
              {task.planned_date && `${task.planned_date} · `}
              {task.collector?.name}
              {task.vehicle && ` · ${task.vehicle.vehicle_code}`}
              {task.route && (
                <>
                  {' · '}
                  <Link to={`/admin/collection-routes/${task.route.id}`} className="font-semibold text-forest underline">
                    route {task.route.route_code}, stop {task.route.position}
                  </Link>
                </>
              )}
            </p>
          )}
          {task.failure_reason && task.status === 'failed' && <p className="text-xs text-red-800">Not done: {task.failure_reason} · plan it again</p>}
          {task.cancellation_reason && <p className="text-xs text-ink/55">Cancelled: {task.cancellation_reason}</p>}
          {task.status === 'completed' && (
            <p className="text-xs text-[#2F6B2A]">
              Emptied {fmtWhen(task.completed_at)}
              {task.collected_weight != null && ` · ${task.collected_weight} kg`}
              {task.proof_photo_url && (
                <>
                  {' · '}
                  <a href={task.proof_photo_url} target="_blank" rel="noopener noreferrer" className="underline">
                    photo
                  </a>
                </>
              )}
            </p>
          )}
        </div>
        <div className="flex shrink-0 flex-wrap gap-1">
          {task.can.approve && (
            <button type="button" disabled={busy} onClick={() => act(() => adminApproveBinTask(task.id), 'Task approved')} className="btn-primary px-3 py-1.5 text-xs disabled:opacity-50">
              Approve
            </button>
          )}
          {task.can.plan && !task.route && (
            <button type="button" onClick={() => setPanelOpen(panelOpen === 'plan' ? null : 'plan')} className="btn-outline px-3 py-1.5 text-xs">
              {task.status === 'planned' ? 'Change plan' : 'Plan'}
            </button>
          )}
          {task.can.cancel && (
            <button type="button" onClick={() => setPanelOpen(panelOpen === 'cancel' ? null : 'cancel')} className="px-3 py-1.5 text-xs font-semibold text-red-700 underline">
              Cancel
            </button>
          )}
        </div>
      </div>
      {panelOpen === 'plan' && <PlanPanel task={task} onDone={() => (setPanelOpen(null), onChanged())} />}
      {panelOpen === 'cancel' && (
        <div className="flex flex-col gap-2 sm:flex-row">
          <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="Why cancel it? *" aria-label="Reason" className={`${inputClass()} flex-1`} />
          <button type="button" disabled={busy || !reason.trim()} onClick={() => act(() => adminCancelBinTask(task.id, reason.trim()), 'Task cancelled')} className="rounded-full bg-red-700 px-4 py-2 text-xs font-semibold text-white disabled:opacity-50">
            Cancel task
          </button>
        </div>
      )}
    </li>
  )
}

/** /admin/bin-collection-tasks (STEP 16): emptying jobs for bins (not residents' pickups). Live. */
export default function AdminBinCollectionTasks() {
  const { user } = useAuth()
  const can = hasPermission(user, 'smart-bins.manage')
  const [status, setStatus] = useState('active')
  const [priority, setPriority] = useState('')
  const [page, setPage] = useState(1)
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [creating, setCreating] = useState(false)

  const load = useCallback(() => {
    if (!can || isDemoMode) return
    adminBinTasks({ status, priority: priority || undefined, page, per_page: 20 })
      .then((r) => (setRes(r), setError('')))
      .catch((e) => setError(e.message))
  }, [can, status, priority, page])
  useEffect(() => {
    load()
  }, [load])
  useEffect(() => setPage(1), [status, priority])
  useAlertLive(load, ['task'], can && !isDemoMode)

  if (!can) {
    return (
      <DashboardShell active="Bin Tasks">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>You need the smart bin management permission for this page.</p>
      </DashboardShell>
    )
  }
  const counts = res?.meta?.counts ?? {}

  return (
    <DashboardShell active="Bin Tasks">
      <div className="space-y-4">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="font-serif text-3xl text-forest">Bin collection tasks</h1>
            <p className="text-sm text-ink/70">Emptying jobs for bins. Full bins get one due in 24 h, overflowing bins one due in 6 h. These are not residents' pickups.</p>
          </div>
          <div className="flex gap-2">
            <Link to="/admin/smart-bin-alerts" className="btn-outline px-4 py-2 text-xs">
              Bin alerts
            </Link>
            <button type="button" onClick={() => setCreating((x) => !x)} className="btn-primary px-4 py-2 text-xs">
              {creating ? 'Close' : 'New task'}
            </button>
          </div>
        </div>

        {res?.meta?.mode && (
          <p className={`rounded-2xl px-4 py-3 text-sm ring-1 ${res.meta.mode === 'approve' ? 'bg-[#FDF3E1] text-[#7A4A05] ring-[#E9A23B]/40' : 'bg-[#E3EED8] text-[#2F6B2A] ring-[#2F6B2A]/25'}`} role="status">
            <span className="font-semibold">Mode: {res.meta.mode === 'approve' ? 'Approve' : 'Automatic'}.</span> {res.meta.mode_label}. (Set BIN_TASK_MODE in the backend .env.)
          </p>
        )}
        {creating && <NewTask onCancel={() => setCreating(false)} onDone={() => (setCreating(false), load())} />}

        <div className="flex flex-wrap gap-2">
          <div className="flex flex-wrap gap-1 rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Which tasks">
            {[['active', 'Active'], ['pending', TASK_STATUS.pending.label], ['failed', 'Failed'], ['completed', 'Completed'], ['cancelled', 'Cancelled'], ['all', 'All']].map(([v, l]) => (
              <button key={v} type="button" role="tab" aria-selected={status === v} onClick={() => setStatus(v)} className={`rounded-full px-3 py-1.5 text-xs font-semibold ${status === v ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
                {l}
                {v !== 'active' && v !== 'all' && counts[v] ? ` (${counts[v]})` : ''}
              </button>
            ))}
          </div>
          <select value={priority} onChange={(e) => setPriority(e.target.value)} aria-label="Priority" className={`${inputClass()} w-auto`}>
            <option value="">Any priority</option>
            <option value="urgent">⚠ Urgent</option>
            <option value="high">! High</option>
            <option value="normal">Normal</option>
          </select>
        </div>

        {isDemoMode ? (
          <p className={`${panel} p-6 text-sm text-ink/75`}>Bin tasks need the EcoCycle API.</p>
        ) : error ? (
          <FormError message={error} />
        ) : !res ? (
          <div className={`${panel} h-[300px] animate-pulse`} aria-busy="true" />
        ) : res.data.length === 0 ? (
          <p className={`${panel} p-8 text-center text-sm text-ink/65`}>No tasks here.</p>
        ) : (
          <>
            <ul className="space-y-2">
              {res.data.map((t) => (
                <TaskRow key={t.id} task={t} onChanged={load} />
              ))}
            </ul>
            {res.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
          </>
        )}
      </div>
    </DashboardShell>
  )
}
