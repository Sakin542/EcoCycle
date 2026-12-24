import { useCallback, useEffect, useRef, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { collectorRoute, collectorStopAction, finishCollectorRoute, isDemoMode, sendRoutePosition, startCollectorRoute, stopRouteSharing } from '../api'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { formatDate } from '../components/reports/reportKit'
import { ProgressBar, RouteBadge, RouteMap, StopSummary, allErrors, fmtKm, fmtMinutes, fmtTime, useRouteLive } from '../components/routes/routeKit'
import ConfirmDialog from '../components/ui/ConfirmDialog'
import { useToast } from '../components/ui/Toast'

const SEND_EVERY_MS = 20000
const MIN_MOVE_M = 10
// Standing still (e.g. loading at a stop): re-send the same position this often, so staff and the
// resident do not see "Location not updated recently" (shown after 3 minutes) while sharing works.
const HEARTBEAT_MS = 120000

const metres = (a, b) => {
  const r = (d) => (d * Math.PI) / 180
  const dLat = r(b.latitude - a.latitude)
  const dLng = r(b.longitude - a.longitude)
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(r(a.latitude)) * Math.cos(r(b.latitude)) * Math.sin(dLng / 2) ** 2
  return 2 * 6371000 * Math.asin(Math.sqrt(h))
}

/**
 * Live location from this phone's browser while the route is in progress (navigator.geolocation).
 * At most one position every 20 s, and only when it moved (or every 2 minutes when standing
 * still, so the position does not look stale). Browsers pause location when the
 * page is in the background or the screen is off, so the page must stay open.
 * state: off | on | denied | unsupported | insecure | error
 */
function useLocationSharing(routeId) {
  const [state, setState] = useState('off')
  const [lastSent, setLastSent] = useState(null)
  const watch = useRef(null)
  const timer = useRef(null)
  const latest = useRef(null)
  const sent = useRef(null)

  const clear = () => {
    if (watch.current != null) navigator.geolocation?.clearWatch(watch.current)
    clearInterval(timer.current)
    watch.current = null
    timer.current = null
  }

  const send = useCallback(async () => {
    const p = latest.current
    if (!p) return
    if (sent.current && Date.now() - sent.current.at < SEND_EVERY_MS - 500) return
    if (sent.current && metres(sent.current, p) < MIN_MOVE_M && Date.now() - sent.current.at < HEARTBEAT_MS) return // not moved: nothing to send yet
    try {
      const r = await sendRoutePosition(routeId, { ...p, consent: true })
      if (r?.stored) {
        sent.current = { ...p, at: Date.now() }
        setLastSent(new Date())
      }
    } catch (err) {
      if (err.status === 409) {
        clear()
        setState('off')
      } else if (err.status !== 422) setState('error')
    }
  }, [routeId])

  const start = useCallback(() => {
    if (!navigator.geolocation) return setState('unsupported')
    if (!window.isSecureContext) return setState('insecure')
    clear()
    const options = { enableHighAccuracy: true, maximumAge: 10000, timeout: 30000 }
    const onPosition = (pos) => {
      latest.current = {
        latitude: Number(pos.coords.latitude.toFixed(7)),
        longitude: Number(pos.coords.longitude.toFixed(7)),
        accuracy: Math.round(pos.coords.accuracy),
        recorded_at: new Date(pos.timestamp || Date.now()).toISOString(),
      }
      setState('on')
      send()
    }
    watch.current = navigator.geolocation.watchPosition(
      onPosition,
      (err) => {
        clear()
        setState(err.code === 1 ? 'denied' : 'error')
      },
      options,
    )
    // A still phone may stop reporting: ask for a fresh fix when the last one is over a minute old.
    timer.current = setInterval(() => {
      const age = latest.current ? Date.now() - Date.parse(latest.current.recorded_at) : Infinity
      if (age > 60000) navigator.geolocation.getCurrentPosition(onPosition, () => {}, options)
      else send()
    }, SEND_EVERY_MS)
    setState('on')
  }, [send])

  const stop = useCallback(async () => {
    clear()
    latest.current = null
    sent.current = null
    setState('off')
    try {
      await stopRouteSharing(routeId)
    } catch {
      /* the server also deletes it when the route ends */
    }
  }, [routeId])

  useEffect(() => clear, [])
  return { state, lastSent, start, stop, pause: () => (clear(), setState('off')) }
}

function CollectForm({ partial, busy, onSubmit, onCancel }) {
  const [weight, setWeight] = useState('')
  const [reason, setReason] = useState('')
  const [notes, setNotes] = useState('')
  const [photo, setPhoto] = useState(null)
  return (
    <form
      onSubmit={(e) => {
        e.preventDefault()
        onSubmit({ actual_weight: weight, failure_reason: partial ? reason : undefined, notes }, photo)
      }}
      className="space-y-2 rounded-xl bg-white/80 p-3 ring-1 ring-ink/10"
      aria-label={partial ? 'Partly collected' : 'Collected'}
    >
      <label className="block text-xs font-semibold text-ink/70">
        Weight collected (kg) *
        <input type="number" inputMode="decimal" min="0.1" step="0.1" required value={weight} onChange={(e) => setWeight(e.target.value)} className={`${inputClass()} mt-1`} />
      </label>
      <label className="block text-xs font-semibold text-ink/70">
        Photo of the collected waste *
        <input type="file" required accept="image/jpeg,image/png,image/webp" capture="environment" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} className="mt-1 block w-full text-sm" />
      </label>
      {partial && <input required value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="What was left behind, and why? *" aria-label="What was left behind" className={inputClass()} />}
      <input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={1000} placeholder="Notes (optional)" aria-label="Notes" className={inputClass()} />
      <p className="text-[11px] text-ink/55">Staff check the photo, as for any pickup.</p>
      <div className="flex gap-2">
        <button type="button" onClick={onCancel} className="btn-outline px-4 py-2 text-xs">
          Back
        </button>
        <button type="submit" disabled={busy || !weight || !photo || (partial && !reason.trim())} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
          {busy ? 'Sending…' : 'Confirm'}
        </button>
      </div>
    </form>
  )
}

