import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import {
  adminBinTaskToRoute,
  adminBinTasks,
  adminAssignRoute,
  adminCancelRoute,
  adminCreateRoute,
  adminOptimizeRoute,
  adminReorderRoute,
  adminRoute,
  adminRouteLive,
  adminSchedulingOptions,
  adminUnroutedPickups,
  adminUpdateRoute,
  isDemoMode,
} from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import { useBinLive } from '../components/bins/binKit'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { formatDate } from '../components/reports/reportKit'
import { ProgressBar, RouteBadge, RouteMap, StopList, StopSummary, allErrors, dhakaToday, fmtKm, fmtMinutes, fmtTime, isStale, usePolling, useRouteLive, useTick } from '../components/routes/routeKit'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'
import { hasPermission } from '../components/waste/catalogue'

const LIVE_POLL_MS = 25000

function Card({ title, children, aside, className = '' }) {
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

function ErrorList({ errors }) {
  if (!errors?.length) return null
  return (
    <ul className="space-y-1 rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200" role="alert">
      {errors.map((e) => (
        <li key={e}>{e}</li>
      ))}
    </ul>
  )
}

/** Collectors, vehicles and slots for a date (and slot), from the Step 10 assignment options. */
function useOptions(date, slotId) {
  const [options, setOptions] = useState(null)
  useEffect(() => {
    if (isDemoMode || !date) return
    let live = true
    adminSchedulingOptions({ date, pickup_time_slot_id: slotId || undefined })
      .then((o) => live && setOptions(o))
      .catch(() => live && setOptions({ collectors: [], vehicles: [], slots: [] }))
    return () => {
      live = false
    }
  }, [date, slotId])
  return options
}

function PointFields({ prefix, label, value, onChange }) {
  const set = (k, v) => onChange({ ...value, [k]: v })
  return (
    <fieldset className="grid grid-cols-1 gap-2 sm:grid-cols-[1.3fr_1fr_1fr]">
      <legend className="mb-1 text-xs font-semibold text-ink/70">{label}</legend>
      <input value={value.label ?? ''} onChange={(e) => set('label', e.target.value)} placeholder="Name, e.g. Tejgaon depot" aria-label={`${label} name`} className={inputClass()} />
      <input type="number" step="0.0000001" value={value.latitude ?? ''} onChange={(e) => set('latitude', e.target.value)} placeholder="Latitude" aria-label={`${label} latitude`} className={inputClass()} id={`${prefix}-lat`} />
      <input type="number" step="0.0000001" value={value.longitude ?? ''} onChange={(e) => set('longitude', e.target.value)} placeholder="Longitude" aria-label={`${label} longitude`} className={inputClass()} id={`${prefix}-lng`} />
    </fieldset>
  )
}

const pointPayload = (prefix, p) => ({
  [`${prefix}_label`]: p.label || null,
  [`${prefix}_latitude`]: p.latitude === '' || p.latitude == null ? null : Number(p.latitude),
  [`${prefix}_longitude`]: p.longitude === '' || p.longitude == null ? null : Number(p.longitude),
})

/** Scheduled pickups on the date that are on no route; tick the ones to add. */
function UnroutedPicker({ date, slotId, selected, onToggle, onToggleAll, refreshKey }) {
  const [area, setArea] = useState('')
  const [term, setTerm] = useState('')
  const [list, setList] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    const t = setTimeout(() => setTerm(area.trim()), 300)
    return () => clearTimeout(t)
  }, [area])
  useEffect(() => {
    if (isDemoMode || !date) return
    let live = true
    setList(null)
    adminUnroutedPickups({ date, pickup_time_slot_id: slotId || undefined, area: term })
      .then((d) => live && (setList(d), setError('')))
      .catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [date, slotId, term, refreshKey])

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-end gap-2">
        <label className="flex-1 text-xs font-semibold text-ink/70">
          Filter by area
          <input value={area} onChange={(e) => setArea(e.target.value)} placeholder="District, upazila or area, e.g. Dhanmondi" className={`${inputClass()} mt-1`} />
        </label>
        {list?.length > 0 && (
          <button type="button" onClick={() => onToggleAll(list.map((p) => p.id))} className="btn-outline px-3 py-2 text-xs">
            {list.every((p) => selected.includes(p.id)) ? 'Clear all' : 'Select all'}
          </button>
        )}
      </div>
      {error ? (
        <FormError message={error} />
      ) : !list ? (
        <div className="h-32 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
      ) : list.length === 0 ? (
        <p className="rounded-xl bg-ink/[0.03] p-4 text-sm text-ink/60">No scheduled pickups without a route {term ? `in “${term}” ` : ''}on {formatDate(date)}.</p>
      ) : (
        <ul className="max-h-[360px] space-y-1.5 overflow-y-auto pr-1">
          {list.map((p) => (
            <li key={p.id}>
              <label className={`flex cursor-pointer items-start gap-3 rounded-xl p-2.5 text-sm ring-1 ${selected.includes(p.id) ? 'bg-sage-100 ring-forest/40' : 'bg-white ring-ink/10'}`}>
                <input type="checkbox" checked={selected.includes(p.id)} onChange={() => onToggle(p.id)} className="mt-1 accent-[#1F4A2E]" />
                <span className="min-w-0 flex-1">
                  <span className="font-semibold">{p.request_code}</span>
                  <span className="text-ink/60">
                    {' '}
                    · {p.time_slot?.name} {p.time_slot?.window} · {p.status_label}
                  </span>
                  <span className="block truncate text-xs text-ink/60">{p.address?.formatted_address}</span>
                  <span className="block text-xs text-ink/55">
                    {p.category?.name}
                    {p.estimated_quantity != null && ` · about ${p.estimated_quantity} ${p.quantity_unit}`}
                    {p.address?.latitude == null && <span className="font-semibold text-[#8A4B0F]"> · location missing (goes last)</span>}
                  </span>
                </span>
              </label>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

// ------------------------------------------------------------------ new route

/**
 * STEP 16: bin collection tasks ready to plan (approved, or failed and to be planned again),
 * added to this route as "bin" stops. Updates live when tasks change.
 */
function BinTaskPicker({ route, onAdded }) {
  const toast = useToast()
  const [tasks, setTasks] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(null)
  const load = useCallback(() => {
    adminBinTasks({ status: 'active', per_page: 100 })
      .then((r) => (setTasks(r.data.filter((t) => t.can.plan && !t.route)), setError('')))
      .catch((e) => setError(e.message))
  }, [])
  useEffect(() => {
    load()
  }, [load])
  useBinLive((e) => {
    if (e.parts?.includes('task')) load()
  })
  const add = async (task) => {
    setBusy(task.id)
    try {
      await adminBinTaskToRoute(task.id, route.id)
      toast(`${task.bin?.bin_code} added as a bin stop`)
      load()
      onAdded()
    } catch (err) {
      toast(allErrors(err).join(' '))
    } finally {
      setBusy(null)
    }
  }
  return (
    <Card title="Add bin stops" aside={<Link to="/admin/bin-collection-tasks" className="text-xs font-semibold text-forest underline">All bin tasks</Link>}>
      {error ? (
        <FormError message={error} />
      ) : !tasks ? (
        <div className="h-20 animate-pulse rounded-xl bg-ink/[0.04]" aria-busy="true" />
      ) : tasks.length === 0 ? (
        <p className="text-sm text-ink/60">No bin tasks waiting to be planned.</p>
      ) : (
        <ul className="space-y-2">
          {tasks.map((t) => (
            <li key={t.id} className="flex items-center justify-between gap-2 rounded-xl bg-white/80 p-2 ring-1 ring-ink/10">
              <div className="min-w-0 text-xs">
                <p className="flex flex-wrap items-center gap-1 font-semibold text-forest">
                  <span className="rounded-md bg-[#DCEBF0] px-1.5 py-0.5 text-[10px] font-bold uppercase text-[#1E5B6E]">🗑 Bin</span>
                  {t.bin?.bin_code}
                  {t.priority === 'urgent' && <span className="text-red-800">⚠ Urgent</span>}
                  {t.priority === 'high' && <span className="text-[#8A4B0F]">! High</span>}
                </p>
                <p className="truncate text-ink/60">
                  {t.bin?.location_text} · about {Math.round(t.estimated_load_kg ?? 0)} kg (estimate)
                </p>
              </div>
              <button type="button" disabled={busy === t.id} onClick={() => add(t)} className="btn-outline shrink-0 px-3 py-1.5 text-xs disabled:opacity-50">
                {busy === t.id ? 'Adding…' : 'Add'}
              </button>
            </li>
          ))}
        </ul>
      )}
      {route.status === 'assigned' && <p className="mt-2 text-xs text-ink/55">On an assigned route the bin is checked against {route.collector?.name}&apos;s limits and the vehicle load (pickups and bins together).</p>}
    </Card>
  )
}

function NewRoute() {
  const navigate = useNavigate()
  const toast = useToast()
  const [form, setForm] = useState({ name: '', service_date: dhakaToday(), pickup_time_slot_id: '', collector_id: '', vehicle_id: '', planned_start: '' })
  const [start, setStart] = useState({})
  const [end, setEnd] = useState({})
  const [selected, setSelected] = useState([])
  const [errors, setErrors] = useState([])
  const [busy, setBusy] = useState(false)
  const options = useOptions(form.service_date, form.pickup_time_slot_id)
  const set = (k, v) => setForm((f) => ({ ...f, [k]: v }))

  useEffect(() => setSelected([]), [form.service_date, form.pickup_time_slot_id])

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErrors([])
    try {
      const route = await adminCreateRoute({
        name: form.name || null,
        service_date: form.service_date,
        pickup_time_slot_id: form.pickup_time_slot_id ? Number(form.pickup_time_slot_id) : null,
        collector_id: form.collector_id ? Number(form.collector_id) : null,
        vehicle_id: form.vehicle_id ? Number(form.vehicle_id) : null,
        planned_start_at: form.planned_start ? `${form.service_date}T${form.planned_start}:00+06:00` : null,
        ...pointPayload('start', start),
        ...pointPayload('end', end),
        collection_request_ids: selected,
      })
      toast('Draft route created')
      navigate(`/admin/collection-routes/${route.id}`)
    } catch (err) {
      setErrors(allErrors(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
      <Card title="Route details">
        <label className="block text-xs font-semibold text-ink/70">
          Name
          <input value={form.name} onChange={(e) => set('name', e.target.value)} maxLength={120} placeholder="e.g. Dhanmondi morning round" className={`${inputClass()} mt-1`} />
        </label>
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
          <label className="text-xs font-semibold text-ink/70">
            Date *
            <input type="date" required value={form.service_date} onChange={(e) => set('service_date', e.target.value)} className={`${inputClass()} mt-1`} />
          </label>
          <label className="text-xs font-semibold text-ink/70">
            Slot
            <select value={form.pickup_time_slot_id} onChange={(e) => set('pickup_time_slot_id', e.target.value)} className={`${inputClass()} mt-1`}>
              <option value="">Whole day</option>
              {options?.slots?.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name} {s.window}
                </option>
              ))}
            </select>
          </label>
          <label className="text-xs font-semibold text-ink/70">
            Start time
            <input type="time" value={form.planned_start} onChange={(e) => set('planned_start', e.target.value)} className={`${inputClass()} mt-1`} />
          </label>
        </div>
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
          <label className="text-xs font-semibold text-ink/70">
            Collector (can be chosen later)
            <select value={form.collector_id} onChange={(e) => set('collector_id', e.target.value)} className={`${inputClass()} mt-1`}>
              <option value="">Not yet</option>
              {options?.collectors?.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name} · {c.day_load} that day
                </option>
              ))}
            </select>
          </label>
          <label className="text-xs font-semibold text-ink/70">
            Vehicle
            <select value={form.vehicle_id} onChange={(e) => set('vehicle_id', e.target.value)} className={`${inputClass()} mt-1`}>
              <option value="">Not yet</option>
              {options?.vehicles?.map((v) => (
                <option key={v.id} value={v.id} disabled={!v.available}>
                  {v.vehicle_code} · {v.vehicle_type} · {v.capacity} kg{!v.available ? ` (${v.unavailable_reason})` : ''}
                </option>
              ))}
            </select>
          </label>
        </div>
        <PointFields prefix="start" label="Start point" value={start} onChange={setStart} />
        <PointFields prefix="end" label="End point (optional)" value={end} onChange={setEnd} />
        <p className="text-xs text-ink/55">Without a start time the route starts when its slot opens (or at opening time for a whole-day route). Times and distances are estimates.</p>
      </Card>
      <Card title="Pickups" aside={<span className="text-xs text-ink/60">{selected.length} selected</span>}>
        <UnroutedPicker
          date={form.service_date}
          slotId={form.pickup_time_slot_id}
          selected={selected}
          onToggle={(id) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]))}
          onToggleAll={(ids) => setSelected((s) => (ids.every((id) => s.includes(id)) ? s.filter((x) => !ids.includes(x)) : [...new Set([...s, ...ids])]))}
        />
        <ErrorList errors={errors} />
        <div className="flex justify-end gap-2">
          <Link to="/admin/collection-routes" className="btn-outline px-4 py-2 text-xs">
            Back
          </Link>
          <button type="submit" disabled={busy || !form.service_date} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
            {busy ? 'Creating…' : 'Create draft route'}
          </button>
        </div>
      </Card>
    </form>
  )
}

