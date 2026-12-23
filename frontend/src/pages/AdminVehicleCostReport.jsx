import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { adminVehicleCostReport, adminVehicles, downloadVehicleCostCsv, isDemoMode } from '../api'
import { useAuth } from '../auth'
import { FormError, inputClass } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { useToast } from '../components/ui/Toast'
import { ENERGY_TYPES, km, money, useVehicleLive, VEHICLE_TYPES } from '../components/vehicles/vehicleKit'
import { hasPermission } from '../components/waste/catalogue'

const monthStart = () => `${new Date().toLocaleDateString('en-CA').slice(0, 7)}-01`
const monthEnd = () => new Date(new Date().getFullYear(), new Date().getMonth() + 1, 0).toLocaleDateString('en-CA')
const fmtMonth = (ym) => new Date(`${ym}-01T00:00:00`).toLocaleDateString(undefined, { month: 'short', year: '2-digit' })
const perKm = (v) => (v == null ? <span className="text-xs text-ink/50">Not enough data</span> : money(v))

/** /admin/vehicles/cost-report (STEP 12). Live: refreshes when any vehicle's records change. */
export default function AdminVehicleCostReport() {
  const { user } = useAuth()
  const toast = useToast()
  const allowed = hasPermission(user, 'vehicles.reports')
  const [params] = useSearchParams()
  const [filters, setFilters] = useState({ from: monthStart(), to: monthEnd(), vehicle_id: params.get('vehicle_id') ?? '', vehicle_type: '', energy_type: '' })
  const [vehicles, setVehicles] = useState([])
  const [report, setReport] = useState(null)
  const [error, setError] = useState('')
  const [tick, setTick] = useState(0)
  const [downloading, setDownloading] = useState(false)

  useEffect(() => {
    if (isDemoMode || !allowed) return
    adminVehicles({ per_page: 100, archived: 'with' }).then(({ data }) => setVehicles(data)).catch(() => {})
  }, [allowed])
  useEffect(() => {
    if (isDemoMode || !allowed) return undefined
    let live = true
    adminVehicleCostReport(filters).then((r) => live && (setReport(r), setError(''))).catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [filters, allowed, tick])
  useVehicleLive(() => setTick((t) => t + 1))

  if (!allowed) {
    return (
      <DashboardShell active="Vehicle Costs">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>The cost report needs the vehicle reports permission.</p>
      </DashboardShell>
    )
  }

  const set = (k) => (e) => setFilters((f) => ({ ...f, [k]: e.target.value }))
  const csv = async () => {
    setDownloading(true)
    try {
      await downloadVehicleCostCsv(filters)
    } catch (e) {
      toast(e.message, 'error')
    } finally {
      setDownloading(false)
    }
  }
  const fleet = report?.fleet
  const maxMonth = Math.max(1, ...(report?.monthly ?? []).map((m) => m.total_cost))

  return (
    <DashboardShell active="Vehicle Costs">
      <Link to="/admin/vehicles" className="text-xs font-semibold text-forest hover:underline">
        ← Vehicles
      </Link>
      <div className="mb-5 mt-2 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Cost per km</h1>
          <p className="mt-1 text-sm text-ink/70">Fuel, maintenance and papers against the distance driven. Amounts in Taka (BDT).</p>
        </div>
        <button type="button" onClick={csv} disabled={downloading || !report} className="btn-outline px-4 py-2.5 text-sm disabled:opacity-50">
          {downloading ? 'Preparing…' : 'Download CSV'}
        </button>
      </div>

      <div className={`${panel} mb-5 grid grid-cols-1 gap-3 p-4 sm:grid-cols-2 lg:grid-cols-5`} role="search">
        <label className="text-xs text-ink/60">
          From
          <input type="date" value={filters.from} onChange={set('from')} className={`${inputClass()} mt-1`} />
        </label>
        <label className="text-xs text-ink/60">
          To
          <input type="date" value={filters.to} min={filters.from} onChange={set('to')} className={`${inputClass()} mt-1`} />
        </label>
        {[
          ['vehicle_id', 'All vehicles', vehicles.map((v) => [String(v.id), `${v.vehicle_code} · ${v.registration_number}`])],
          ['vehicle_type', 'All types', VEHICLE_TYPES],
          ['energy_type', 'All energy', ENERGY_TYPES],
        ].map(([k, any, list]) => (
          <label key={k} className="text-xs text-ink/60">
            {any.replace('All ', '').replace(/^\w/, (c) => c.toUpperCase())}
            <select value={filters[k]} onChange={set(k)} className={`${inputClass()} mt-1`}>
              <option value="">{any}</option>
              {list.map(([val, l]) => (
                <option key={val} value={val}>
                  {l}
                </option>
              ))}
            </select>
          </label>
        ))}
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>The cost report needs the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !report ? (
        <div className={`${panel} h-[360px] animate-pulse`} />
      ) : (
        <div className="space-y-5">
          <section className="grid grid-cols-2 gap-3 lg:grid-cols-4" aria-label="Fleet">
            {[
              ['Total cost per km', perKm(fleet.total_cost_per_km), fleet.previous_total_cost_per_km != null ? `Before: ${money(fleet.previous_total_cost_per_km)}` : null],
              ['Running cost per km', perKm(fleet.running_cost_per_km), 'Fuel + maintenance'],
              ['Distance', km(fleet.distance_km), `${fleet.vehicles_with_distance} of ${fleet.vehicles} vehicles`],
              ['Total cost', money(fleet.total_cost), `Papers ${money(fleet.document_cost)}`],
            ].map(([k, val, note]) => (
              <div key={k} className={`${panel} p-4`}>
                <p className="text-xs text-ink/60">{k}</p>
                <p className="mt-1 font-serif text-2xl text-forest">{val}</p>
                {note && <p className="mt-1 text-[11px] text-ink/55">{note}</p>}
              </div>
            ))}
          </section>
          {fleet.reason && <p className="rounded-xl bg-[#FCEFD9] p-3 text-sm text-[#6E3B08]">{fleet.reason}</p>}

          <section className={`${panel} p-4 sm:p-5`} aria-labelledby="by-month">
            <h2 id="by-month" className="font-serif text-xl text-forest">
              By month
            </h2>
            <div className="mt-4 flex h-48 items-end gap-2 sm:gap-4" role="list" aria-label="Fleet cost per month">
              {report.monthly.map((m) => (
                <div key={m.month} role="listitem" className="flex h-full flex-1 flex-col items-center justify-end gap-1" aria-label={`${fmtMonth(m.month)}: ${money(m.total_cost)}, ${km(m.distance_km)}`}>
                  <span className="text-[10px] tabular-nums text-ink/60">{m.total_cost_per_km != null ? `${money(m.total_cost_per_km)}/km` : ''}</span>
                  <div className="flex w-full max-w-[44px] flex-col justify-end" style={{ height: `${(m.total_cost / maxMonth) * 100}%`, minHeight: m.total_cost ? 3 : 1 }}>
                    <div className="w-full flex-1 rounded-t bg-[#2F8A45]" style={{ opacity: m.total_cost ? 1 : 0.2 }} />
                  </div>
                  <span className="text-[11px] text-ink/60">{fmtMonth(m.month)}</span>
                </div>
              ))}
            </div>
            <p className="mt-2 text-[11px] text-ink/55">Bars: total cost per month. Above: the fleet cost per km that month.</p>
          </section>

          <section className={`${panel} overflow-x-auto`} aria-label="Vehicles">
            <table className="w-full min-w-[980px] text-left text-sm">
              <thead className="border-b border-ink/10 text-xs text-ink/55">
                <tr>
                  {['Vehicle', 'Distance', 'Fuel', 'Maintenance', 'Papers', 'Running / km', 'Total / km', 'Efficiency', 'Change'].map((h, i) => (
                    <th key={h} scope="col" className={`${i === 0 ? 'px-5' : 'px-3'} py-3 font-semibold`}>
                      {h}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-ink/[0.07]">
                {report.vehicles.map((r) => (
                  <tr key={r.vehicle.id}>
                    <td className="px-5 py-3">
                      <Link to={`/admin/vehicles/${r.vehicle.id}`} className="font-semibold hover:text-forest hover:underline">
                        {r.vehicle.vehicle_code}
                      </Link>
                      <p className="text-xs text-ink/55">{r.vehicle.registration_number}</p>
                      {r.reason && <p className="mt-0.5 max-w-[220px] text-[11px] text-[#8A4B0F]">{r.reason}</p>}
                    </td>
                    <td className="px-3 py-3 text-xs tabular-nums">{km(r.distance_km)}</td>
                    <td className="px-3 py-3 text-xs tabular-nums">{money(r.fuel_cost)}</td>
                    <td className="px-3 py-3 text-xs tabular-nums">{money(r.maintenance_cost)}</td>
                    <td className="px-3 py-3 text-xs tabular-nums">{money(r.document_cost)}</td>
                    <td className="px-3 py-3 text-xs tabular-nums">{perKm(r.running_cost_per_km)}</td>
                    <td className="px-3 py-3 text-xs font-semibold tabular-nums">{perKm(r.total_cost_per_km)}</td>
                    <td className="px-3 py-3 text-xs tabular-nums">{r.km_per_unit ? `${r.km_per_unit} km/${r.fuel_unit}` : '—'}</td>
                    <td className="px-3 py-3 text-xs tabular-nums">
                      {r.change_percent == null ? '—' : <span className={r.change_percent > 0 ? 'text-[#B4442F]' : 'text-[#2F8A45]'}>{`${r.change_percent > 0 ? '▲ +' : '▼ '}${r.change_percent}%`}</span>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </section>
          <details className={`${panel} p-4 text-xs text-ink/70`}>
            <summary className="cursor-pointer font-semibold text-forest">How these numbers are worked out</summary>
            <ul className="mt-2 list-disc space-y-1 pl-5">
              <li>Distance = the last odometer reading in the period − the reading at its start (the last one before the period, or the first inside it).</li>
              <li>Running cost = fuel + completed maintenance in the period. Total cost adds papers, spread evenly over the days they are valid.</li>
              <li>The fleet figure is all costs ÷ all distance of vehicles that have a distance, not an average of the rows.</li>
              <li>Voided logs and cancelled maintenance are left out. Dates follow {report.period.timezone}.</li>
            </ul>
          </details>
        </div>
      )}
    </DashboardShell>
  )
}
