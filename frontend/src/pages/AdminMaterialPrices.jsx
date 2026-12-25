import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import {
  adminApprovePrice, adminCancelPrice, adminCreatePrice, adminImportPrices, adminPriceSuggestions, adminPrices, adminPricesFromEstimates, adminRejectPrice,
  listWasteCategories, publicCenters,
} from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { hasPermission } from '../components/waste/catalogue'
import { ActionDialog, Loading, MONEY_RE, PriceBadge, SampleTag, Tabs, bdt, firstError, fmtDate, inputCls, labelCls, useBusy, useNotify, useVersion } from '../components/wastebank/bankKit'
import { useLiveVersion } from '../live'
import { Pager } from './WasteCategories'

/**
 * /admin/material-prices (STEP 19), material-prices.manage: every price, add one (a change of more
 * than 50 % asks to confirm), import a CSV (preview, errors by line, then all or nothing), approve
 * or reject center suggestions, cancel a future price, and draft prices from the waste guide once.
 */
export default function AdminMaterialPrices() {
  const { user } = useAuth()
  const allowed = hasPermission(user, 'material-prices.manage')
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') || 'prices'
  const [live, changed] = useVersion(useLiveVersion(['material-prices'], { staff: true }))
  const [categories, setCategories] = useState([])
  const [centers, setCenters] = useState([])
  const [waiting, setWaiting] = useState(0)

  useEffect(() => {
    if (!allowed) return
    listWasteCategories({ per_page: 50 }).then((r) => setCategories(r.data ?? [])).catch(() => {})
    publicCenters({ per_page: 100 }).then((r) => setCenters(r.data ?? [])).catch(() => {})
  }, [allowed])
  useEffect(() => {
    if (allowed) adminPriceSuggestions().then((r) => setWaiting(r.length)).catch(() => {})
  }, [allowed, live])

  if (!allowed) return <DashboardShell active="Material Prices Admin"><p className={`${panel} p-6 text-sm`}>You do not have access to price management.</p></DashboardShell>

  return (
    <DashboardShell active="Material Prices Admin">
      <div className="mb-6">
        <h1 className="font-serif text-4xl text-forest">Material prices</h1>
        <p className="mt-1 text-sm text-ink/70">Prices per kg (৳) that pay waste bank deposits. A new price closes the old one the day before. Used prices never change.</p>
      </div>
      <Tabs tabs={[['prices', 'Prices'], ['add', 'Add a price'], ['import', 'Import CSV'], ['suggestions', 'Suggestions', waiting]]} value={tab} onChange={(t) => setParams(t === 'prices' ? {} : { tab: t })} />
      {tab === 'prices' && <PriceList categories={categories} centers={centers} live={live} onChanged={changed} />}
      {tab === 'add' && <AddPrice categories={categories} centers={centers} onChanged={changed} />}
      {tab === 'import' && <ImportPrices onChanged={changed} />}
      {tab === 'suggestions' && <Suggestions live={live} onChanged={changed} />}
    </DashboardShell>
  )
}

