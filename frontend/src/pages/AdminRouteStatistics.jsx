import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { adminCollectors, adminRouteStatistics, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { dhakaToday } from '../components/routes/routeKit'
import { hasPermission } from '../components/waste/catalogue'

const rate = (r) => (r == null ? 'not measured' : `${r}%`)

function Table({ title, rows, linkFor }) {
  return (
    <section className={`${panel} overflow-hidden`}>
      <h2 className="px-4 pt-4 font-serif text-xl text-forest">{title}</h2>
      {rows.length === 0 ? (
        <p className="p-4 text-sm text-ink/60">Nothing in this period.</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="mt-2 w-full min-w-[560px] text-sm">
            <thead className="text-left text-xs text-ink/55">
              <tr>
                {['', 'Stops', 'Measured', 'On time', 'Early', 'Late', 'Not measured', 'On-time rate'].map((h) => (
                  <th key={h} scope="col" className="px-4 py-2 font-semibold">
                    {h}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={`${r.id}-${r.label}`} className="border-t border-ink/[0.06]">
                  <th scope="row" className="px-4 py-2 text-left font-medium">
                    {linkFor && r.id ? (
                      <Link to={linkFor(r)} className="text-forest underline">
                        {r.label}
                      </Link>
                    ) : (
                      r.label
                    )}
                  </th>
                  <td className="px-4 py-2 tabular-nums">{r.stops}</td>
                  <td className="px-4 py-2 tabular-nums">{r.measured}</td>
                  <td className="px-4 py-2 tabular-nums">{r.on_time}</td>
                  <td className="px-4 py-2 tabular-nums">{r.early}</td>
                  <td className="px-4 py-2 tabular-nums">{r.late}</td>
                  <td className="px-4 py-2 tabular-nums text-ink/55">{r.not_measured}</td>
                  <td className="px-4 py-2 font-semibold tabular-nums">{rate(r.on_time_rate)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  )
}

/** /admin/collection-routes/statistics (STEP 13): on-time rate by collector, route, area and dates. */
export default function AdminRouteStatistics() {
  const { user } = useAuth()
  const canManage = hasPermission(user, 'routes.manage')
  const [from, setFrom] = useState(dhakaToday(-29))
  const [to, setTo] = useState(dhakaToday())
  const [collectorId, setCollectorId] = useState('')
  const [collectors, setCollectors] = useState([])
  const [stats, setStats] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (isDemoMode || !canManage || !hasPermission(user, 'pickups.manage')) return
    adminCollectors({ per_page: 100 })
      .then((r) => setCollectors(r.data ?? []))
      .catch(() => setCollectors([]))
  }, [canManage, user])
  useEffect(() => {
    if (isDemoMode || !canManage || !from || !to) return
    let live = true
    setStats(null)
    adminRouteStatistics({ from, to, collector_id: collectorId })
      .then((s) => live && (setStats(s), setError('')))
      .catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [from, to, collectorId, canManage])

  return (
    <DashboardShell active="Collection Routes">
      <Link to="/admin/collection-routes" className="mb-3 inline-block text-xs font-semibold text-forest underline">
        ← All routes
      </Link>
      <h1 className="font-serif text-4xl text-forest">On-time statistics</h1>
      <p className="mt-1 text-sm text-ink/70">How often collectors reach residents inside the booked pickup slot.</p>

      {!canManage ? (
        <p className={`${panel} mt-5 p-8 text-center text-sm text-ink/70`}>You need the route management permission for this page.</p>
      ) : (
        <div className="mt-5 space-y-4">
          <div className={`${panel} grid grid-cols-1 gap-3 p-4 sm:grid-cols-3`}>
            <label className="text-xs font-semibold text-ink/70">
              From
              <input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} className={`${inputClass()} mt-1`} />
            </label>
            <label className="text-xs font-semibold text-ink/70">
              To
              <input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} className={`${inputClass()} mt-1`} />
            </label>
            <label className="text-xs font-semibold text-ink/70">
              Collector
              <select value={collectorId} onChange={(e) => setCollectorId(e.target.value)} className={`${inputClass()} mt-1`}>
                <option value="">Everyone</option>
                {collectors.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.user?.name ?? c.name ?? c.employee_code}
                  </option>
                ))}
              </select>
            </label>
          </div>
          {isDemoMode ? (
            <p className={`${panel} p-6 text-sm text-ink/75`}>Statistics need the EcoCycle API.</p>
          ) : error ? (
            <FormError message={error} />
          ) : !stats ? (
            <div className={`${panel} h-[300px] animate-pulse`} aria-busy="true" />
          ) : (
            <>
              <dl className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-7">
                {[
                  ['On-time rate', rate(stats.totals.on_time_rate)],
                  ['Stops', stats.totals.stops],
                  ['Measured', stats.totals.measured],
                  ['On time', stats.totals.on_time],
                  ['Early', stats.totals.early],
                  ['Late', stats.totals.late],
                  ['Not measured', stats.totals.not_measured],
                ].map(([k, v]) => (
                  <div key={k} className={`${panel} p-3`}>
                    <dd className="font-serif text-2xl tabular-nums text-forest">{v}</dd>
                    <dt className="text-[11px] text-ink/60">{k}</dt>
                  </div>
                ))}
              </dl>
              <p className="text-xs text-ink/60">{stats.definition}</p>
              <Table title="By collector" rows={stats.by_collector} />
              <Table title="By route" rows={stats.by_route} linkFor={(r) => `/admin/collection-routes/${r.id}`} />
              <Table title="By area" rows={stats.by_area} />
            </>
          )}
        </div>
      )}
    </DashboardShell>
  )
}
