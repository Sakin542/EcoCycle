import { useEffect, useMemo, useState } from 'react'
import { isDemoMode, myWaste } from '../../api'
import { categoryColor } from './wasteColors'
import DIcon from './DashIcons'

const PLOT_H = 180 // px

const fmtDay = (d) => d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })

/** Round the y-axis ceiling up to a tidy number (5, 10, 20, 25, 50, ...). */
function niceMax(v) {
  if (v <= 5) return 5
  const p = 10 ** Math.floor(Math.log10(v))
  return [1, 2, 2.5, 5, 10].map((m) => m * p).find((m) => m >= v)
}

/**
 * The user's own waste per day, stacked by category (GET /my-waste).
 * `data` can be passed in (the My waste page already has it); otherwise the chart loads it.
 */
export default function WasteChart({ title = 'Waste Collection Overview', ranges = [7, 14], data: given = null, days: givenDays, onDays }) {
  const [ownDays, setOwnDays] = useState(ranges[0])
  const days = givenDays ?? ownDays
  const setDays = onDays ?? setOwnDays
  const [loaded, setLoaded] = useState(null)
  const [asTable, setAsTable] = useState(false)

  useEffect(() => {
    if (given || isDemoMode) return
    let live = true
    myWaste({ days, per_page: 1 }).then(({ data }) => live && setLoaded(data.daily)).catch(() => live && setLoaded([]))
    return () => {
      live = false
    }
  }, [days, given])

  const daily = given ?? loaded
  const { data, categories, MAX, TICKS } = useMemo(() => {
    const rows = daily ?? []
    const keys = [...new Set(rows.flatMap((r) => Object.keys(r.by_category || {})))]
    const categories = keys.map((key) => ({ key, label: key.replace(/-/g, ' ').replace(/^\w/, (c) => c.toUpperCase()), color: categoryColor(key) }))
    const data = rows.map((r) => ({ date: new Date(`${r.date}T00:00:00`), ...Object.fromEntries(keys.map((k) => [k, Number(r.by_category?.[k] ?? 0)])) }))
    const top = Math.max(0, ...data.map((d) => keys.reduce((s, k) => s + d[k], 0)))
    const MAX = niceMax(top)
    return { data, categories, MAX, TICKS: [1, 0.75, 0.5, 0.25, 0].map((f) => +(MAX * f).toFixed(1)) }
  }, [daily])
  const total = (d) => categories.reduce((s, c) => s + d[c.key], 0)
  const empty = daily && data.every((d) => total(d) === 0)

  return (
    <div>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="flex items-center gap-3 font-serif text-[20px] text-forest 2xl:text-[22px]">
          <DIcon name="leaf" className="h-6 w-6 text-[#4E9A5B]" />
          {title}
        </h2>
        <div className="flex items-center gap-1">
          <button
            onClick={() => setAsTable((t) => !t)}
            className={`rounded-lg p-1.5 transition hover:bg-sage-100 ${asTable ? 'bg-sage-100 text-forest' : 'text-ink/50'}`}
            aria-pressed={asTable}
            aria-label={asTable ? 'Show chart' : 'Show as table'}
            title={asTable ? 'Show chart' : 'Show as table'}
          >
            <DIcon name="table" className="h-4 w-4" />
          </button>
          <label className="relative">
            <span className="sr-only">Time range</span>
            <select
              value={days}
              onChange={(e) => setDays(+e.target.value)}
              className="cursor-pointer appearance-none rounded-lg bg-transparent py-1 pl-2 pr-6 text-xs font-medium text-forest hover:bg-sage-100 focus:outline-none focus:ring-2 focus:ring-leaf/30"
            >
              {ranges.map((r) => (
                <option key={r} value={r}>
                  Last {r} Days
                </option>
              ))}
            </select>
            <DIcon name="chevron" className="pointer-events-none absolute right-1 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-forest" />
          </label>
        </div>
      </div>

      {daily === null ? (
        <div className="mt-5 animate-pulse rounded-lg bg-ink/[0.04]" style={{ height: PLOT_H + 24 }} />
      ) : empty ? (
        <p className="mt-5 grid place-items-center rounded-lg bg-sage-50 p-6 text-center text-sm text-ink/60" style={{ minHeight: PLOT_H }}>
          No waste collected in the last {days} days. Schedule a pickup to see it here.
        </p>
      ) : asTable ? (
        <div className="mt-4 max-h-[260px] overflow-auto rounded-lg ring-1 ring-ink/10">
          <table className="w-full text-left text-xs">
            <thead className="sticky top-0 bg-sage-100 text-ink/70">
              <tr>
                <th className="px-2 py-2 font-semibold">Date</th>
                {categories.map((c) => (
                  <th key={c.key} className="px-2 py-2 text-right font-semibold">
                    {c.label}
                  </th>
                ))}
                <th className="px-2 py-2 text-right font-semibold">Total</th>
              </tr>
            </thead>
            <tbody className="tabular-nums">
              {data.map((d) => (
                <tr key={+d.date} className="border-t border-ink/5">
                  <td className="px-2 py-1.5">{fmtDay(d.date)}</td>
                  {categories.map((c) => (
                    <td key={c.key} className="px-2 py-1.5 text-right">
                      {d[c.key] ? d[c.key] : '–'}
                    </td>
                  ))}
                  <td className="px-2 py-1.5 text-right font-semibold">{total(d).toFixed(1)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : (
        <div className="mt-5 flex gap-2">
          {/* y axis */}
          <div className="relative w-9 shrink-0 text-right text-[11px] text-ink/55" style={{ height: PLOT_H }}>
            {TICKS.map((t) => (
              <span key={t} className="absolute right-0 -translate-y-1/2 tabular-nums" style={{ top: `${(1 - t / MAX) * 100}%` }}>
                {t}kg
              </span>
            ))}
          </div>

          <div className="relative flex-1">
            {/* recessive grid */}
            <div className="pointer-events-none absolute inset-x-0 top-0" style={{ height: PLOT_H }} aria-hidden="true">
              {TICKS.map((t) => (
                <div key={t} className={`absolute inset-x-0 border-t ${t === 0 ? 'border-ink/30' : 'border-ink/[0.07]'}`} style={{ top: `${(1 - t / MAX) * 100}%` }} />
              ))}
            </div>

            <div className="relative flex items-end justify-around gap-1" style={{ height: PLOT_H }} role="list" aria-label="Waste collected per day">
              {data.map((d, i) => {
                const sum = total(d)
                return (
                  <div
                    key={+d.date}
                    role="listitem"
                    tabIndex={0}
                    className="group relative flex h-full flex-1 cursor-default items-end justify-center focus:outline-none"
                    aria-label={`${fmtDay(d.date)}: ${sum.toFixed(1)} kg total`}
                  >
                    {/* the bar: stacked segments, 2px surface gaps, rounded data-end */}
                    <div
                      className="dash-bar flex w-full max-w-[34px] flex-col-reverse gap-[2px] overflow-hidden rounded-t-[4px] transition group-hover:brightness-110 group-focus-visible:ring-2 group-focus-visible:ring-forest"
                      style={{ height: `${(sum / MAX) * 100}%`, animationDelay: `${0.15 + i * 0.06}s` }}
                    >
                      {categories.map((c) => (
                        <div key={c.key} style={{ flexGrow: d[c.key], background: c.color }} />
                      ))}
                    </div>

                    {/* tooltip: centred, but kept inside the chart at both ends */}
                    <div className={`pointer-events-none absolute bottom-full z-10 mb-2 w-40 scale-95 ${i < 2 ? 'left-0' : i >= data.length - 2 ? 'right-0' : ''} rounded-lg bg-white p-2.5 text-xs opacity-0 shadow-xl ring-1 ring-ink/10 transition group-hover:scale-100 group-hover:opacity-100 group-focus:scale-100 group-focus:opacity-100`}>
                      <p className="mb-1.5 font-semibold text-ink">{fmtDay(d.date)}</p>
                      {[...categories].reverse().map((c) => (
                        <p key={c.key} className="flex items-center justify-between gap-2 text-ink/70">
                          <span className="flex items-center gap-1.5">
                            <span className="h-2 w-2 rounded-full" style={{ background: c.color }} />
                            {c.label}
                          </span>
                          <span className="tabular-nums text-ink">{d[c.key]} kg</span>
                        </p>
                      ))}
                      <p className="mt-1.5 flex justify-between border-t border-ink/10 pt-1.5 font-semibold text-ink">
                        Total <span className="tabular-nums">{sum.toFixed(1)} kg</span>
                      </p>
                    </div>
                  </div>
                )
              })}
            </div>

            {/* x axis */}
            <div className="mt-2 flex justify-around gap-1 text-[11px] text-ink/60">
              {data.map((d, i) => (
                <span key={+d.date} className="flex-1 text-center">
                  {(days > 7 && i % Math.ceil(days / 7)) || (days > 14 && i % 4) ? '' : fmtDay(d.date)}
                </span>
              ))}
            </div>
          </div>
        </div>
      )}

      {/* legend */}
      {categories.length > 0 && !empty && (
      <ul className="mt-4 flex flex-wrap gap-x-5 gap-y-1.5 text-xs text-ink/75">
        {categories.map((c) => (
          <li key={c.key} className="flex items-center gap-1.5">
            <span className="h-2.5 w-2.5 rounded-full" style={{ background: c.color }} />
            {c.label}
          </li>
        ))}
      </ul>
      )}
    </div>
  )
}
