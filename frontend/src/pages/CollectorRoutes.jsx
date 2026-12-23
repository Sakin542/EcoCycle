import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { collectorRoutes, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { formatDate } from '../components/reports/reportKit'
import { RouteBadge, fmtKm, fmtMinutes } from '../components/routes/routeKit'
import { hasPermission } from '../components/waste/catalogue'

/** /collector/routes (STEP 13): the signed-in collector's own routes. */
export default function CollectorRoutes() {
  const { user } = useAuth()
  const canWork = hasPermission(user, 'routes.view-assigned')
  const [scope, setScope] = useState('today')
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (isDemoMode || !canWork) return
    let live = true
    setResult(null)
    collectorRoutes({ scope })
      .then((r) => live && (setResult(r), setError('')))
      .catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [scope, canWork])

  const routes = result?.data
  return (
    <DashboardShell active="My Routes">
      <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">My routes</h1>
          <p className="mt-1 text-sm text-ink/70">Your rounds, stop by stop. Open today's route on your phone.</p>
        </div>
        <div className="flex gap-1 rounded-full bg-ink/[0.04] p-1" role="tablist" aria-label="Which routes">
          {[
            ['today', 'Today'],
            ['upcoming', 'Upcoming'],
            ['history', 'History'],
          ].map(([v, l]) => (
            <button key={v} type="button" role="tab" aria-selected={scope === v} onClick={() => setScope(v)} className={`rounded-full px-4 py-1.5 text-xs font-semibold ${scope === v ? 'bg-forest text-white shadow' : 'text-ink/70'}`}>
              {l}
            </button>
          ))}
        </div>
      </div>
      {!canWork ? (
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>This page is for collection agents.</p>
      ) : isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Routes need the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !routes ? (
        <div className={`${panel} h-[220px] animate-pulse`} aria-busy="true" />
      ) : routes.length === 0 ? (
        <p className={`${panel} p-8 text-center text-sm text-ink/65`}>
          No routes {scope === 'today' ? 'today' : scope === 'upcoming' ? 'coming up' : 'yet'}. Single pickups are in{' '}
          <Link to="/collector/pickups" className="font-semibold text-forest underline">
            My pickups
          </Link>
          .
        </p>
      ) : (
        <ul className="space-y-2">
          {routes.map((r) => (
            <li key={r.id}>
              <Link to={`/collector/routes/${r.id}`} className={`${panel} flex flex-wrap items-center justify-between gap-3 p-4 transition hover:ring-forest/30`}>
                <div>
                  <p className="text-xs font-semibold text-ink/50">{r.route_code}</p>
                  <p className="text-lg font-semibold text-forest">{r.name}</p>
                  <p className="text-sm text-ink/65">
                    {formatDate(r.service_date)} · {r.time_slot ? `${r.time_slot.name} ${r.time_slot.window}` : 'whole day'} · {r.vehicle?.vehicle_code}
                  </p>
                  <p className="text-xs text-ink/55">
                    {r.done_stops_count}/{r.stops_count} stops · ≈ {fmtKm(r.planned_distance_km)} · {fmtMinutes(r.planned_minutes)}
                  </p>
                </div>
                <RouteBadge status={r.status} label={r.status_label} />
              </Link>
            </li>
          ))}
        </ul>
      )}
    </DashboardShell>
  )
}
