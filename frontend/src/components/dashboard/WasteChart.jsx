import { useMemo, useState } from 'react'
import { categories, fmtDay, wasteSeries } from '../../data/dashboard'
import DIcon from './DashIcons'

const MAX = 20 // kg, y-axis ceiling
const TICKS = [20, 15, 10, 5, 0]
const PLOT_H = 180 // px

const total = (d) => categories.reduce((s, c) => s + d[c.key], 0)

export default function WasteChart() {
  const [days, setDays] = useState(7)
  const [asTable, setAsTable] = useState(false)
  const data = useMemo(() => wasteSeries(days), [days])

  return (
    <div>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="flex items-center gap-3 font-serif text-[20px] text-forest 2xl:text-[22px]">
          <DIcon name="leaf" className="h-6 w-6 text-[#4E9A5B]" />
          Waste Collection Overview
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
              <option value={7}>Last 7 Days</option>
              <option value={14}>Last 14 Days</option>
            </select>
            <DIcon name="chevron" className="pointer-events-none absolute right-1 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-forest" />
          </label>
        </div>
      </div>

      {asTable ? (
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
                      {d[c.key]}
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

                    {/* tooltip */}
                    <div className="pointer-events-none absolute bottom-full z-10 mb-2 w-40 scale-95 rounded-lg bg-white p-2.5 text-xs opacity-0 shadow-xl ring-1 ring-ink/10 transition group-hover:scale-100 group-hover:opacity-100 group-focus:scale-100 group-focus:opacity-100">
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
                  {days > 7 && i % 2 ? '' : fmtDay(d.date)}
                </span>
              ))}
            </div>
          </div>
        </div>
      )}

      {/* legend */}
      <ul className="mt-4 flex flex-wrap gap-x-5 gap-y-1.5 text-xs text-ink/75">
        {categories.map((c) => (
          <li key={c.key} className="flex items-center gap-1.5">
            <span className="h-2.5 w-2.5 rounded-full" style={{ background: c.color }} />
            {c.label}
          </li>
        ))}
      </ul>
    </div>
  )
}
