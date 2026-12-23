import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { isDemoMode, myImpact } from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import { categoryColor } from '../components/dashboard/wasteColors'
import { hasPermission } from '../components/waste/catalogue'

const fmtMonth = (ym) => new Date(`${ym}-01T00:00:00`).toLocaleDateString(undefined, { month: 'short' })
const num = (v, d = 1) => Number(v).toLocaleString(undefined, { maximumFractionDigits: d })

// Simple milestones on CO2 saved, so progress feels concrete.
const MILESTONES = [10, 25, 50, 100, 250, 500, 1000]

/** /dashboard/impact: what your recycling has done for the environment. */
export default function Impact() {
  const { user } = useAuth()
  const allowed = hasPermission(user, 'impact.view-own') || hasPermission(user, 'reports.view')
  const [data, setData] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (isDemoMode || !allowed) return undefined
    let live = true
    myImpact()
      .then((d) => live && (setData(d), setError('')))
      .catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [allowed])

  if (!allowed) {
    return (
      <DashboardShell active="Impact">
        <p className={`${panel} mx-auto max-w-lg p-8 text-center text-sm text-ink/70`}>The impact page is for residents who recycle with EcoCycle.</p>
      </DashboardShell>
    )
  }

  const t = data?.totals
  const co2 = t?.co2_saved_kg ?? 0
  const next = MILESTONES.find((m) => m > co2)
  const prev = [...MILESTONES].reverse().find((m) => m <= co2) ?? 0
  const topMonth = Math.max(1, ...(data?.monthly ?? []).map((m) => Math.max(m.collected_kg, m.co2_saved_kg)))

  return (
    <DashboardShell active="Impact">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Your impact</h1>
        <p className="mt-1 text-sm text-ink/70">What your recycling has done for the planet so far.</p>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Your impact needs the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !data ? (
        <div className="space-y-5">
          <div className={`${panel} h-52 animate-pulse`} />
          <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
            <div className={`${panel} h-64 animate-pulse`} />
            <div className={`${panel} h-64 animate-pulse`} />
          </div>
        </div>
      ) : (
        <div className="space-y-5">
          {/* hero */}
          <section className="relative overflow-hidden rounded-2xl bg-forest-800 p-5 text-white shadow-card sm:p-7" aria-label="CO2 saved">
            <div className="grid grid-cols-1 gap-6 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] md:items-center">
              <div>
                <p className="text-sm text-white/75">CO₂ kept out of the air (estimate)</p>
                <p className="mt-1 font-serif text-5xl leading-none sm:text-6xl">
                  {num(co2)} <span className="text-3xl">kg</span>
                </p>
                {next ? (
                  <>
                    <div className="mt-4 h-2.5 max-w-sm overflow-hidden rounded-full bg-white/15" role="progressbar" aria-valuemin={prev} aria-valuemax={next} aria-valuenow={co2} aria-label={`Progress to ${next} kg`}>
                      <div className="dash-fill h-full rounded-full bg-[#8FD18F]" style={{ width: `${((co2 - prev) / (next - prev)) * 100}%` }} />
                    </div>
                    <p className="mt-2 text-xs text-white/70">
                      {num(next - co2)} kg to your next milestone of {next} kg
                    </p>
                  </>
                ) : (
                  <p className="mt-3 text-sm text-white/80">You have passed every milestone. Amazing.</p>
                )}
              </div>
              <dl className="grid grid-cols-2 gap-3">
                {[
                  ['leaf', `${num(data.equivalents.tree_years)}`, 'years of a tree absorbing CO₂'],
                  ['pin', `${num(data.equivalents.car_km, 0)} km`, 'of car driving avoided'],
                  ['recycle', `${num(t.landfill_diverted_kg)} kg`, 'kept out of landfill'],
                  ['star', t.recycling_rate_percent == null ? '–' : `${t.recycling_rate_percent}%`, 'of your waste recycled'],
                ].map(([icon, value, label]) => (
                  <div key={label} className="rounded-xl bg-white/10 p-3 ring-1 ring-white/10">
                    <DIcon name={icon} className="h-5 w-5 text-[#8FD18F]" />
                    <dd className="mt-1 font-serif text-2xl leading-tight">{value}</dd>
                    <dt className="text-[11px] leading-snug text-white/70">{label}</dt>
                  </div>
                ))}
              </dl>
            </div>
          </section>

          <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
            {/* trend */}
            <section className={`${panel} p-4 sm:p-5`} aria-labelledby="trend">
              <h2 id="trend" className="font-serif text-xl text-forest">
                Last 6 months
              </h2>
              <div className="mt-4 flex h-44 items-end gap-2 sm:gap-3" role="list" aria-label="Waste handed over and CO2 saved per month">
                {data.monthly.map((m) => (
                  <div key={m.month} role="listitem" className="flex h-full flex-1 flex-col items-center justify-end gap-1" aria-label={`${fmtMonth(m.month)}: ${num(m.collected_kg)} kg handed over, ${num(m.co2_saved_kg)} kg CO2 saved`}>
                    <div className="flex h-full w-full items-end justify-center gap-0.5">
                      <div className="w-1/2 max-w-[16px] rounded-t bg-[#C9970F]" style={{ height: `${(m.collected_kg / topMonth) * 100}%`, minHeight: m.collected_kg ? 3 : 0 }} />
                      <div className="w-1/2 max-w-[16px] rounded-t bg-[#2F8A45]" style={{ height: `${(m.co2_saved_kg / topMonth) * 100}%`, minHeight: m.co2_saved_kg ? 3 : 0 }} />
                    </div>
                    <span className="text-[11px] text-ink/60">{fmtMonth(m.month)}</span>
                  </div>
                ))}
              </div>
              <ul className="mt-3 flex flex-wrap gap-4 text-xs text-ink/70">
                <li className="flex items-center gap-1.5">
                  <span className="h-2.5 w-2.5 rounded-full bg-[#C9970F]" /> Handed over (kg)
                </li>
                <li className="flex items-center gap-1.5">
                  <span className="h-2.5 w-2.5 rounded-full bg-[#2F8A45]" /> CO₂ saved (kg)
                </li>
              </ul>
            </section>

            {/* by material */}
            <section className={`${panel} p-4 sm:p-5`} aria-labelledby="materials">
              <h2 id="materials" className="font-serif text-xl text-forest">
                Recycled by material
              </h2>
              {data.by_material.length === 0 ? (
                <p className="mt-3 rounded-xl bg-sage-50 p-5 text-center text-sm text-ink/60">
                  Nothing recycled yet.{' '}
                  <Link to="/dashboard/request-collection" className="font-semibold text-forest hover:underline">
                    Schedule a pickup
                  </Link>
                </p>
              ) : (
                <ul className="mt-3 space-y-3">
                  {data.by_material.map((m) => (
                    <li key={m.slug ?? m.name}>
                      <div className="flex items-center justify-between gap-2 text-sm">
                        <span className="flex min-w-0 items-center gap-2">
                          <span className="h-2.5 w-2.5 shrink-0 rounded-full" style={{ background: categoryColor(m.slug) }} />
                          <span className="truncate text-ink/85">{m.name}</span>
                        </span>
                        <span className="shrink-0 text-xs text-ink/60">
                          <span className="font-semibold text-forest">{num(m.recycled_kg)} kg</span> · {num(m.co2_saved_kg)} kg CO₂
                        </span>
                      </div>
                      <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-ink/[0.07]">
                        <div className="h-full rounded-full" style={{ width: `${(m.recycled_kg / Math.max(0.01, t.recycled_kg)) * 100}%`, background: categoryColor(m.slug) }} />
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </section>
          </div>

          <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
            {/* community */}
            <section className={`${panel} p-4 sm:p-5`} aria-labelledby="community">
              <h2 id="community" className="font-serif text-xl text-forest">
                Your neighbourhood this month
              </h2>
              <p className="mt-1 text-xs text-ink/60">Everyone recycling with EcoCycle, all together.</p>
              <dl className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                {[
                  ['Households', data.community.households],
                  ['Handed over', `${num(data.community.collected_kg)} kg`],
                  ['Recycled', `${num(data.community.recycled_kg)} kg`],
                  ['CO₂ saved', `${num(data.community.co2_saved_kg)} kg`],
                ].map(([k, v]) => (
                  <div key={k} className="rounded-xl bg-sage-50 p-3">
                    <dd className="font-serif text-xl text-forest">{v}</dd>
                    <dt className="text-[11px] text-ink/60">{k}</dt>
                  </div>
                ))}
              </dl>
              {data.community.my_share_percent != null && (
                <p className="mt-4 text-sm text-ink/75">
                  You brought <span className="font-semibold text-forest">{data.community.my_share_percent}%</span> of this month's waste for recycling.
                </p>
              )}
            </section>

            {/* this month + how it is worked out */}
            <section className={`${panel} p-4 sm:p-5`} aria-labelledby="month">
              <h2 id="month" className="font-serif text-xl text-forest">
                This month
              </h2>
              <dl className="mt-3 grid grid-cols-3 gap-3">
                {[
                  ['Handed over', `${num(data.this_month.collected_kg)} kg`],
                  ['Recycled', `${num(data.this_month.recycled_kg)} kg`],
                  ['CO₂ saved', `${num(data.this_month.co2_saved_kg)} kg`],
                ].map(([k, v]) => (
                  <div key={k} className="rounded-xl bg-sage-50 p-3">
                    <dd className="font-serif text-xl text-forest">{v}</dd>
                    <dt className="text-[11px] text-ink/60">{k}</dt>
                  </div>
                ))}
              </dl>
              <details className="mt-4 text-xs text-ink/65">
                <summary className="cursor-pointer font-semibold text-forest">How these numbers are worked out</summary>
                <ul className="mt-2 list-disc space-y-1 pl-5">
                  <li>Recycled weight is what recycling centres reported for your pickups.</li>
                  <li>CO₂ saved ≈ recycled kg × {data.factors.co2_kg_per_kg_recycled} (a rough average for household recyclables).</li>
                  <li>
                    Tree years ≈ CO₂ ÷ {data.factors.tree_co2_kg_per_year} kg (one young tree in a year); car km ≈ CO₂ ÷ {data.factors.car_co2_kg_per_km} kg per km.
                  </li>
                  <li>These are estimates to show the scale, not exact measurements.</li>
                </ul>
              </details>
            </section>
          </div>
        </div>
      )}
    </DashboardShell>
  )
}
