import { useEffect, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { appealModeration, getBangladeshLocations, isDemoMode, marketplaceListings, marketplaceMaterials, marketplaceMe, myMarketplaceListings, unblockUser } from '../api'
import { useAuth } from '../auth'
import { FormError } from '../components/AuthLayout'
import DashboardShell, { panel } from '../components/dashboard/DashboardShell'
import { hasPermission } from '../components/waste/catalogue'
import {
  ActionDialog, Empty, ListingBadge, ListingCard, Loading, Tabs, firstError, fmtDateTime, inputCls, kg, perKg, useBusy, useNotify, useVersion,
} from '../components/marketplace/mkKit'
import { useLiveVersion } from '../live'
import { Pager } from './WasteCategories'

/**
 * /dashboard/marketplace (STEP 20): browse materials for sale and buyer requests (filters for
 * text, material, grade, price, quantity, area, distance and verified), your listings, and your
 * account (moderation decisions with one appeal, blocked people). Updates live.
 */
export default function Marketplace() {
  const { user } = useAuth()
  const allowed = hasPermission(user, 'marketplace.use')
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') || 'sell'
  const [live, changed] = useVersion(useLiveVersion(['marketplace'], { staff: true }))
  const [me, setMe] = useState(null)

  useEffect(() => {
    if (!allowed || isDemoMode) return
    marketplaceMe().then(setMe).catch(() => setMe(null))
  }, [allowed, live])

  if (!allowed) return <DashboardShell active="Marketplace"><p className={`${panel} p-6 text-sm`}>The marketplace is not available for your account.</p></DashboardShell>

  return (
    <DashboardShell active="Marketplace">
      <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="font-serif text-4xl text-forest">Recycling marketplace</h1>
          <p className="mt-1 max-w-2xl text-sm text-ink/70">Sell sorted recyclables to verified recyclers and centers, or answer their requests. Buyer and seller pay each other directly; EcoCycle does not handle payments.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Link to="/dashboard/marketplace/organization" className="btn-outline px-4 py-2 text-sm">{me?.can_buy ? 'My organization' : 'Become a verified buyer'}</Link>
          {me?.can_post !== false && <Link to="/dashboard/marketplace/new" className="btn-primary px-4 py-2 text-sm">Post a listing</Link>}
        </div>
      </div>
      {me?.suspended_until && (
        <p className="mb-4 rounded-xl bg-[#FDE8E4] px-4 py-3 text-sm text-[#8A2414] ring-1 ring-[#8A2414]/20"><span aria-hidden="true">⚠ </span>You can read the marketplace, but cannot post, offer or chat until {fmtDateTime(me.suspended_until)}. Open orders can still be finished.</p>
      )}
      <Tabs value={tab} onChange={(t) => setParams(t === 'sell' ? {} : { tab: t })} tabs={[['sell', 'For sale'], ['buy', 'Buyer requests'], ['mine', 'My listings'], ['account', 'My account', (me?.actions ?? []).filter((a) => a.can_appeal).length]]} />
      {(tab === 'sell' || tab === 'buy') && <Browse kind={tab} live={live} />}
      {tab === 'mine' && <Mine live={live} />}
      {tab === 'account' && <Account me={me} onChanged={changed} />}
    </DashboardShell>
  )
}

function Browse({ kind, live }) {
  const [materials, setMaterials] = useState([])
  const [tree, setTree] = useState([])
  const [f, setF] = useState({ q: '', waste_category_id: '', grade: '', price_max: '', quantity_min: '', division: '', district: '', verified: false, sort: 'new', near: false })
  const [pos, setPos] = useState(null)
  const [page, setPage] = useState(1)
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [term, setTerm] = useState('')
  const [more, setMore] = useState(false) // phones: only the search box until asked

  useEffect(() => {
    marketplaceMaterials().then(setMaterials).catch(() => {})
    getBangladeshLocations().then((t) => setTree(t.divisions ?? [])).catch(() => {})
  }, [])
  useEffect(() => {
    const t = setTimeout(() => setTerm(f.q), 350)
    return () => clearTimeout(t)
  }, [f.q])
  const params = useMemo(() => {
    const p = { kind, q: term || undefined, sort: f.sort, page }
    ;['waste_category_id', 'grade', 'price_max', 'quantity_min', 'division', 'district'].forEach((k) => f[k] && (p[k] = f[k]))
    if (f.verified) p.verified = 1
    if (f.near && pos) Object.assign(p, { lat: pos.lat, lng: pos.lng, radius_km: 15 })
    return p
  }, [kind, term, f, page, pos])
  useEffect(() => setPage(1), [kind, term, f])
  useEffect(() => {
    let on = true
    marketplaceListings(params).then((r) => on && (setRes(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [params, live])
  const districts = tree.find((d) => d.name === f.division)?.districts ?? []
  const set = (k) => (e) => setF({ ...f, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value })
  const near = (e) => {
    if (!e.target.checked) return setF({ ...f, near: false })
    navigator.geolocation?.getCurrentPosition((p) => (setPos({ lat: p.coords.latitude.toFixed(4), lng: p.coords.longitude.toFixed(4) }), setF((x) => ({ ...x, near: true, sort: 'new' }))), () => setF((x) => ({ ...x, near: false })))
  }

  return (
    <div className="grid grid-cols-1 gap-5 lg:grid-cols-[260px_minmax(0,1fr)]">
      <aside className={`${panel} h-fit space-y-3 p-4`} aria-label="Filters">
        <label className="block text-xs font-semibold">Search<input value={f.q} onChange={set('q')} placeholder="PET bottles, cardboard…" className={inputCls} /></label>
        <button type="button" onClick={() => setMore((x) => !x)} aria-expanded={more} aria-controls="mk-more-filters" className="text-xs font-semibold text-forest underline lg:hidden">{more ? 'Fewer filters' : 'More filters'}</button>
        <div id="mk-more-filters" className={`${more ? 'block' : 'hidden'} space-y-3 lg:block`}>
          <label className="block text-xs font-semibold">Material
            <select value={f.waste_category_id} onChange={set('waste_category_id')} className={inputCls}><option value="">All</option>{materials.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</select>
          </label>
          <div className="grid grid-cols-2 gap-2">
            <label className="block text-xs font-semibold">Grade (estimate)
              <select value={f.grade} onChange={set('grade')} className={inputCls}><option value="">Any</option><option>A</option><option>B</option><option>C</option></select>
            </label>
            <label className="block text-xs font-semibold">Max ৳/kg<input inputMode="decimal" value={f.price_max} onChange={set('price_max')} className={inputCls} /></label>
        </div>
        <label className="block text-xs font-semibold">At least (kg)<input inputMode="decimal" value={f.quantity_min} onChange={set('quantity_min')} className={inputCls} /></label>
        <label className="block text-xs font-semibold">Division
          <select value={f.division} onChange={(e) => setF({ ...f, division: e.target.value, district: '' })} className={inputCls}><option value="">All</option>{tree.map((d) => <option key={d.name} value={d.name}>{d.name}</option>)}</select>
        </label>
        <label className="block text-xs font-semibold">District
          <select value={f.district} onChange={set('district')} disabled={!f.division} className={inputCls}><option value="">All</option>{districts.map((d) => <option key={d.name} value={d.name}>{d.name}</option>)}</select>
        </label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.verified} onChange={set('verified')} />Verified buyers and sellers only</label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.near} onChange={near} />Near me (15 km)</label>
        <label className="block text-xs font-semibold">Sort
          <select value={f.sort} onChange={set('sort')} className={inputCls}><option value="new">Newest</option><option value="price_low">Price: low to high</option><option value="price_high">Price: high to low</option><option value="quantity">Most kg</option></select>
        </label>
        </div>
      </aside>
      <section aria-label={kind === 'sell' ? 'Materials for sale' : 'Buyer requests'} aria-live="polite">
        {error ? <FormError message={error} /> : !res ? (
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">{[0, 1, 2].map((i) => <Loading key={i} h="h-64" />)}</div>
        ) : res.data.length === 0 ? (
          <Empty title={kind === 'sell' ? 'No materials found' : 'No buyer requests found'}>Try fewer filters{kind === 'sell' ? ', or post your own listing.' : '.'}</Empty>
        ) : (
          <>
            <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">{res.data.map((l) => <li key={l.id} className="min-w-0"><ListingCard l={l} /></li>)}</ul>
            {res.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
          </>
        )}
      </section>
    </div>
  )
}

function Mine({ live }) {
  const [res, setRes] = useState(null)
  const [error, setError] = useState('')
  const [page, setPage] = useState(1)
  useEffect(() => {
    let on = true
    myMarketplaceListings({ page }).then((r) => on && (setRes(r), setError(''))).catch((e) => on && setError(firstError(e)))
    return () => {
      on = false
    }
  }, [page, live])
  if (error) return <FormError message={error} />
  if (!res) return <Loading />
  if (res.data.length === 0) return <Empty title="No listings yet"><Link to="/dashboard/marketplace/new" className="text-forest underline">Post your first listing</Link></Empty>
  return (
    <section className={`${panel} p-4`}>
      <ul className="divide-y divide-ink/[0.06]">
        {res.data.map((l) => (
          <li key={l.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
            <div className="min-w-0">
              <Link to={`/dashboard/marketplace/listings/${l.id}`} className="font-semibold text-forest underline">{l.title}</Link>
              <p className="text-xs text-ink/60"><span className="font-mono">{l.code}</span> · {l.kind_label} · {perKg(l.price_per_kg)} · {kg(l.remaining_kg)} of {kg(l.quantity_kg)} · until {l.available_until}</p>
              {l.status === 'in_review' && <p className="text-xs text-[#7A4A05]">We are checking your post. It becomes visible once it is checked.</p>}
              {l.hidden && <p className="text-xs text-[#8A2414]">Hidden for a check after reports.</p>}
            </div>
            <ListingBadge status={l.status} />
          </li>
        ))}
      </ul>
      {res.meta?.pagination?.last_page > 1 && <Pager pagination={res.meta.pagination} onPage={setPage} />}
    </section>
  )
}

function Account({ me, onChanged }) {
  const toast = useNotify(onChanged)
  const [appealing, setAppealing] = useState(null)
  const [busy, run] = useBusy()
  if (!me) return <Loading />
  return (
    <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
      <section className={`${panel} p-5`} aria-label="Decisions about your posts">
        <h2 className="font-serif text-2xl text-forest">Decisions about your posts</h2>
        {me.actions.length === 0 ? <p className="mt-2 text-sm text-ink/65">None. Thank you for keeping the marketplace safe.</p> : (
          <ul className="mt-3 space-y-3">
            {me.actions.map((a) => (
              <li key={a.id} className="rounded-xl p-3 ring-1 ring-ink/[0.08]">
                <p className="font-semibold">{a.action_label}</p>
                <p className="text-sm text-ink/70">Reason: {a.reason}</p>
                <p className="text-xs text-ink/55">{fmtDateTime(a.at)}{a.until ? ` · until ${fmtDateTime(a.until)}` : ''}</p>
                {a.appeal ? <p className="mt-1 text-xs">Your appeal: {a.appeal.result ? (a.appeal.result === 'overturned' ? '✓ accepted' : '✕ not accepted') : '⏳ waiting'}{a.appeal.note ? ` · ${a.appeal.note}` : ''}</p>
                  : a.can_appeal && <button onClick={() => setAppealing(a)} className="btn-outline mt-2 px-3 py-1 text-xs">Appeal (once)</button>}
              </li>
            ))}
          </ul>
        )}
      </section>
      <section className={`${panel} p-5`} aria-label="Blocked people">
        <h2 className="font-serif text-2xl text-forest">Blocked people</h2>
        {me.blocked.length === 0 ? <p className="mt-2 text-sm text-ink/65">You have not blocked anyone. Block someone from their listing or chat.</p> : (
          <ul className="mt-3 space-y-2">{me.blocked.map((b) => (
            <li key={b.id} className="flex items-center justify-between text-sm">{b.first_name}
              <button disabled={busy} onClick={() => run(() => unblockUser(b.id).then(() => toast('Unblocked.')).catch((e) => toast(firstError(e), 'error')))} className="text-xs text-forest underline">Unblock</button>
            </li>
          ))}</ul>
        )}
      </section>
      <ActionDialog open={!!appealing} title="Appeal this decision" confirmLabel="Send appeal" reason reasonLabel="Why should we look again? (at least 10 characters)" busy={busy}
        onCancel={() => setAppealing(null)}
        onConfirm={(text, reset) => text.length >= 10 ? run(() => appealModeration(appealing.id, text).then(() => (toast('Appeal sent. A staff member will look at it.'), reset(), setAppealing(null))).catch((e) => toast(firstError(e), 'error'))) : toast('Write at least 10 characters.', 'error')}>
        <p>You can appeal once. Another staff member will decide when possible.</p>
      </ActionDialog>
    </div>
  )
}
