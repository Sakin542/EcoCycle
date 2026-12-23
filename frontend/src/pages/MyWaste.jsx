import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { isDemoMode, myWaste } from '../api'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import DIcon from '../components/dashboard/DashIcons'
import WasteChart from '../components/dashboard/WasteChart'
import { categoryColor } from '../components/dashboard/wasteColors'
import { Pager } from './WasteCategories'

const fmtMonth = (ym) => new Date(`${ym}-01T00:00:00`).toLocaleDateString(undefined, { month: 'short' })
const fmtDate = (iso) => new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })
const kg = (v) => `${Number(v).toLocaleString(undefined, { maximumFractionDigits: 1 })} kg`

/** /dashboard/my-waste: what you handed over, by category, by day and month, and every entry. */
export default function MyWaste() {
  const [days, setDays] = useState(7)
  const [page, setPage] = useState(1)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (isDemoMode) return undefined
    let live = true
    myWaste({ days, page, per_page: 10 })
      .then((r) => live && (setResult(r), setError('')))
      .catch((e) => live && setError(e.message))
    return () => {
      live = false
    }
  }, [days, page])

  const w = result?.data
  const t = w?.totals
  const month = w?.this_month
  const topMonth = Math.max(1, ...(w?.monthly ?? []).map((m) => m.kg))

  return (
    <DashboardShell active="My Waste">
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">My waste</h1>
          <p className="mt-1 text-sm text-ink/70">Everything you have handed over for collection, and what it became.</p>
        </div>
        <Link to="/dashboard/request-collection" className="btn-primary px-5 py-2.5 text-sm">
          Schedule a pickup
        </Link>
      </div>

      {isDemoMode ? (
        <p className={`${panel} p-6 text-sm text-ink/75`}>Your waste needs the EcoCycle API.</p>
      ) : error ? (
        <FormError message={error} />
      ) : !w ? (
        <div className="space-y-5">
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            {[0, 1, 2, 3].map((i) => (
              <div key={i} className={`${panel} h-28 animate-pulse`} />
            ))}
          </div>
          <div className={`${panel} h-72 animate-pulse`} />
        </div>
      ) : (
        <div className="space-y-5">
          {/* totals */}
          <section className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4" aria-label="All-time totals">
            {[
              ['bin', 'Waste handed over', kg(t.collected_kg), month && `${kg(month.current.collected_kg)} this month`],
              ['recycle', 'Recycled', kg(t.recycled_kg), t.collected_kg > 0 ? `${Math.round((t.recycled_kg / t.collected_kg) * 100)}% of your waste` : null],
              ['leaf', 'CO₂ saved (estimate)', kg(t.co2_saved_kg), `${w.co2_factor} kg CO₂ per kg recycled`],
              ['star', 'Points earned', `${t.points_earned} pts`, month && `${month.current.points_earned} this month`],
            ].map(([icon, label, value, note]) => (
              <article key={label} className={`${panel} flex gap-3 p-4`}>
                <span className={`grid h-11 w-11 shrink-0 place-items-center rounded-full ${icon === 'star' ? 'bg-amber-100 text-amber-600' : 'bg-sage-100 text-forest'}`}>
                  <DIcon name={icon} className="h-5 w-5" />
                </span>
                <div className="min-w-0">
                  <p className="text-xs font-medium text-ink/75">{label}</p>
                  <p className="mt-0.5 font-serif text-2xl leading-tight text-ink">{value}</p>
                  {note && <p className="mt-1 text-[11px] text-ink/55">{note}</p>}
                </div>
              </article>
            ))}
          </section>

          <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_340px]">
            {/* per day */}
            <section className={`${panel} p-4 sm:p-5`}>
              <WasteChart title="Per day" ranges={[7, 14, 30]} data={w.daily} days={days} onDays={(d) => (setDays(d), setPage(1))} />
            </section>

            {/* by category */}
            <section className={`${panel} p-4 sm:p-5`} aria-labelledby="by-cat">
              <h2 id="by-cat" className="font-serif text-xl text-forest">
                By category
              </h2>
              {w.by_category.length === 0 ? (
                <p className="mt-3 text-sm text-ink/60">Nothing handed over yet.</p>
              ) : (
                <ul className="mt-3 space-y-3">
                  {w.by_category.map((c) => (
                    <li key={c.slug ?? c.name}>
                      <div className="flex items-center justify-between gap-2 text-sm">
                        <span className="flex min-w-0 items-center gap-2">
                          <span className="h-2.5 w-2.5 shrink-0 rounded-full" style={{ background: categoryColor(c.slug) }} />
                          <span className="truncate text-ink/85">{c.name}</span>
                        </span>
                        <span className="shrink-0 font-semibold tabular-nums text-forest">{kg(c.kg)}</span>
                      </div>
                      <div className="mt-1 h-1.5 overflow-hidden rounded-full bg-ink/[0.07]">
                        <div className="h-full rounded-full" style={{ width: `${(c.kg / Math.max(1, t.collected_kg)) * 100}%`, background: categoryColor(c.slug) }} />
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </section>
          </div>

          <div className="grid grid-cols-1 gap-5 lg:grid-cols-[340px_minmax(0,1fr)]">
            {/* per month */}
            <section className={`${panel} p-4 sm:p-5`} aria-labelledby="per-month">
              <h2 id="per-month" className="font-serif text-xl text-forest">
                Last 6 months
              </h2>
              <div className="mt-4 flex h-40 items-end gap-2" role="list" aria-label="Waste per month">
                {w.monthly.map((m) => (
                  <div key={m.month} role="listitem" className="flex h-full flex-1 flex-col items-center justify-end gap-1" aria-label={`${fmtMonth(m.month)}: ${kg(m.kg)}`}>
                    <span className="text-[10px] tabular-nums text-ink/60">{m.kg > 0 ? m.kg : ''}</span>
                    <div className="w-full max-w-[30px] rounded-t bg-[#2F8A45]" style={{ height: `${(m.kg / topMonth) * 100}%`, minHeight: m.kg > 0 ? 4 : 1, opacity: m.kg > 0 ? 1 : 0.2 }} />
                    <span className="text-[11px] text-ink/60">{fmtMonth(m.month)}</span>
                  </div>
                ))}
              </div>
            </section>

            {/* entries */}
            <section className={`${panel} p-4 sm:p-5`} aria-labelledby="entries">
              <h2 id="entries" className="font-serif text-xl text-forest">
                Every handover
              </h2>
              {w.entries.length === 0 ? (
                <p className="mt-3 rounded-xl bg-sage-50 p-5 text-center text-sm text-ink/60">
                  Nothing yet.{' '}
                  <Link to="/dashboard/request-collection" className="font-semibold text-forest hover:underline">
                    Schedule your first pickup
                  </Link>
                </p>
              ) : (
                <ul className="mt-3 divide-y divide-ink/[0.07]">
                  {w.entries.map((e) => {
                    const row = (
                      <>
                        <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full" style={{ background: `${categoryColor(e.category?.slug)}22`, color: categoryColor(e.category?.slug) }}>
                          <DIcon name="recycle" className="h-5 w-5" />
                        </span>
                        <div className="min-w-0 flex-1">
                          <p className="truncate text-sm font-medium text-ink">{[e.category?.name, e.item].filter(Boolean).join(' · ') || 'Waste'}</p>
                          <p className="text-xs text-ink/55">
                            {fmtDate(e.date)} · {e.type === 'collection' ? 'Pickup' : e.type?.replace('_', ' ')}
                          </p>
                        </div>
                        <span className="shrink-0 font-semibold tabular-nums text-forest">
                          {e.quantity} {e.unit}
                        </span>
                      </>
                    )
                    return (
                      <li key={e.id}>
                        {e.collection_request_id ? (
                          <Link to={`/dashboard/collections/${e.collection_request_id}`} className="flex items-center gap-3 rounded-lg py-3 transition hover:bg-sage-50">
                            {row}
                          </Link>
                        ) : (
                          <div className="flex items-center gap-3 py-3">{row}</div>
                        )}
                      </li>
                    )
                  })}
                </ul>
              )}
              {result.meta?.pagination?.last_page > 1 && (
                <div className="mt-3">
                  <Pager pagination={result.meta.pagination} onPage={setPage} />
                </div>
              )}
            </section>
          </div>
        </div>
      )}
    </DashboardShell>
  )
}