/** A stop card: a pickup, or (STEP 16) a smart bin to empty. */
function StopCard(props) {
  return props.stop.stop_type === 'bin' ? <BinStopCard {...props} /> : <PickupStopCard {...props} />
}

/**
 * STEP 16: a bin stop. Arrived starts the task; "Emptied" needs a photo (the weight is
 * optional) and saves the bin as emptied; "Not emptied" needs a reason (staff plan it again).
 */
function BinStopCard({ route, stop, next, onDone }) {
  const toast = useToast()
  const [mode, setMode] = useState(null) // emptied | skip
  const [reason, setReason] = useState('')
  const [weight, setWeight] = useState('')
  const [photo, setPhoto] = useState(null)
  const [errors, setErrors] = useState([])
  const [busy, setBusy] = useState(false)
  const b = stop.bin
  const t = stop.task
  const open = stop.status === 'pending' || stop.status === 'arrived'

  const act = async (action, fields = {}, file = null, message = 'Stop updated') => {
    setBusy(true)
    setErrors([])
    try {
      onDone(await collectorStopAction(route.id, stop.id, action, fields, file))
      toast(message)
      setMode(null)
    } catch (err) {
      setErrors(allErrors(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <article className={`${panel} space-y-3 border-l-4 border-[#1E5B6E] p-4 ${next ? 'ring-2 ring-[#E9A23B]/60' : ''}`} aria-label={`Bin stop ${stop.position}`}>
      <div className="flex items-start justify-between gap-2">
        <p className="flex flex-wrap items-center gap-2 text-xs font-semibold text-ink/50">
          <span className="rounded-md bg-[#DCEBF0] px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide text-[#1E5B6E]">🗑 Bin stop</span>
          {next ? 'Next · ' : ''}Stop {stop.position} · {b?.bin_code}
        </p>
        <RouteBadge status={stop.status} label={stop.status_label} />
      </div>
      <p className="text-lg font-semibold leading-snug text-forest">{b?.name || b?.bin_code}</p>
      <p className="text-sm text-ink/70">{b?.location_text}</p>
      <p className="text-sm text-ink/75">
        {[b?.category, b?.fill_percentage != null && `last real level ${b.fill_percentage}%`, t?.estimated_load_kg != null && `about ${Math.round(t.estimated_load_kg)} kg (estimate)`].filter(Boolean).join(' · ')}
      </p>
      {t?.priority === 'urgent' && <p className="rounded-xl bg-red-50 p-2 text-sm font-semibold text-red-800">⚠ Urgent: the bin is overflowing.</p>}
      {stop.planned_arrival_at && <p className="text-xs text-ink/55">Planned ≈ {fmtTime(stop.planned_arrival_at)} (estimate)</p>}
      {stop.skip_reason && <p className="text-sm text-red-800">Not emptied: {stop.skip_reason}</p>}

      {open && route.status === 'in_progress' && (
        <div className="space-y-2 border-t border-ink/10 pt-3">
          {!mode && (
            <div className="grid grid-cols-2 gap-2">
              {stop.navigate_url && (
                <a href={stop.navigate_url} target="_blank" rel="noopener noreferrer" className="btn-primary col-span-2 justify-center py-3 text-sm">
                  Navigate
                </a>
              )}
              {stop.status === 'pending' && (
                <button type="button" disabled={busy} onClick={() => act('arrived', {}, null, 'Arrived at the bin')} className="btn-outline col-span-2 justify-center py-2.5 text-xs">
                  Arrived
                </button>
              )}
              <button type="button" disabled={busy} onClick={() => setMode('emptied')} className="btn-primary justify-center py-2.5 text-xs">
                Emptied
              </button>
              <button type="button" disabled={busy} onClick={() => setMode('skip')} className="rounded-full py-2.5 text-xs font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50">
                Not emptied
              </button>
            </div>
          )}
          {mode === 'emptied' && (
            <div className="space-y-2 rounded-xl bg-white/80 p-3 ring-1 ring-ink/10">
              <label className="block text-xs font-semibold text-ink/70">
                Photo of the emptied bin *
                <input type="file" accept="image/jpeg,image/png,image/webp" capture="environment" onChange={(e) => setPhoto(e.target.files?.[0] ?? null)} className="mt-1 block w-full text-sm" />
              </label>
              <input type="number" inputMode="decimal" min={0} step="0.1" value={weight} onChange={(e) => setWeight(e.target.value)} placeholder="Weight in kg (optional)" aria-label="Weight in kg" className={inputClass()} />
              <div className="flex gap-2">
                <button type="button" onClick={() => setMode(null)} className="btn-outline px-4 py-2 text-xs">
                  Back
                </button>
                <button type="button" disabled={busy || !photo} onClick={() => act('collected', weight ? { actual_weight: weight } : {}, photo, 'Bin emptied. Thank you.')} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
                  {busy ? 'Saving…' : 'Save as emptied'}
                </button>
              </div>
            </div>
          )}
          {mode === 'skip' && (
            <div className="space-y-2 rounded-xl bg-white/80 p-3 ring-1 ring-ink/10">
              <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="Why was it not emptied? (e.g. gate locked)" aria-label="Reason" className={inputClass()} />
              <div className="flex gap-2">
                <button type="button" onClick={() => setMode(null)} className="btn-outline px-4 py-2 text-xs">
                  Back
                </button>
                <button type="button" disabled={busy || !reason.trim()} onClick={() => act('skip', { reason }, null, 'Saved. Staff will plan it again.')} className="rounded-full bg-red-700 px-5 py-2 text-xs font-semibold text-white disabled:opacity-50">
                  Not emptied
                </button>
              </div>
            </div>
          )}
          {errors.length > 0 && <FormError message={errors.join(' ')} />}
        </div>
      )}
    </article>
  )
}

/** The next stop, big: address, instructions, waste, Navigate and the stop buttons. */
function PickupStopCard({ route, stop, next, onDone }) {
  const toast = useToast()
  const [mode, setMode] = useState(null) // collected | partial | skip
  const [reason, setReason] = useState('')
  const [errors, setErrors] = useState([])
  const [busy, setBusy] = useState(false)
  const p = stop.pickup
  const open = stop.status === 'pending' || stop.status === 'arrived'
  const run = stop.run

  const act = async (action, fields = {}, photo = null, message = 'Stop updated') => {
    setBusy(true)
    setErrors([])
    try {
      const pos = action === 'arrived' || action === 'collected' || action === 'partial' ? await currentPosition() : null
      onDone(await collectorStopAction(route.id, stop.id, action, { ...fields, ...(pos || {}) }, photo))
      toast(message)
      setMode(null)
    } catch (err) {
      setErrors(allErrors(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <article className={`${panel} space-y-3 p-4 ${next ? 'ring-2 ring-[#E9A23B]/60' : ''}`} aria-label={`Stop ${stop.position}`}>
      <div className="flex items-start justify-between gap-2">
        <p className="text-xs font-semibold text-ink/50">
          {next ? 'Next stop · ' : ''}Stop {stop.position} · {p?.request_code}
        </p>
        <RouteBadge status={stop.status} label={stop.status_label} />
      </div>
      <p className="text-lg font-semibold leading-snug text-forest">{p?.address?.formatted_address}</p>
      <p className="text-sm text-ink/75">
        {[p?.category?.name, p?.item?.name].filter(Boolean).join(' · ')}
        {p?.estimated_quantity != null && ` · about ${p.estimated_quantity} ${p.quantity_unit}`}
        {p?.time_slot && ` · ${p.time_slot.name} ${p.time_slot.window}`}
      </p>
      {stop.planned_arrival_at && <p className="text-xs text-ink/55">Planned ≈ {fmtTime(stop.planned_arrival_at)} (estimate)</p>}
      {p?.waste_description && <p className="text-sm text-ink/70">{p.waste_description}</p>}
      {p?.special_instructions && <p className="rounded-xl bg-[#FCEFD9] p-3 text-sm text-[#6E3B08]">Instructions: {p.special_instructions}</p>}
      {p?.resident && (
        <p className="text-sm text-ink/70">
          {p.resident.name}
          {p.resident.phone && (
            <>
              {' · '}
              <a href={`tel:${p.resident.phone}`} className="font-semibold text-forest underline">
                {p.resident.phone}
              </a>
            </>
          )}
        </p>
      )}
      {run?.proof_status === 'rejected' && <p className="text-sm text-red-800">Proof rejected{run.proof_note ? `: ${run.proof_note}` : ''}. Send a new one from My pickups.</p>}
      {stop.skip_reason && <p className="text-sm text-red-800">Skipped: {stop.skip_reason}</p>}

      {open && route.status === 'in_progress' && (
        <div className="space-y-2 border-t border-ink/10 pt-3">
          {!mode && (
            <div className="grid grid-cols-2 gap-2">
              {stop.navigate_url ? (
                <a href={stop.navigate_url} target="_blank" rel="noopener noreferrer" className="btn-primary col-span-2 justify-center py-3 text-sm">
                  Navigate
                </a>
              ) : (
                <p className="col-span-2 rounded-xl bg-[#FCEFD9] p-2 text-center text-xs font-semibold text-[#6E3B08]">Location missing: call the resident for directions.</p>
              )}
              {run?.status === 'assigned' && (
                <button type="button" disabled={busy} onClick={() => act('on_my_way', {}, null, 'On your way')} className="btn-outline justify-center py-2.5 text-xs">
                  On my way
                </button>
              )}
              {stop.status === 'pending' && (
                <button type="button" disabled={busy} onClick={() => act('arrived', {}, null, 'Arrived')} className="btn-outline justify-center py-2.5 text-xs">
                  Arrived
                </button>
              )}
              <button type="button" disabled={busy} onClick={() => setMode('collected')} className="btn-primary justify-center py-2.5 text-xs">
                Collected
              </button>
              <button type="button" disabled={busy} onClick={() => setMode('partial')} className="btn-outline justify-center py-2.5 text-xs">
                Partly collected
              </button>
              {run?.status !== 'collecting' && (
                <button type="button" disabled={busy} onClick={() => setMode('skip')} className="col-span-2 rounded-full py-2.5 text-xs font-semibold text-red-700 ring-1 ring-red-200 hover:bg-red-50">
                  Skip this stop
                </button>
              )}
            </div>
          )}
          {(mode === 'collected' || mode === 'partial') && (
            <CollectForm partial={mode === 'partial'} busy={busy} onCancel={() => setMode(null)} onSubmit={(fields, photo) => act(mode, fields, photo, 'Pickup recorded. Staff will check the proof.')} />
          )}
          {mode === 'skip' && (
            <div className="space-y-2 rounded-xl bg-white/80 p-3 ring-1 ring-ink/10">
              <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} placeholder="Why can't you collect? (the resident is told)" aria-label="Reason" className={inputClass()} />
              <div className="flex gap-2">
                <button type="button" onClick={() => setMode(null)} className="btn-outline px-4 py-2 text-xs">
                  Back
                </button>
                <button type="button" disabled={busy || !reason.trim()} onClick={() => act('skip', { reason }, null, 'Stop skipped')} className="rounded-full bg-red-700 px-5 py-2 text-xs font-semibold text-white disabled:opacity-50">
                  Skip stop
                </button>
              </div>
            </div>
          )}
          {errors.length > 0 && <FormError message={errors.join(' ')} />}
        </div>
      )}
    </article>
  )
}

const currentPosition = () =>
  new Promise((resolve) => {
    if (!navigator.geolocation) return resolve(null)
    navigator.geolocation.getCurrentPosition(
      (p) => resolve({ latitude: Number(p.coords.latitude.toFixed(7)), longitude: Number(p.coords.longitude.toFixed(7)) }),
      () => resolve(null),
      { enableHighAccuracy: true, timeout: 8000, maximumAge: 60000 },
    )
  })

function SharingBar({ sharing, onStart }) {
  const { state, lastSent, stop } = sharing
  if (state === 'on')
    return (
      <div className="sticky top-2 z-30 flex items-center justify-between gap-3 rounded-2xl bg-[#1E5B6E] px-4 py-3 text-sm text-white shadow-lg" role="status">
        <span className="flex items-center gap-2">
          <span className="h-2.5 w-2.5 animate-pulse rounded-full bg-[#7FE0A0]" aria-hidden="true" />
          Sharing your location{lastSent ? ` · sent ${lastSent.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })}` : ''}
        </span>
        <button type="button" onClick={stop} className="rounded-full bg-white px-4 py-1.5 text-xs font-bold text-[#1E5B6E]">
          Stop
        </button>
      </div>
    )
  const note = {
    denied: 'Location is blocked for this site. Allow it in the browser settings to share it. The route works without it.',
    insecure: 'Location needs a secure (https://) connection; on http it only works on localhost. The route works without it.',
    unsupported: 'This browser cannot share location. The route works without it.',
    error: 'Your location could not be read or sent. Try again, or carry on without it.',
  }[state]
  return (
    <div className="flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-ink/[0.04] px-4 py-3 text-sm text-ink/75">
      <span>{note ?? 'You are not sharing your location.'}</span>
      {state !== 'unsupported' && state !== 'insecure' && (
        <button type="button" onClick={onStart} className="btn-outline px-4 py-1.5 text-xs">
          Share my location
        </button>
      )}
    </div>
  )
}

/** /collector/routes/:id (STEP 13): the collector's route on a phone. */
export default function CollectorRouteDetail() {
  const { id } = useParams()
  const toast = useToast()
  const [route, setRoute] = useState(null)
  const [error, setError] = useState(null)
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState([])
  const [askConsent, setAskConsent] = useState(false)
  const [finishing, setFinishing] = useState(false)
  const [reasons, setReasons] = useState({})
  const sharing = useLocationSharing(id)

  const load = useCallback(() => collectorRoute(id).then((r) => (setRoute(r), setError(null))).catch(setError), [id])
  // Live: staff reorder the route, a stop leaves it, or it is cancelled. Own position updates are skipped.
  useRouteLive('route.changed', (e) => {
    if (String(e.route_id) === String(id) && e.parts.some((p) => p !== 'position')) load()
  }, { channel: 'me' })
  useEffect(() => {
    if (!isDemoMode) load()
  }, [load])
  // Sharing ends with the route.
  useEffect(() => {
    if (route && route.status !== 'in_progress' && sharing.state === 'on') sharing.pause()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [route?.status])

  const stops = route?.stops ?? []
  const openStops = stops.filter((s) => s.status === 'pending' || s.status === 'arrived')
  const next = openStops[0]
  const finished = stops.filter((s) => s.status === 'done' || s.status === 'skipped')

  const start = async () => {
    setBusy(true)
    setErrors([])
    try {
      setRoute(await startCollectorRoute(id))
      toast('Route started')
      setAskConsent(true)
    } catch (err) {
      setErrors(allErrors(err))
    } finally {
      setBusy(false)
    }
  }

  const finish = async () => {
    setBusy(true)
    setErrors([])
    try {
      setRoute(await finishCollectorRoute(id, reasons))
      setFinishing(false)
      toast('Route finished')
    } catch (err) {
      setErrors(allErrors(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <DashboardShell active="My Routes">
      <Link to="/collector/routes" className="mb-3 inline-block text-xs font-semibold text-forest underline">
        ← My routes
      </Link>
      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Routes need the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error.status === 404 ? 'This route is not one of yours.' : error.message} />
      ) : !route ? (
        <div className={`${panel} h-[420px] animate-pulse`} aria-busy="true" />
      ) : (
        <div className="mx-auto max-w-2xl space-y-3">
          <header className={`${panel} space-y-2 p-4`}>
            <div className="flex items-start justify-between gap-2">
              <div>
                <p className="text-xs font-semibold text-ink/50">{route.route_code}</p>
                <h1 className="font-serif text-2xl text-forest">{route.name}</h1>
                <p className="text-sm text-ink/65">
                  {formatDate(route.service_date)} · {route.vehicle?.vehicle_code} · ≈ {fmtKm(route.planned_distance_km)} · {fmtMinutes(route.planned_minutes)}
                </p>
              </div>
              <RouteBadge status={route.status} label={route.status_label} />
            </div>
            <ProgressBar progress={route.progress} />
            {route.status === 'assigned' &&
              (route.can.start ? (
                <button type="button" disabled={busy} onClick={start} className="btn-primary w-full justify-center py-3 text-sm disabled:opacity-50">
                  {busy ? 'Starting…' : 'Start route'}
                </button>
              ) : (
                <p className="text-xs text-ink/60">You can start this route on {formatDate(route.service_date)}.</p>
              ))}
            <p className="text-[11px] text-ink/50">Keep this page open on your phone while you work: browsers stop location sharing in the background or when the screen is off.</p>
          </header>

          {route.status === 'in_progress' && <SharingBar sharing={sharing} onStart={() => setAskConsent(true)} />}
          {errors.length > 0 && <FormError message={errors.join(' ')} />}

          {next && <StopCard route={route} stop={next} next onDone={setRoute} />}
          {route.status === 'in_progress' && !next && <p className={`${panel} p-4 text-center text-sm text-forest`}>Every stop is done. Finish the route below.</p>}

          <section className={`${panel} overflow-hidden`} aria-label="Map of the stops">
            <div className="h-[260px]">
              <RouteMap stops={stops} start={route.start_point} end={route.end_point} nextId={next?.id} />
            </div>
          </section>

          {openStops.slice(1).map((s) => (
            <StopCard key={s.id} route={route} stop={s} onDone={setRoute} />
          ))}

          {finished.length > 0 && (
            <section className={`${panel} space-y-2 p-4`}>
              <h2 className="font-serif text-lg text-forest">Done</h2>
              {finished.map((s) => (
                <div key={s.id} className="rounded-xl bg-white/70 p-2 ring-1 ring-ink/[0.06]">
                  <StopSummary stop={s} />
                </div>
              ))}
            </section>
          )}

          {route.can.finish && (
            <section className={`${panel} space-y-3 p-4`}>
              {!finishing ? (
                <button type="button" onClick={() => (openStops.length ? setFinishing(true) : finish())} disabled={busy} className="btn-outline w-full justify-center py-3 text-sm">
                  Finish route
                </button>
              ) : (
                <>
                  <p className="text-sm font-semibold text-forest">These stops are not done. Give a reason for each to finish (residents are told).</p>
                  {openStops.map((s) => (
                    <label key={s.id} className="block text-xs font-semibold text-ink/70">
                      Stop {s.position} · {s.stop_type === 'bin' ? `bin ${s.bin?.bin_code}` : s.pickup?.request_code}
                      <input value={reasons[s.id] ?? ''} onChange={(e) => setReasons((r) => ({ ...r, [s.id]: e.target.value }))} maxLength={255} placeholder="Reason" className={`${inputClass()} mt-1`} />
                    </label>
                  ))}
                  <div className="flex gap-2">
                    <button type="button" onClick={() => setFinishing(false)} className="btn-outline px-4 py-2 text-xs">
                      Back
                    </button>
                    <button type="button" disabled={busy || openStops.some((s) => !reasons[s.id]?.trim())} onClick={finish} className="btn-primary px-5 py-2 text-xs disabled:opacity-50">
                      {busy ? 'Finishing…' : 'Skip them and finish'}
                    </button>
                  </div>
                </>
              )}
            </section>
          )}
        </div>
      )}

      <ConfirmDialog
        open={askConsent}
        title="Share your location on this route?"
        confirmLabel="Share my location"
        cancelLabel="No, thanks"
        onCancel={() => setAskConsent(false)}
        onConfirm={() => {
          setAskConsent(false)
          sharing.start()
        }}
      >
        <ul className="list-disc space-y-1.5 pl-5 text-sm text-ink/75">
          <li>While this route is in progress, your phone sends its position about every 20 seconds.</li>
          <li>Staff see it on the route map. Residents only see an arrival time for their own pickup, never where you are.</li>
          <li>Only your latest position is kept. It is deleted when you press Stop, finish the route, or after 2 hours.</li>
          <li>Keep this page open: browsers stop sharing in the background.</li>
        </ul>
        <p className="mt-3 text-xs text-ink/60">You can say no: the route works the same without it.</p>
      </ConfirmDialog>
    </DashboardShell>
  )
}
