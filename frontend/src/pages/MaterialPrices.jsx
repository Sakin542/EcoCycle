import { useEffect, useMemo, useRef, useState } from 'react'
import { isDemoMode, listWasteCategories, materialPriceEstimate, materialPriceHistory, materialPrices, publicCenters } from '../api'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { Empty, Loading, SampleTag, TrendBadge, bdt, firstError, fmtDate, inputCls, labelCls } from '../components/wastebank/bankKit'
import { useLiveVersion } from '../live'

// Grade colours, fixed order (never cycled), checked with the dataviz palette validator:
// all checks pass; the gold is under 3:1 contrast, so every line also has an end label, a
// legend and a table view.
const GRADE_COLOURS = { A: '#2F8A45', B: '#C9970F', C: '#2E9BD6' }
const GRADES = ['A', 'B', 'C']

/** /dashboard/material-prices (STEP 19): today's prices, a 30-day chart and a value calculator. Live. */
export default function MaterialPrices() {
  const live = useLiveVersion(['material-prices'], { staff: true })
  const [categories, setCategories] = useState([])
  const [centers, setCenters] = useState([])
  const [f, setF] = useState({ waste_category_id: '', recycling_center_id: '' })
  const [today, setToday] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (isDemoMode) return
    listWasteCategories({ per_page: 50 }).then((r) => setCategories(r.data ?? [])).catch(() => {})
    publicCenters({ per_page: 100 }).then((r) => setCenters(r.data ?? [])).catch(() => {})
  }, [])
  useEffect(() => {
    if (isDemoMode) return undefined
    let on = true
    materialPrices({ waste_category_id: f.waste_category_id || undefined, recycling_center_id: f.recycling_center_id || undefined })
      .then((r) => on && (setToday(r), setError('')))
      .catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [f, live])

  const chartCategory = f.waste_category_id || today?.prices?.[0]?.category?.id || ''

  return (
    <DashboardShell active="Material Prices">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Material prices</h1>
        <p className="mt-1 text-sm text-ink/70">What recycling centers pay per kg today, by material and grade, in taka (৳). {today && <>Prices for {fmtDate(today.date)}.</>}</p>
      </div>
      {isDemoMode ? <p className={`${panel} p-6 text-sm`}>Prices need the EcoCycle API.</p> : (
        <>
          <div className="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:max-w-2xl">
            <label className={labelCls}>Material
              <select value={f.waste_category_id} onChange={(e) => setF({ ...f, waste_category_id: e.target.value })} className={inputCls}>
                <option value="">All materials</option>
                {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
            </label>
            <label className={labelCls}>Recycling center
              <select value={f.recycling_center_id} onChange={(e) => setF({ ...f, recycling_center_id: e.target.value })} className={inputCls}>
                <option value="">Every center</option>
                {centers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
            </label>
          </div>
          {error ? <FormError message={error} /> : !today ? <Loading /> : (
            <div className="grid grid-cols-1 gap-5 xl:grid-cols-5">
              <section className={`${panel} p-5 xl:col-span-3`} aria-label="Today's prices">
                <h2 className="mb-3 font-serif text-2xl text-forest">Today</h2>
                {today.prices.length === 0 ? <Empty title="No prices yet">An admin has not set prices for this choice.</Empty> : (
                  <div className="overflow-x-auto">
                    <table className="w-full min-w-[560px] text-left text-sm">
                      <thead className="text-xs text-ink/60"><tr><th className="py-2">Material</th><th>For</th><th>Grade</th><th className="text-right">Price / kg</th><th className="pl-3">Change</th><th>Since</th></tr></thead>
                      <tbody className="divide-y divide-ink/[0.06]">
                        {today.prices.map((p) => (
                          <tr key={p.id}>
                            <td className="py-2.5">{p.category?.name}{p.item && <span className="text-ink/60"> · {p.item.name}</span>}{p.is_sample && <SampleTag />}</td>
                            <td className="text-ink/70">{p.center?.name ?? 'Every center'}</td>
                            <td><span className="inline-flex items-center gap-1.5"><span aria-hidden="true" className="h-2.5 w-2.5 rounded-full" style={{ background: GRADE_COLOURS[p.grade] }} />Grade {p.grade}</span></td>
                            <td className="text-right font-semibold">{bdt(p.price_per_kg)}</td>
                            <td className="pl-3"><TrendBadge status={p.trend} />{p.yesterday_price && p.trend !== 'same' && <span className="ml-1 text-xs text-ink/55">was {bdt(p.yesterday_price)}</span>}</td>
                            <td className="text-xs text-ink/60">{fmtDate(p.last_change)}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </section>
              <Calculator categories={categories} centers={centers} defaults={f} />
              <PriceHistory categoryId={chartCategory} centerId={f.recycling_center_id} categories={categories} live={live} />
            </div>
          )}
        </>
      )}
    </DashboardShell>
  )
}

function Calculator({ categories, centers, defaults }) {
  const [c, setC] = useState({ waste_category_id: '', recycling_center_id: '', grade: 'B', weight_kg: '' })
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  useEffect(() => setC((x) => ({ ...x, waste_category_id: defaults.waste_category_id || x.waste_category_id, recycling_center_id: defaults.recycling_center_id })), [defaults])

  useEffect(() => {
    if (!c.waste_category_id || !/^\d{1,6}(\.\d{1,2})?$/.test(c.weight_kg)) {
      setRes(null)
      return undefined
    }
    let on = true
    const t = setTimeout(() => {
      materialPriceEstimate({ ...c, recycling_center_id: c.recycling_center_id || undefined })
        .then((r) => on && (setRes(r), setError('')))
        .catch((e) => on && setError(firstError(e)))
    }, 300)
    return () => {
      on = false
      clearTimeout(t)
    }
  }, [c])

  return (
    <section className={`${panel} p-5 xl:col-span-2`} aria-label="Calculator">
      <h2 className="font-serif text-2xl text-forest">Calculator</h2>
      <div className="mt-3 grid grid-cols-2 gap-3">
        <label className={`${labelCls} col-span-2`}>Material
          <select value={c.waste_category_id} onChange={(e) => setC({ ...c, waste_category_id: e.target.value })} className={inputCls}>
            <option value="">Choose…</option>
            {categories.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
          </select>
        </label>
        <label className={labelCls}>Grade
          <select value={c.grade} onChange={(e) => setC({ ...c, grade: e.target.value })} className={inputCls}>{GRADES.map((g) => <option key={g} value={g}>Grade {g}</option>)}</select>
        </label>
        <label className={labelCls}>Weight (kg)
          <input inputMode="decimal" value={c.weight_kg} onChange={(e) => setC({ ...c, weight_kg: e.target.value })} placeholder="1.5" className={inputCls} />
        </label>
        <label className={`${labelCls} col-span-2`}>Center
          <select value={c.recycling_center_id} onChange={(e) => setC({ ...c, recycling_center_id: e.target.value })} className={inputCls}>
            <option value="">Every center</option>
            {centers.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
          </select>
        </label>
      </div>
      <div className="mt-4 rounded-xl bg-sage-50 p-4 ring-1 ring-forest/10" aria-live="polite">
        {error ? <p className="text-sm text-red-700">{error}</p> : !res ? <p className="text-sm text-ink/60">Choose a material and type a weight.</p> : res.value ? (
          <>
            <p className="font-serif text-3xl text-forest">{bdt(res.value)}</p>
            <p className="text-xs text-ink/60">{res.weight_kg} kg × {bdt(res.price_per_kg)}</p>
          </>
        ) : <p className="text-sm text-ink/70">No price is set for this grade yet.</p>}
        <p className="mt-2 text-xs font-semibold text-[#7A4A05]">Estimate. The final value depends on weight and grade at the center.</p>
      </div>
    </section>
  )
}

function PriceHistory({ categoryId, centerId, categories, live }) {
  const [days, setDays] = useState(null)
  const [table, setTable] = useState(false)
  useEffect(() => {
    if (!categoryId) return undefined
    let on = true
    materialPriceHistory({ waste_category_id: categoryId, recycling_center_id: centerId || undefined })
      .then((r) => on && setDays(r.days))
      .catch(() => on && setDays([]))
    return () => {
      on = false
    }
  }, [categoryId, centerId, live])
  const name = categories.find((c) => String(c.id) === String(categoryId))?.name ?? 'Material'
  const has = days?.some((d) => GRADES.some((g) => d[g] != null))

  return (
    <section className={`${panel} p-5 xl:col-span-5`} aria-label="Last 30 days">
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 className="font-serif text-2xl text-forest">{name}: last 30 days</h2>
        <div className="flex items-center gap-4">
          <ul className="flex gap-3 text-xs" aria-label="Legend">
            {GRADES.map((g) => <li key={g} className="flex items-center gap-1.5"><span aria-hidden="true" className="h-0.5 w-4" style={{ background: GRADE_COLOURS[g] }} />Grade {g}</li>)}
          </ul>
          <button onClick={() => setTable((t) => !t)} className="btn-outline px-3 py-1 text-xs">{table ? 'Show chart' : 'Show table'}</button>
        </div>
      </div>
      {!categoryId ? <p className="text-sm text-ink/60">Choose a material.</p> : !days ? <Loading h="h-56" /> : !has ? <p className="text-sm text-ink/60">No prices in the last 30 days.</p> : table ? (
        <div className="max-h-72 overflow-auto">
          <table className="w-full text-sm"><thead className="sticky top-0 bg-[#FBFAF5] text-xs text-ink/60"><tr><th className="py-1 text-left">Date</th>{GRADES.map((g) => <th key={g} className="text-right">Grade {g}</th>)}</tr></thead>
            <tbody>{[...days].reverse().map((d) => <tr key={d.date} className="border-t border-ink/[0.05]"><td className="py-1">{fmtDate(d.date)}</td>{GRADES.map((g) => <td key={g} className="text-right">{d[g] ? bdt(d[g]) : '–'}</td>)}</tr>)}</tbody>
          </table>
        </div>
      ) : <LineChart days={days} />}
    </section>
  )
}

/** Three step lines (a price holds until the next one), shared y axis from 0, crosshair tooltip. */
function LineChart({ days }) {
  const ref = useRef(null)
  const [hover, setHover] = useState(null)
  const W = 720
  const H = 240
  const pad = { l: 48, r: 70, t: 12, b: 28 }
  const max = useMemo(() => {
    let m = 0
    days.forEach((d) => GRADES.forEach((g) => d[g] && (m = Math.max(m, Number(d[g]))))) // chart scale only, never money maths
    const step = m > 50 ? 20 : m > 20 ? 10 : 5
    return Math.ceil((m * 1.1) / step) * step || 10
  }, [days])
  const x = (i) => pad.l + (i * (W - pad.l - pad.r)) / Math.max(1, days.length - 1)
  const y = (v) => pad.t + (H - pad.t - pad.b) * (1 - Number(v) / max)
  const ticks = [0, max / 2, max]
  const path = (g) => {
    let d = ''
    let prev = null
    days.forEach((row, i) => {
      if (row[g] == null) {
        prev = null
        return
      }
      d += prev == null ? `M${x(i)},${y(row[g])}` : `H${x(i)}V${y(row[g])}`
      prev = row[g]
    })
    return d
  }
  const last = (g) => {
    for (let i = days.length - 1; i >= 0; i--) if (days[i][g] != null) return [i, days[i][g]]
    return null
  }
  const onMove = (e) => {
    const r = ref.current.getBoundingClientRect()
    const px = ((e.clientX - r.left) / r.width) * W
    const i = Math.round(((px - pad.l) / (W - pad.l - pad.r)) * (days.length - 1))
    setHover(i >= 0 && i < days.length ? i : null)
  }
  // keep end labels apart (at least 12 px)
  const ends = GRADES.map((g) => ({ g, e: last(g) })).filter((o) => o.e).map((o) => ({ ...o, y: y(o.e[1]) })).sort((a, b) => a.y - b.y)
  ends.forEach((o, i) => i > 0 && o.y - ends[i - 1].y < 12 && (o.y = ends[i - 1].y + 12))

  return (
    <div className="relative">
      <svg ref={ref} viewBox={`0 0 ${W} ${H}`} className="w-full" role="img" aria-label="Price per kg for grades A, B and C over the last 30 days" onMouseMove={onMove} onMouseLeave={() => setHover(null)}>
        {ticks.map((t) => (
          <g key={t}><line x1={pad.l} x2={W - pad.r} y1={y(t)} y2={y(t)} stroke="#1f2937" strokeOpacity="0.08" /><text x={pad.l - 6} y={y(t) + 4} textAnchor="end" fontSize="11" fill="#6b7280">৳{t}</text></g>
        ))}
        {[0, Math.floor(days.length / 2), days.length - 1].map((i) => (
          <text key={i} x={x(i)} y={H - 8} textAnchor={i === 0 ? 'start' : i === days.length - 1 ? 'end' : 'middle'} fontSize="11" fill="#6b7280">{fmtDate(days[i].date)}</text>
        ))}
        {GRADES.map((g) => <path key={g} d={path(g)} fill="none" stroke={GRADE_COLOURS[g]} strokeWidth="2" strokeLinejoin="round" />)}
        {ends.map((o) => (
          <g key={o.g}>
            <circle cx={x(o.e[0])} cy={y(o.e[1])} r="4" fill={GRADE_COLOURS[o.g]} stroke="#FBFAF5" strokeWidth="2" />
            <text x={x(o.e[0]) + 8} y={o.y + 4} fontSize="11" fill="#1f2937">{o.g} · ৳{o.e[1]}</text>
          </g>
        ))}
        {hover != null && <line x1={x(hover)} x2={x(hover)} y1={pad.t} y2={H - pad.b} stroke="#1f2937" strokeOpacity="0.35" strokeDasharray="3 3" />}
        {hover != null && GRADES.map((g) => days[hover][g] != null && <circle key={g} cx={x(hover)} cy={y(days[hover][g])} r="4" fill={GRADE_COLOURS[g]} stroke="#FBFAF5" strokeWidth="2" />)}
      </svg>
      {hover != null && (
        <div className="pointer-events-none absolute top-2 rounded-lg bg-white px-3 py-2 text-xs shadow-lg ring-1 ring-ink/10" style={{ left: `min(calc(${(x(hover) / W) * 100}% + 12px), calc(100% - 150px))` }}>
          <p className="font-semibold">{fmtDate(days[hover].date)}</p>
          {GRADES.map((g) => <p key={g} className="flex items-center gap-1.5"><span aria-hidden="true" className="h-2 w-2 rounded-full" style={{ background: GRADE_COLOURS[g] }} />Grade {g}: {days[hover][g] ? bdt(days[hover][g]) : 'no price'}</p>)}
        </div>
      )}
    </div>
  )
}
