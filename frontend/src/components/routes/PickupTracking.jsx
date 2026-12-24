import { useCallback, useEffect, useState } from 'react'
import { getPickupTracking } from '../../api'
import { panel } from '../dashboard/DashboardShell'
import { fmtTime, isStale, usePolling, useRouteLive, useTick } from './routeKit'

const POLL_MS = 25000
const LIVE_STATUSES = ['assigned', 'in_progress']

/**
 * The resident's tracking card (STEP 13): "On the way", stops before theirs, an arrival window
 * and the last update time. It never shows the collector's position, the route or other
 * addresses (the API does not send them). Live over the WebSocket; it polls every 25 s only
 * while the connection is down.
 */
export default function PickupTracking({ requestId, status }) {
  const [t, setT] = useState(null)
  const live = LIVE_STATUSES.includes(status)
  const load = useCallback(() => {
    getPickupTracking(requestId)
      .then(setT)
      .catch(() => {})
  }, [requestId])
  // Live: the server says "refresh" on the resident's own channel; it never sends a position.
  const { live: socketLive } = useRouteLive('pickup.tracking', (e) => {
    if (String(e.collection_request_id) === String(requestId)) load()
  }, { channel: 'me' })
  useEffect(() => {
    if (live) load()
  }, [live, load])
  // Fallback only while the WebSocket is down.
  usePolling(load, POLL_MS, live && !socketLive)
  // When no new position comes for 3 minutes, switch to the plan without waiting for anything.
  useTick(30000)
  const goneStale = t?.status === 'on_the_way' && !t.location_stale && t.last_update_at && isStale({ recorded_at: t.last_update_at })
  useEffect(() => {
    if (goneStale) load()
  }, [goneStale, load])

  if (!live || !t?.on_route || t.status === 'not_on_route') return null
  const eta = t.eta_from && t.eta_to ? `${fmtTime(t.eta_from)}–${fmtTime(t.eta_to)}` : null

  return (
    <section className={`${panel} space-y-2 p-5`} aria-live="polite" aria-label="Pickup tracking">
      <div className="flex items-center gap-2">
        {t.status === 'on_the_way' && <span className="h-2.5 w-2.5 animate-pulse rounded-full bg-[#E9A23B]" aria-hidden="true" />}
        <h2 className="font-serif text-xl text-forest">{t.message}</h2>
      </div>
      {['planned', 'on_the_way'].includes(t.status) && (
        <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-3">
          <div>
            <dt className="text-xs text-ink/55">Expected</dt>
            <dd className="mt-0.5 font-semibold text-ink">{eta ?? 'Not known yet'}</dd>
          </div>
          <div>
            <dt className="text-xs text-ink/55">Stops before yours</dt>
            <dd className="mt-0.5 font-semibold text-ink">{t.stops_before}</dd>
          </div>
          {t.status === 'on_the_way' && (
            <div>
              <dt className="text-xs text-ink/55">Last update</dt>
              <dd className="mt-0.5 font-semibold text-ink">{t.last_update_at ? fmtTime(t.last_update_at) : '—'}</dd>
            </div>
          )}
        </dl>
      )}
      {t.status === 'on_the_way' && t.location_stale && (
        <p className="rounded-lg bg-[#FCEFD9] px-3 py-2 text-xs text-[#6E3B08]">Location not updated recently. The time above comes from the plan.</p>
      )}
      {t.estimate && <p className="text-[11px] text-ink/50">An estimate: traffic and earlier stops can change it.</p>}
    </section>
  )
}