function PriceList({ categories, centers, live, onChanged }) {
  const toast = useNotify(onChanged)
  const [f, setF] = useState({ status: '', waste_category_id: '', recycling_center_id: '', current: '' })
  const [page, setPage] = useState(1)
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [cancel, setCancel] = useState(null)
  const [busy, run] = useBusy()

  useEffect(() => setPage(1), [f])
  useEffect(() => {
    let on = true
    adminPrices({ ...Object.fromEntries(Object.entries(f).filter(([, v]) => v)), page, per_page: 25 })
      .then((r) => on && (setRes(r), setError('')))
      .catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [f, page, live])

  return (
    <section className={`${panel} p-5`}>
      <div className="mb-4 flex flex-wrap items-end gap-3">
        <label className="text-xs">Status<select value={f.status} onChange={(e) => setF({ ...f, status: e.target.value })} className={inputCls}><option value="">All</option><option value="active">Active</option><option value="suggested">Waiting</option><option value="rejected">Rejected</option><option value="cancelled">Cancelled</option></select></label>
        <label className="text-xs">Material<select value={f.waste_category_id} onChange={(e) => setF({ ...f, waste_category_id: e.target.value })} className={inputCls}><option value="">All</option>{categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select></label>
        <label className="text-xs">Center<select value={f.recycling_center_id} onChange={(e) => setF({ ...f, recycling_center_id: e.target.value })} className={inputCls}><option value="">All</option>{centers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select></label>
        <label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={!!f.current} onChange={(e) => setF({ ...f, current: e.target.checked ? '1' : '' })} />Valid today only</label>
        <button disabled={busy} onClick={() => run(() => adminPricesFromEstimates().then((r) => toast(`${r.created} draft price(s) made from the waste guide; ${r.skipped} skipped. Check them under Suggestions.`)).catch((e) => toast(firstError(e), 'error')))}
          className="btn-outline ml-auto px-3 py-2 text-xs disabled:opacity-50" title="Once: waste guide estimates become drafts that you must check and approve">Draft from waste guide</button>
      </div>
      {error ? <FormError message={error} /> : !res ? <Loading /> : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[820px] text-left text-sm">
            <thead className="text-xs text-ink/60"><tr><th className="py-2">Material</th><th>Center</th><th>Grade</th><th className="text-right">Price / kg</th><th className="pl-3">Valid</th><th>Status</th><th>By</th><th /></tr></thead>
            <tbody className="divide-y divide-ink/[0.06]">
              {res.data.map((p) => (
                <tr key={p.id}>
                  <td className="py-2.5">{p.category?.name}{p.item && <span className="text-ink/60"> · {p.item.name}</span>}{p.is_sample && <SampleTag />}</td>
                  <td className="text-ink/70">{p.center?.name ?? 'Every center'}</td>
                  <td>{p.grade}</td>
                  <td className="text-right font-semibold">{bdt(p.price_per_kg)}</td>
                  <td className="pl-3 text-xs">{fmtDate(p.starts_on)} → {p.ends_on ? fmtDate(p.ends_on) : 'open'}{p.is_current && <span className="ml-1 font-semibold text-[#1F5C2E]">· today</span>}</td>
                  <td><PriceBadge status={p.status} />{p.used && <span className="ml-1 text-[10px] text-ink/55">used</span>}</td>
                  <td className="text-xs text-ink/60">{p.created_by?.name}</td>
                  <td>{p.can_cancel && <button onClick={() => setCancel(p)} className="text-xs text-[#8A2414] underline">Cancel</button>}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {res.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
        </div>
      )}
      <ActionDialog open={!!cancel} title="Cancel this future price?" confirmLabel="Cancel price" danger reason busy={busy} onCancel={() => setCancel(null)}
        onConfirm={(reason, reset) => run(() => adminCancelPrice(cancel.id, reason).then(() => (toast('Price cancelled. The previous price runs on.'), reset(), setCancel(null))).catch((e) => toast(firstError(e), 'error')))}>
        {cancel && <p>{cancel.category?.name} grade {cancel.grade}, {bdt(cancel.price_per_kg)}/kg from {fmtDate(cancel.starts_on)}.</p>}
      </ActionDialog>
    </section>
  )
}

function AddPrice({ categories, centers, onChanged }) {
  const toast = useNotify(onChanged)
  const [f, setF] = useState({ waste_category_id: '', recycling_center_id: '', grade: 'A', price_per_kg: '', starts_on: '', note: '' })
  const [errors, setErrors] = useState({})
  const [warn, setWarn] = useState(null)
  const [busy, run] = useBusy()
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value })
  const body = (confirm) => ({ ...f, waste_category_id: Number(f.waste_category_id), recycling_center_id: f.recycling_center_id ? Number(f.recycling_center_id) : null, note: f.note || null, confirm })

  const save = (confirm = false) =>
    run(async () => {
      try {
        await adminCreatePrice(body(confirm))
        toast('Price saved.')
        setWarn(null)
        setF({ ...f, price_per_kg: '', note: '' })
      } catch (e) {
        if (e.requiresConfirmation) setWarn(e.details ?? { message: e.message })
        else (setErrors(e.fields || {}), toast(firstError(e), 'error'), setWarn(null))
      }
    })
  const submit = (e) => {
    e.preventDefault()
    const err = {}
    if (!f.waste_category_id) err.waste_category_id = 'Choose a material.'
    if (!MONEY_RE.test(f.price_per_kg)) err.price_per_kg = 'Enter the price per kg, for example 24.50.'
    if (!f.starts_on) err.starts_on = 'Choose the start date.'
    setErrors(err)
    if (!Object.keys(err).length) save(false)
  }

  return (
    <form onSubmit={submit} className={`${panel} grid max-w-2xl grid-cols-1 gap-3 p-5 sm:grid-cols-2`} noValidate>
      <label className={labelCls}>Material<select value={f.waste_category_id} onChange={set('waste_category_id')} className={inputCls}><option value="">Choose…</option>{categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select>{errors.waste_category_id && <span className="text-xs text-red-700">{errors.waste_category_id}</span>}</label>
      <label className={labelCls}>Center<select value={f.recycling_center_id} onChange={set('recycling_center_id')} className={inputCls}><option value="">Every center</option>{centers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select></label>
      <label className={labelCls}>Grade<select value={f.grade} onChange={set('grade')} className={inputCls}><option>A</option><option>B</option><option>C</option></select><span className="text-xs text-ink/55">Rejected material has no price.</span></label>
      <label className={labelCls}>Price per kg (৳)<input inputMode="decimal" value={f.price_per_kg} onChange={set('price_per_kg')} className={inputCls} />{errors.price_per_kg && <span className="text-xs text-red-700">{errors.price_per_kg}</span>}</label>
      <label className={labelCls}>Starts on<input type="date" value={f.starts_on} onChange={set('starts_on')} className={inputCls} />{errors.starts_on && <span className="text-xs text-red-700">{errors.starts_on}</span>}</label>
      <label className={labelCls}>Note (optional)<input value={f.note} onChange={set('note')} maxLength={255} className={inputCls} /></label>
      <button disabled={busy} className="btn-primary py-2.5 text-sm disabled:opacity-50 sm:col-span-2">{busy ? 'Saving…' : 'Save price'}</button>
      <ActionDialog open={!!warn} title="Big price change" confirmLabel="Save anyway" busy={busy} onCancel={() => setWarn(null)} onConfirm={() => save(true)}>
        <p>{warn?.message}</p>
      </ActionDialog>
    </form>
  )
}

function ImportPrices({ onChanged }) {
  const toast = useNotify(onChanged)
  const [file, setFile] = useState(null)
  const [preview, setPreview] = useState(null)
  const [busy, run] = useBusy()
  const send = (commit, confirm = false) =>
    run(async () => {
      try {
        const r = await adminImportPrices(file, { commit, confirm })
        setPreview(r)
        if (commit && r.saved) toast(`${r.saved} prices saved.`)
      } catch (e) {
        if (e.requiresConfirmation) {
          if (window.confirm(`${e.message}\n\nSave all lines anyway?`)) send(true, true)
        } else toast(firstError(e), 'error')
      }
    })
  const errorCount = preview ? Object.keys(preview.errors || {}).length : 0

  return (
    <section className={`${panel} p-5`}>
      <p className="text-sm text-ink/70">Columns: <code>category, item, center_id, grade, price_per_kg, starts_on, note</code>. category and item are slugs or names; empty item or center_id = every item / every center. All lines are saved, or none.</p>
      <div className="mt-4 flex flex-wrap items-center gap-3">
        <input type="file" accept=".csv,text/csv" onChange={(e) => (setFile(e.target.files?.[0] ?? null), setPreview(null))} className="text-sm" />
        <button disabled={!file || busy} onClick={() => send(false)} className="btn-outline px-4 py-2 text-sm disabled:opacity-50">Preview</button>
        <button disabled={!file || busy || !preview || errorCount > 0 || preview.saved > 0} onClick={() => send(true)} className="btn-primary px-4 py-2 text-sm disabled:opacity-50">Save all lines</button>
      </div>
      {preview && (
        <div className="mt-5">
          <p className="text-sm">{preview.saved ? <b className="text-[#1F5C2E]">✓ {preview.saved} saved.</b> : errorCount ? <b className="text-[#8A2414]">✕ {errorCount} line(s) with errors. Nothing was saved.</b> : <b>Preview: {preview.lines.length} line(s) ready. Nothing saved yet.</b>}</p>
          <div className="mt-3 overflow-x-auto">
            <table className="w-full min-w-[640px] text-left text-sm">
              <thead className="text-xs text-ink/60"><tr><th className="py-2">Line</th><th>Grade</th><th className="text-right">Price</th><th>Starts</th><th className="pl-3">Result</th></tr></thead>
              <tbody className="divide-y divide-ink/[0.06]">
                {preview.lines.map((l) => (
                  <tr key={l.line}><td className="py-2">{l.line}</td><td>{l.grade}</td><td className="text-right">{bdt(l.price_per_kg)}</td><td>{fmtDate(l.starts_on)}</td>
                    <td className="pl-3 text-xs">{preview.errors?.[l.line] ? <span className="text-[#8A2414]">✕ {preview.errors[l.line].join(' ')}</span> : preview.warnings?.[l.line] ? <span className="text-[#7A4A05]">⚠ {preview.warnings[l.line]}</span> : <span className="text-[#1F5C2E]">✓ OK</span>}</td></tr>
                ))}
                {Object.entries(preview.errors || {}).filter(([n]) => !preview.lines.some((l) => String(l.line) === n)).map(([n, msgs]) => (
                  <tr key={`e${n}`}><td className="py-2">{n}</td><td colSpan={3} /><td className="pl-3 text-xs text-[#8A2414]">✕ {msgs.join(' ')}</td></tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </section>
  )
}

function Suggestions({ live, onChanged }) {
  const toast = useNotify(onChanged)
  const [list, setList] = useState(null)
  const [error, setError] = useState('')
  const [act, setAct] = useState(null)
  const [busy, run] = useBusy()
  useEffect(() => {
    let on = true
    adminPriceSuggestions().then((r) => on && (setList(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [live])

  const approve = (p, confirm = false) =>
    run(async () => {
      try {
        await adminApprovePrice(p.id, confirm)
        toast('Price approved.')
        setAct(null)
      } catch (e) {
        if (e.requiresConfirmation) setAct({ p, kind: 'confirm', message: e.message })
        else toast(firstError(e), 'error')
      }
    })

  return (
    <section className={`${panel} p-5`}>
      {error ? <FormError message={error} /> : !list ? <Loading /> : list.length === 0 ? <p className="text-sm text-ink/65">Nothing waiting.</p> : (
        <ul className="divide-y divide-ink/[0.06]">
          {list.map((p) => (
            <li key={p.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
              <div>
                <p className="font-semibold">{p.category?.name}{p.item && ` · ${p.item.name}`} · grade {p.grade} · {bdt(p.price_per_kg)}/kg</p>
                <p className="text-xs text-ink/55">{p.center?.name ?? 'Every center'} · from {fmtDate(p.starts_on)} · {p.source === 'estimate' ? 'draft from the waste guide' : `suggested by ${p.created_by?.name}`}{p.note ? ` · ${p.note}` : ''}</p>
              </div>
              <div className="flex gap-2">
                <button disabled={busy} onClick={() => setAct({ p, kind: 'approve' })} className="btn-primary px-3 py-1.5 text-xs disabled:opacity-50">Approve</button>
                <button disabled={busy} onClick={() => setAct({ p, kind: 'reject' })} className="btn-outline px-3 py-1.5 text-xs disabled:opacity-50">Reject</button>
              </div>
            </li>
          ))}
        </ul>
      )}
      <ActionDialog open={act?.kind === 'approve' || act?.kind === 'confirm'} title={act?.kind === 'confirm' ? 'Big price change' : 'Approve this price?'} confirmLabel={act?.kind === 'confirm' ? 'Approve anyway' : 'Approve'} busy={busy}
        onCancel={() => setAct(null)} onConfirm={() => approve(act.p, act.kind === 'confirm')}>
        {act && <p>{act.kind === 'confirm' ? act.message : `${act.p.category?.name} grade ${act.p.grade} at ${bdt(act.p.price_per_kg)}/kg from ${fmtDate(act.p.starts_on)} becomes the active price.`}</p>}
      </ActionDialog>
      <ActionDialog open={act?.kind === 'reject'} title="Reject this suggestion?" confirmLabel="Reject" danger reason busy={busy} onCancel={() => setAct(null)}
        onConfirm={(reason, reset) => run(() => adminRejectPrice(act.p.id, reason).then(() => (toast('Suggestion rejected.'), reset(), setAct(null))).catch((e) => toast(firstError(e), 'error')))}>
        {act && <p>{act.p.category?.name} grade {act.p.grade} at {bdt(act.p.price_per_kg)}/kg.</p>}
      </ActionDialog>
    </section>
  )
}