// ------------------------------------------------------------- existing route

function RouteDetail({ id }) {
  const toast = useToast()
  const [route, setRoute] = useState(null)
  const [error, setError] = useState(null)
  const [live, setLive] = useState(null)
  const [preview, setPreview] = useState(null)
  const [adding, setAdding] = useState(false)
  const [selected, setSelected] = useState([])
  const [assign, setAssign] = useState({ collector_id: '', vehicle_id: '' })
  const [errors, setErrors] = useState([])
  const [busy, setBusy] = useState('')
  const [cancelOpen, setCancelOpen] = useState(false)
  const [reason, setReason] = useState('')
  const [refreshKey, setRefreshKey] = useState(0)
  const routeRef = useRef(null)
  routeRef.current = route

  const load = useCallback(
    () =>
      adminRoute(id)
        .then((r) => {
          setRoute(r)
          setLive({ live_position: r.live_position, location_sharing: r.location_sharing })
          setError(null)
          setAssign((a) => ({ collector_id: a.collector_id || r.collector?.id || '', vehicle_id: a.vehicle_id || r.vehicle?.id || '' }))
        })
        .catch(setError),
    [id],
  )
  useEffect(() => {
    if (!isDemoMode) load()
  }, [load])

  // Live: every change to this route arrives over the WebSocket (position, stops, status). The
  // full route is fetched again only when a stop or the route changed, not for each position.
  const { live: socketLive } = useRouteLive('route.changed', (e) => {
    if (String(e.route_id) !== String(id)) return
    setLive({ live_position: e.live_position, location_sharing: e.location_sharing })
    if (e.parts.some((p) => p !== 'position')) load()
  })
  useTick(30000) // "Location not updated recently" turns on by the clock, without a request

  // Fallback only while the WebSocket is down: ask every 25 s (paused while the tab is hidden).
  usePolling(
    () =>
      adminRouteLive(id)
        .then((l) => {
          setLive(l)
          // A stop or the route changed status: fetch the full route again.
          const r = routeRef.current
          const changed = l.stops.some((s) => r?.stops?.find((x) => x.id === s.id)?.status !== s.status)
          if (r && (l.status !== r.status || changed)) load()
        })
        .catch(() => {}),
    LIVE_POLL_MS,
    route?.status === 'in_progress' && !socketLive,
  )

  const options = useOptions(route?.service_date, route?.time_slot?.id)

  const run = async (label, work, message) => {
    setBusy(label)
    setErrors([])
    try {
      const r = await work()
      if (r?.id) setRoute(r)
      else await load()
      if (message) toast(message)
      return true
    } catch (err) {
      setErrors(allErrors(err))
      return false
    } finally {
      setBusy('')
    }
  }

  const stops = route?.stops ?? []
  const inProgress = route?.status === 'in_progress'
  const nextId = stops.find((s) => s.status === 'pending' || s.status === 'arrived')?.id
  const previewById = useMemo(() => Object.fromEntries((preview?.stops ?? []).map((s) => [s.id, s])), [preview])

  if (error) return <FormError message={error.status === 404 ? 'This route does not exist.' : error.message} />
  if (!route) return <div className={`${panel} h-[480px] animate-pulse`} aria-busy="true" />

  // Stale is worked out from the clock, so it is right even when no new position arrives.
  const position = live?.live_position ? { ...live.live_position, stale: isStale(live.live_position) } : null
  return (
    <div className="space-y-4">
      <header className={`${panel} space-y-3 p-4 sm:p-5`}>
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <p className="text-xs font-semibold text-ink/50">
              {route.route_code}
              {route.template && ` · from template “${route.template.name}”`}
            </p>
            <h1 className="font-serif text-3xl text-forest">{route.name}</h1>
            <p className="text-sm text-ink/65">
              {formatDate(route.service_date)} · {route.time_slot ? `${route.time_slot.name} ${route.time_slot.window}` : 'whole day'} ·{' '}
              {route.collector?.name ?? 'no collector'} · {route.vehicle?.vehicle_code ?? 'no vehicle'}
            </p>
          </div>
          <RouteBadge status={route.status} label={route.status_label} />
        </div>
        <p className="text-sm text-ink/75">
          Planned: ≈ {fmtKm(route.planned_distance_km)} · {fmtMinutes(route.planned_minutes)} · {stops.length} stops
          <span className="block text-xs text-ink/50">{route.estimate_note}</span>
        </p>
        {route.status !== 'draft' && <ProgressBar progress={route.progress} />}
        {route.cancellation_reason && <p className="text-sm text-red-800">Cancelled: {route.cancellation_reason}</p>}
      </header>

      <ErrorList errors={errors} />

      {/* Two columns of equal height: the last box on the left stretches to line up with the right. */}
      <div className="grid grid-cols-1 items-stretch gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
        <div className="flex flex-col gap-4 [&>*:last-child]:flex-1">
          <Card
            title="Stops"
            aside={
              route.can.reorder && stops.length > 1 && (
                <button type="button" disabled={!!busy} onClick={() => run('optimize', async () => (setPreview(await adminOptimizeRoute(id)), null))} className="btn-outline px-3 py-1.5 text-xs disabled:opacity-50">
                  {busy === 'optimize' ? 'Working…' : 'Suggest a shorter order'}
                </button>
              )
            }
          >
            {inProgress && <p className="text-xs text-ink/55">The route has started: only pending stops can be moved.</p>}
            {stops.length === 0 ? (
              <p className="rounded-xl bg-ink/[0.03] p-4 text-sm text-ink/60">No stops yet. Add pickups below.</p>
            ) : (
              <StopList
                stops={stops}
                editable={route.can.reorder && !busy}
                isLocked={(s) => inProgress && s.status !== 'pending'}
                onChange={(ids) => (setPreview(null), run('reorder', () => adminReorderRoute(id, ids), 'Order saved'))}
                onRemove={route.can.edit ? (sid) => run('remove', () => adminUpdateRoute(id, { remove_stop_ids: [sid] }), 'Stop removed') : undefined}
                render={(s) => <StopSummary stop={s} staff />}
              />
            )}
          </Card>

          {preview && (
            <Card title="Suggested order" aside={<span className="text-xs font-semibold text-[#8A4B0F]">Estimate</span>}>
              {preview.improved ? (
                <>
                  <p className="text-sm">
                    <span className="text-ink/60">Now:</span> {fmtKm(preview.before.distance_km)} · {fmtMinutes(preview.before.minutes)}
                    <span className="mx-2">→</span>
                    <span className="font-semibold text-forest">
                      {fmtKm(preview.after.distance_km)} · {fmtMinutes(preview.after.minutes)}
                    </span>
                  </p>
                  <ol className="space-y-1 text-sm">
                    {preview.stop_ids.map((sid, i) => {
                      const p = previewById[sid]
                      return (
                        <li key={sid} className="rounded-lg bg-white/70 px-3 py-1.5 ring-1 ring-ink/[0.06]">
                          {i + 1}. {p?.request_code} {p?.planned_arrival_at && <span className="text-ink/60">· ≈ {fmtTime(p.planned_arrival_at)}</span>}
                          {p?.location_missing && <span className="text-[#8A4B0F]"> · location missing</span>}
                          {p?.warnings?.filter((w) => !w.startsWith('Location missing')).map((w) => (
                            <span key={w} className="block text-xs text-[#8A4B0F]">
                              ⚠ {w}
                            </span>
                          ))}
                        </li>
                      )
                    })}
                  </ol>
                  <div className="flex gap-2">
                    <button type="button" onClick={() => setPreview(null)} className="btn-outline px-4 py-2 text-xs">
                      Keep my order
                    </button>
                    <button type="button" disabled={!!busy} onClick={() => run('accept', () => adminReorderRoute(id, preview.stop_ids), 'Suggested order saved').then((ok) => ok && setPreview(null))} className="btn-primary px-4 py-2 text-xs disabled:opacity-50">
                      Use this order
                    </button>
                  </div>
                </>
              ) : (
                <p className="text-sm text-ink/70">
                  The current order is already the shortest found ({fmtKm(preview.before.distance_km)}). Nothing to change.{' '}
                  <button type="button" onClick={() => setPreview(null)} className="font-semibold text-forest underline">
                    Close
                  </button>
                </p>
              )}
              <p className="text-xs text-ink/50">{preview.note}</p>
            </Card>
          )}

          {route.can.edit && (
            <Card
              title="Add pickups"
              aside={
                <button type="button" onClick={() => setAdding((x) => !x)} className="btn-outline px-3 py-1.5 text-xs">
                  {adding ? 'Close' : 'Choose pickups'}
                </button>
              }
            >
              {adding ? (
                <>
                  <UnroutedPicker
                    date={route.service_date}
                    slotId={route.time_slot?.id}
                    selected={selected}
                    refreshKey={refreshKey}
                    onToggle={(pid) => setSelected((s) => (s.includes(pid) ? s.filter((x) => x !== pid) : [...s, pid]))}
                    onToggleAll={(ids) => setSelected((s) => (ids.every((x) => s.includes(x)) ? s.filter((x) => !ids.includes(x)) : [...new Set([...s, ...ids])]))}
                  />
                  <button
                    type="button"
                    disabled={!selected.length || !!busy}
                    onClick={() =>
                      run('add', () => adminUpdateRoute(id, { add_request_ids: selected }), route.status === 'assigned' ? 'Pickups added and assigned' : 'Pickups added').then((ok) => {
                        if (ok) {
                          setSelected([])
                          setRefreshKey((k) => k + 1)
                        }
                      })
                    }
                    className="btn-primary px-4 py-2 text-xs disabled:opacity-50"
                  >
                    Add {selected.length || ''} to the route
                  </button>
                  {route.status === 'assigned' && <p className="text-xs text-ink/55">Added pickups are assigned to {route.collector?.name} at once, with the same checks.</p>}
                </>
              ) : (
                <p className="text-sm text-ink/60">Scheduled pickups on {formatDate(route.service_date)} that are on no route.</p>
              )}
            </Card>
          )}

          {route.can.edit && <BinTaskPicker route={route} onAdded={load} />}
        </div>

        <div className="flex flex-col gap-4">
          <section className={`${panel} overflow-hidden`} aria-label="Route map">
            <div className="h-[340px] sm:h-[420px]">
              <RouteMap stops={stops} start={route.start_point} end={route.end_point} live={position} nextId={nextId} />
            </div>
            <div className="space-y-1 p-3 text-xs text-ink/65">
              <p>Dashed lines join the stops in order; they are not the road.</p>
              {inProgress &&
                (position ? (
                  <p className={position.stale ? 'font-semibold text-[#8A4B0F]' : 'text-forest'}>
                    {position.stale ? 'Location not updated recently' : 'Live location'} · last update {fmtTime(position.recorded_at)}
                    {position.accuracy != null && ` · ±${Math.round(position.accuracy)} m`}
                  </p>
                ) : (
                  <p>The collector is not sharing their location. Times come from the plan.</p>
                ))}
            </div>
          </section>

          {route.can.assign && (
            <Card title={route.status === 'draft' ? 'Assign the route' : 'Reassign the route'}>
              <p className="text-xs text-ink/60">Every pickup is checked like a single assignment (collector limits, vehicle type, capacity, papers, availability). If one fails, nothing changes.</p>
              <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                <select value={assign.collector_id} onChange={(e) => setAssign((a) => ({ ...a, collector_id: e.target.value }))} aria-label="Collector" className={inputClass()}>
                  <option value="">Collector…</option>
                  {options?.collectors?.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name} · {c.day_load} that day
                    </option>
                  ))}
                </select>
                <select value={assign.vehicle_id} onChange={(e) => setAssign((a) => ({ ...a, vehicle_id: e.target.value }))} aria-label="Vehicle" className={inputClass()}>
                  <option value="">Vehicle…</option>
                  {options?.vehicles?.map((v) => (
                    <option key={v.id} value={v.id} disabled={!v.available}>
                      {v.vehicle_code} · {v.vehicle_type} · {v.capacity} kg{!v.available ? ` (${v.unavailable_reason})` : ''}
                    </option>
                  ))}
                </select>
              </div>
              <button
                type="button"
                disabled={!!busy || !assign.collector_id || !assign.vehicle_id || !stops.length}
                onClick={() => run('assign', () => adminAssignRoute(id, { collector_id: Number(assign.collector_id), vehicle_id: Number(assign.vehicle_id) }), 'Route assigned')}
                className="btn-primary px-5 py-2 text-xs disabled:opacity-50"
              >
                {busy === 'assign' ? 'Checking every pickup…' : route.status === 'draft' ? 'Assign route' : 'Reassign route'}
              </button>
            </Card>
          )}

          {route.can.cancel && (
            <section className={`${panel} flex flex-wrap items-center justify-between gap-3 p-4`} aria-label="Cancel the route">
              <p className="text-xs text-ink/65">Pickups stay as they are and can go on another route.</p>
              <button type="button" onClick={() => setCancelOpen(true)} className="rounded-full bg-red-700 px-5 py-2 text-xs font-semibold text-white shadow-sm hover:bg-red-800 focus:outline-none focus-visible:ring-4 focus-visible:ring-red-200">
                Cancel route
              </button>
            </section>
          )}
        </div>
      </div>

      <ConfirmDialog
        open={cancelOpen}
        title="Cancel this route?"
        confirmLabel="Cancel route"
        cancelLabel="Keep route"
        danger
        busy={busy === 'cancel'}
        onCancel={() => setCancelOpen(false)}
        onConfirm={() => run('cancel', () => adminCancelRoute(id, reason), 'Route cancelled').then((ok) => ok && setCancelOpen(false))}
      >
        <p className="text-sm text-ink/70">The pickups stay as they are: assigned pickups keep their collector and can go on another route.</p>
        <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="Reason (required)" aria-label="Reason" className={`${inputClass()} mt-3`} />
      </ConfirmDialog>
    </div>
  )
}

/** /admin/collection-routes/new and /admin/collection-routes/:id (STEP 13). */
export default function AdminRouteBuilder() {
  const { id } = useParams()
  const { user } = useAuth()
  const canManage = hasPermission(user, 'routes.manage')

  return (
    <DashboardShell active="Collection Routes">
      <Link to="/admin/collection-routes" className="mb-3 inline-block text-xs font-semibold text-forest underline">
        ← All routes
      </Link>
      {!canManage ? (
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>You need the route management permission for this page.</p>
      ) : isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Routes need the EcoCycle API.</p>
      ) : id === 'new' || !id ? (
        <>
          <h1 className="mb-4 font-serif text-4xl text-forest">New route</h1>
          <NewRoute />
        </>
      ) : (
        <RouteDetail key={id} id={id} />
      )}
    </DashboardShell>
  )
}
