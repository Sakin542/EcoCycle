import { useEffect, useState } from 'react'
import { listWasteCategories, myCenters, myPriceSuggestions, suggestPrice } from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { hasPermission } from '../components/waste/catalogue'
import { useToast } from '../components/ui/Toast'
import { Loading, MONEY_RE, PriceBadge, bdt, firstError, fmtDate, inputCls, labelCls, useBusy, useVersion } from '../components/wastebank/bankKit'
import { useLiveVersion } from '../live'

/** /manage/price-suggestions (STEP 19), material-prices.suggest: suggest a price for your own center; an admin decides. */
export default function CenterPriceSuggestions() {
  const { user } = useAuth()
  const toast = useToast()
  const [live, changed] = useVersion(useLiveVersion(['material-prices'], { staff: true }))
  const allowed = hasPermission(user, 'material-prices.suggest')
  const [centers, setCenters] = useState([])
  const [categories, setCategories] = useState([])
  const [list, setList] = useState(null)
  const [error, setError] = useState('')
  const [errors, setErrors] = useState({})
  const [f, setF] = useState({ recycling_center_id: '', waste_category_id: '', grade: 'A', price_per_kg: '', starts_on: '', note: '' })
  const [busy, run] = useBusy()
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value })

  useEffect(() => {
    if (!allowed) return
    myCenters().then((r) => {
      const own = Array.isArray(r) ? r : r?.data ?? []
      setCenters(own)
      if (own[0]) setF((x) => ({ ...x, recycling_center_id: x.recycling_center_id || String(own[0].id) }))
    }).catch(() => {})
    listWasteCategories({ per_page: 50 }).then((r) => setCategories(r.data ?? [])).catch(() => {})
  }, [allowed])
  useEffect(() => {
    if (!allowed) return undefined
    let on = true
    myPriceSuggestions().then((r) => on && (setList(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [allowed, live])

  const submit = (e) => {
    e.preventDefault()
    const err = {}
    if (!f.recycling_center_id) err.recycling_center_id = 'Choose your center.'
    if (!f.waste_category_id) err.waste_category_id = 'Choose a material.'
    if (!MONEY_RE.test(f.price_per_kg)) err.price_per_kg = 'Enter the price per kg, for example 24.50.'
    if (!f.starts_on) err.starts_on = 'Choose the start date.'
    setErrors(err)
    if (Object.keys(err).length) return
    run(() => suggestPrice({ ...f, recycling_center_id: Number(f.recycling_center_id), waste_category_id: Number(f.waste_category_id), note: f.note || null })
      .then(() => (toast('Suggestion sent to the admins.'), setF({ ...f, price_per_kg: '', note: '' }), changed()))
      .catch((x) => (setErrors(x.fields || {}), toast(firstError(x), 'error'))))
  }

  if (!allowed) return <DashboardShell active="Price Suggestions"><p className={`${panel} p-6 text-sm`}>Only recycling center managers suggest prices.</p></DashboardShell>

  return (
    <DashboardShell active="Price Suggestions">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Price suggestions</h1>
        <p className="mt-1 text-sm text-ink/70">Suggest what your center pays per kg. Nothing changes until an admin approves it.</p>
      </div>
      <div className="grid grid-cols-1 gap-5 lg:grid-cols-5">
        <form onSubmit={submit} className={`${panel} space-y-3 p-5 lg:col-span-2`} noValidate>
          <label className={labelCls}>Your center
            <select value={f.recycling_center_id} onChange={set('recycling_center_id')} className={inputCls}>{centers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select>
            {errors.recycling_center_id && <span className="text-xs text-red-700">{errors.recycling_center_id}</span>}
          </label>
          <label className={labelCls}>Material
            <select value={f.waste_category_id} onChange={set('waste_category_id')} className={inputCls}><option value="">Choose…</option>{categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select>
            {errors.waste_category_id && <span className="text-xs text-red-700">{errors.waste_category_id}</span>}
          </label>
          <div className="grid grid-cols-2 gap-3">
            <label className={labelCls}>Grade<select value={f.grade} onChange={set('grade')} className={inputCls}><option>A</option><option>B</option><option>C</option></select></label>
            <label className={labelCls}>Price per kg (৳)
              <input inputMode="decimal" value={f.price_per_kg} onChange={set('price_per_kg')} className={inputCls} />
              {errors.price_per_kg && <span className="text-xs text-red-700">{errors.price_per_kg}</span>}
            </label>
          </div>
          <label className={labelCls}>Starts on
            <input type="date" value={f.starts_on} onChange={set('starts_on')} className={inputCls} />
            {errors.starts_on && <span className="text-xs text-red-700">{errors.starts_on}</span>}
          </label>
          <label className={labelCls}>Note (optional)<input value={f.note} onChange={set('note')} maxLength={255} className={inputCls} /></label>
          <button disabled={busy} className="btn-primary w-full py-2.5 text-sm disabled:opacity-50">{busy ? 'Sending…' : 'Send suggestion'}</button>
        </form>
        <section className={`${panel} p-5 lg:col-span-3`} aria-label="Your suggestions">
          <h2 className="mb-3 font-serif text-2xl text-forest">Your suggestions</h2>
          {error ? <FormError message={error} /> : !list ? <Loading /> : list.length === 0 ? <p className="text-sm text-ink/65">No suggestions yet.</p> : (
            <ul className="divide-y divide-ink/[0.06]">
              {list.map((p) => (
                <li key={p.id} className="flex flex-wrap items-center justify-between gap-2 py-3">
                  <div>
                    <p className="font-semibold">{p.category?.name} · grade {p.grade} · {bdt(p.price_per_kg)}/kg</p>
                    <p className="text-xs text-ink/55">{p.center?.name} · from {fmtDate(p.starts_on)}{p.note ? ` · ${p.note}` : ''}</p>
                  </div>
                  <PriceBadge status={p.status} />
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>
    </DashboardShell>
  )
}
