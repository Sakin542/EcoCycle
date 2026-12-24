import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { adminRoutes, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { formatDate } from '../components/reports/reportKit'
import { ROUTE_STATUSES, RouteBadge, dhakaToday, fmtKm, fmtMinutes, useRouteLive } from '../components/routes/routeKit'
import { hasPermission } from '../components/waste/catalogue'
import { Pager } from './WasteCategories'

/** /admin/collection-routes (STEP 13): every route, by date and status. */
export default function AdminCollectionRoutes() {
  const { user } = useAuth()
  const canManage = hasPermission(user, 'routes.manage')
  const [date, setDate] = useState(dhakaToday())
  const [status, setStatus] = useState('')
  const [search, setSearch] = useState('')
  const [term, setTerm] = useState('')
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const [tick, setTick] = useState(0)

  useEffect(() => {
    const t = setTimeout(() => setTerm(search.trim()), 300)
    return () => clearTimeout(t)
  }, [search])
  useEffect(() => {
    setPage(1)
    setResult(null)
  }, [date, status, term])
  useEffect(() => {
    if (isDemoMode || !canManage) return
    let live = true
    adminRoutes({ date, status, search: term, page, per_page: 15 })
      .then((r) => live && (setResult(r), setError('')))
      .catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [date, status, term, page, canManage, tick])

  // Live: progress and status change as collectors work (positions alone do not reload the list).
  const timer = useRef(null)
  useRouteLive('route.changed', (e) => {
    if (e.parts.every((p) => p === 'position')) return
    clearTimeout(timer.current)
    timer.current = setTimeout(() => setTick((t) => t + 1), 400)
  })

  if (!canManage) {
    return (
      <DashboardShell active="Collection Routes">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>You need the route management permission for this page.</p>
      </DashboardShell>
    )
  }

  const routes = result?.data
  return (
    <DashboardShell active="Collection Routes">
      <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Collection routes</h1>
          <p className="mt-1 text-sm text-ink/70">Group scheduled pickups into rounds, order them, assign them and follow them live.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Link to="/admin/collection-routes/statistics" className="btn-outline px-4 py-2 text-xs">
            On-time statistics
          </Link>
          <Link to="/admin/collection-routes/templates" className="btn-outline px-4 py-2 text-xs">
            Templates
          </Link>
          <Link to="/admin/collection-routes/new" className="btn-primary px-4 py-2 text-xs">
            New route
          </Link>
        </div>
      </div>

      <div className={`${panel} mb-4 grid grid-cols-1 gap-3 p-4 sm:grid-cols-[auto_auto_1fr]`}>
        <label className="text-xs font-semibold text-ink/70">
          Date
          <input type="date" value={date} onChange={(e) => setDate(e.target.value)} className={`${inputClass()} mt-1`} />
        </label>
        <label className="text-xs font-semibold text-ink/70">
          Status
          <select value={status} onChange={(e) => setStatus(e.target.value)} className={`${inputClass()} mt-1`}>
            <option value="">All</option>
            {ROUTE_STATUSES.map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </select>
        </label>
        <label className="text-xs font-semibold text-ink/70">
          Search
          <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Route code or name" className={`${inputClass()} mt-1`} />
        </label>
        {date && (
          <button type="button" onClick={() => setDate('')} className="justify-self-start text-xs font-semibold text-forest underline sm:col-span-3">
            Show every date
          </button>
        )}
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Routes need the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !routes ? (
        <div className={`${panel} h-[280px] animate-pulse`} aria-busy="true" />
      ) : routes.length === 0 ? (
        <div className={`${panel} p-8 text-center text-sm text-ink/65`}>
          No routes {date ? `on ${formatDate(date)}` : 'yet'}.{' '}
          <Link to="/admin/collection-routes/new" className="font-semibold text-forest underline">
            Build one
          </Link>
          .
        </div>
      ) : (
        <>
          <ul className="space-y-2">
            {routes.map((r) => (
              <li key={r.id}>
                <Link to={`/admin/collection-routes/${r.id}`} className={`${panel} grid grid-cols-1 gap-2 p-4 transition hover:ring-forest/30 sm:grid-cols-[1.4fr_1fr_1fr_auto] sm:items-center`}>
                  <div>
                    <p className="text-xs font-semibold text-ink/50">{r.route_code}</p>
                    <p className="font-semibold text-forest">{r.name}</p>
                    <p className="text-xs text-ink/60">
                      {formatDate(r.service_date)}
                      {r.time_slot ? ` · ${r.time_slot.name} ${r.time_slot.window}` : ' · whole day'}
                    </p>
                  </div>
                  <p className="text-sm text-ink/75">
                    {r.collector?.name ?? <span className="text-ink/45">No collector yet</span>}
                    {r.vehicle && <span className="block text-xs text-ink/55">{r.vehicle.vehicle_code}</span>}
                  </p>
                  <p className="text-sm text-ink/75">
                    {r.done_stops_count + r.skipped_stops_count}/{r.stops_count} stops
                    <span className="block text-xs text-ink/55">
                      ≈ {fmtKm(r.planned_distance_km)} · {fmtMinutes(r.planned_minutes)}
                    </span>
                  </p>
                  <RouteBadge status={r.status} label={r.status_label} />
                </Link>
              </li>
            ))}
          </ul>
          {result.meta?.pagination && <Pager pagination={result.meta.pagination} onPage={setPage} />}
        </>
      )}
    </DashboardShell>
  )
}
